<?php
/*
   Copyright 2020-2021 Jasper Weyne
   Group sync and Piwigo 16 / PHP 8.4 fixes, 2026.

   Licensed under the Apache License, Version 2.0 (the "License");
   you may not use this file except in compliance with the License.
   You may obtain a copy of the License at

       http://www.apache.org/licenses/LICENSE-2.0

   Unless required by applicable law or agreed to in writing, software
   distributed under the License is distributed on an "AS IS" BASIS,
   WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either express or implied.
   See the License for the specific language governing permissions and
   limitations under the License.
*/

defined('PHPWG_ROOT_PATH') or die('Hacking attempt!');

require_once __DIR__ . '/vendor/autoload.php';

use Jumbojett\OpenIDConnectClient;

/**
 * Log a line, tagged with the plugin name, to Piwigo's own log
 * (_data/logs/log_<date>_<hash>.txt) and to the PHP error log.
 */
function oidc_log($message)
{
	global $logger;
	if (is_object($logger) && method_exists($logger, 'info')) {
		$logger->info('[OpenIdConnect] ' . $message);
	}
	error_log('[OpenIdConnect] ' . $message);
}

/**
 * Create an instance of OpenIDConnectClient with the configured settings
 */
function get_oidc_client() {
	global $conf;
	$config = $conf['OIDC'];

	// jumbojett/openid-connect-php 1.0.2 declares implicitly nullable
	// parameters, which PHP 8.4 reports as deprecated when the class is
	// compiled. Piwigo shows PHP errors in the page by default, so load the
	// class with deprecations muted.
	if (!class_exists(OpenIDConnectClient::class, false)) {
		$level = error_reporting();
		error_reporting($level & ~E_DEPRECATED);
		try {
			class_exists(OpenIDConnectClient::class);
		} finally {
			error_reporting($level);
		}
	}

	// Create OIDC client
	$oidc = new OpenIDConnectClient(
		(string)($config['issuer_url'] ?? ''),
		(string)($config['client_id'] ?? ''),
		(string)($config['client_secret'] ?? '')
	);

	// Use the same redirect URL the admin page tells you to register
	$oidc->setRedirectURL(oidc_redirect_url());

	// Set verification bits
	$oidc->setVerifyHost((bool)($config['verify_host'] ?? true));
	$oidc->setVerifyPeer((bool)($config['verify_peer'] ?? true));

	// Set HTTP proxy
	if (!empty($config['proxy'])) {
		$oidc->setHttpProxy((string)$config['proxy']);
	}

	// Set auth params (1.0.x assigned the comparison result, not the array)
	$authparam = json_decode((string)($config['authparam'] ?? ''), true);
	if (is_array($authparam)) {
		$oidc->addAuthParam($authparam);
	}

	// Set scopes
	$scopes = array_values(array_filter(explode(' ', (string)($config['scope'] ?? ''))));
	if (!empty($scopes)) {
		$oidc->addScope($scopes);
	}

	return $oidc;
}

/**
 * The redirect (callback) URL to register with the OpenID provider
 */
function oidc_redirect_url() {
	// OIDC_PATH is relative (./ or ../../), which embellish_url() can't join
	// onto an absolute URL; cookie_path() already points at the Piwigo root.
	return get_absolute_root_url() . 'plugins/' . rawurlencode(OIDC_ID) . '/auth.php';
}

/**
 * Return whether the authorization code flow is enabled from config
 */
function can_authorization_grant() {
	global $conf;
	return !empty($conf['OIDC']['authorization_code_flow']);
}

/**
 * Return whether the resource owner credentials flow is enabled from config
 */
function can_resource_owner_credentials_grant() {
	global $conf;
	return !empty($conf['OIDC']['password_flow']);
}

/**
 * Redirect a user to the auth.php page if enabled
 * If disabled, returns false
 */
function redirect_auth()
{
	if (can_authorization_grant()) {
		redirect(OIDC_PATH . 'auth.php');
		return true;
	}

	return false;
}

/**
 * Fetch the userinfo response once per access token.
 * jumbojett 1.0 makes an HTTP request on every requestUserInfo() call.
 */
function oidc_userinfo(OpenIDConnectClient $oidc)
{
	static $cache = [];
	$key = (string)$oidc->getAccessToken();
	if (!array_key_exists($key, $cache)) {
		$cache[$key] = $oidc->requestUserInfo();
	}
	return $cache[$key];
}

/**
 * Read one claim from the userinfo response, or null if it isn't there
 */
function oidc_claim(OpenIDConnectClient $oidc, $name)
{
	$info = oidc_userinfo($oidc);
	if (is_object($info) && property_exists($info, $name)) {
		return $info->$name;
	}
	return null;
}

/**
 * Get the preferred username of the resource owner
 * Resource owner is authenticated by the access token, stored in $oidc
 */
function get_preferred_username(OpenIDConnectClient $oidc) {
	global $conf;
	$config = $conf['OIDC'];

	// Note: this value must be unique, therefore we use sub
	$name = oidc_claim($oidc, 'sub');
	if (!empty($config['preferred_username'])) {
		$preferred = oidc_claim($oidc, $config['preferred_username']);
		if (is_string($preferred) && $preferred !== '') {
			$name = $preferred;
		}
	}

	return $name;
}

/// Login/logout methods
/**
 * Retrieve Piwigo user associated with the current OIDC resource owner
 * Resource owner is authenticated by the access token, stored in $oidc
 */
function oidc_retrieve(OpenIDConnectClient $oidc, $force_registration = false) {
	global $conf, $page;
	$config = $conf['OIDC'];

	// Fetch user data
	$sub = oidc_claim($oidc, 'sub');
	if (!is_string($sub) || $sub === '') {
		return null;
	}
	$email = oidc_claim($oidc, 'email');
	$name = get_preferred_username($oidc);

	// Try to find the resource owner in the OIDC user table
	$query = '
		SELECT `user_id` AS id
		FROM ' . OIDC_TABLE . '
		WHERE `sub` = \'' . pwg_db_real_escape_string($sub) . '\';';
	$row = pwg_db_fetch_assoc(pwg_query($query));

	if (!empty($row['id'])) {
		return (int)$row['id'];
	}

	// The user is not found: register if allowed
	if (empty($config['register_new_users']) && !$force_registration) {
		return null;
	}

	// Piwigo's register_user() expects escaped input, like $_POST is in Piwigo
	$errors = [];
	$id = register_user(
		pwg_db_real_escape_string((string)$name),
		random_pass(),
		pwg_db_real_escape_string((string)$email),
		!empty($config['notify_admins_on_register']),
		$errors,
		!empty($config['notify_user_on_register'])
	);

	if (empty($id) || !empty($errors)) {
		// e.g. a local Piwigo account already uses this username
		oidc_log('could not register "' . $name . '": ' . implode('; ', $errors));
		$page['errors'] = array_merge($page['errors'] ?? [], $errors);
		return null;
	}

	single_insert(OIDC_TABLE, [
		'sub' => pwg_db_real_escape_string($sub),
		'user_id' => (int)$id,
	]);

	return (int)$id;
}

/**
 * Log the Piwigo user associated with the provided $token, through the current $oidc session
 */
function oidc_login(OpenIDConnectClient $oidc, $token, $remember_me)
{
	global $conf;

	// Find user in piwigo database
	$id = oidc_retrieve($oidc);
	if ($id === null) {
		return false;
	}

	$name = get_preferred_username($oidc);
	$email = oidc_claim($oidc, 'email');

	// Store access token in the session
	$encoded = array();
	if (isset($token->access_token)) {
		$encoded['access_token'] = $token->access_token;
	}
	if (isset($token->refresh_token)) {
		$encoded['refresh_token'] = $token->refresh_token;
	}
	if (isset($token->expires_in)) {
		$encoded['expires'] = time() + $token->expires_in;
	}
	$_SESSION[OIDC_SESSION] = json_encode($encoded);

	// Update user data from ID token data (mass_updates doesn't escape)
	$fields = array($conf['user_fields']['email'], $conf['user_fields']['username']);

	$data = array();
	$data[$conf['user_fields']['id']] = $id;
	$data[$conf['user_fields']['email']] = pwg_db_real_escape_string((string)$email);
	$data[$conf['user_fields']['username']] = pwg_db_real_escape_string((string)$name);

	mass_updates(USERS_TABLE,
				array(
				'primary' => array($conf['user_fields']['id']),
				'update' => $fields
				),
				array($data));

	// Bring Piwigo groups in line with the groups claim
	oidc_sync_groups($oidc, $id);

	// Log the user in
	log_user($id, $remember_me);
	trigger_notify('login_success', stripslashes((string)$name));

	return true;
}

/**
 * Log out the currently logged in user and redirect to the login page
 */
function oidc_logout()
{
	logout_user();
	redirect_auth() or redirect('identification.php');
}

/// Group sync
/**
 * Read the groups claim as a list of group names.
 * Looks in the userinfo response first, then the verified ID token.
 * Returns null when the claim is absent, so a missing scope mapping never
 * strips anyone's groups.
 */
function oidc_groups_claim(OpenIDConnectClient $oidc)
{
	global $conf;
	$claim = trim((string)($conf['OIDC']['groups_claim'] ?? ''));
	if ($claim === '') {
		$claim = 'groups';
	}

	$value = null;
	try {
		$value = oidc_claim($oidc, $claim);
	} catch (\Throwable $e) {
		oidc_log('userinfo request failed: ' . $e->getMessage());
	}
	if ($value === null) {
		try {
			$value = $oidc->getVerifiedClaims($claim);
		} catch (\Throwable $e) {
			$value = null;
		}
	}

	if ($value === null) {
		return null;
	}
	if (is_string($value)) {
		$value = [$value];
	}
	if (is_object($value)) {
		$value = (array)$value;
	}
	if (!is_array($value)) {
		return null;
	}

	$names = [];
	foreach ($value as $item) {
		if (!is_string($item)) {
			continue; // e.g. group objects from other providers
		}
		$item = trim($item);
		if ($item === '' || mb_strlen($item) > 255 || $item !== strip_tags($item)) {
			continue;
		}
		$names[mb_strtolower($item)] = $item;
	}
	return array_values($names);
}

/**
 * Whether a group name falls under the configured prefix (case-insensitive).
 * An empty prefix means every group is managed.
 */
function oidc_group_is_managed($name, $prefix)
{
	if ($prefix === '') {
		return true;
	}
	return mb_strtolower(mb_substr($name, 0, mb_strlen($prefix))) === mb_strtolower($prefix);
}

/**
 * Work out the group changes for one user, without touching the database.
 *
 * @param string[] $claim         group names from the token
 * @param array    $all_groups    every Piwigo group: [['id' => .., 'name' => ..], ...]
 * @param array    $member_of     ids of the groups the user is in now
 * @param array    $config        plugin settings
 * @return array ['create' => names, 'add' => ids or names, 'remove' => ids]
 *         'add' holds an id for an existing group, or a name for one to create.
 */
function oidc_plan_group_sync(array $claim, array $all_groups, array $member_of, array $config)
{
	$prefix = (string)($config['group_prefix'] ?? '');
	$create_missing = !empty($config['create_groups']);

	$by_name = [];
	$managed_ids = [];
	foreach ($all_groups as $group) {
		$by_name[mb_strtolower($group['name'])] = (int)$group['id'];
		if (oidc_group_is_managed($group['name'], $prefix)) {
			$managed_ids[(int)$group['id']] = true;
		}
	}

	$plan = ['create' => [], 'add' => [], 'remove' => []];
	$wanted_ids = [];
	foreach ($claim as $name) {
		if (!oidc_group_is_managed($name, $prefix)) {
			continue;
		}
		$key = mb_strtolower($name);
		if (isset($by_name[$key])) {
			$wanted_ids[$by_name[$key]] = true;
		} elseif ($create_missing) {
			$plan['create'][] = $name;
			$plan['add'][] = $name;
		}
	}

	$current = array_map('intval', $member_of);
	foreach (array_keys($wanted_ids) as $id) {
		if (!in_array($id, $current, true)) {
			$plan['add'][] = $id;
		}
	}
	foreach ($current as $id) {
		if (isset($managed_ids[$id]) && !isset($wanted_ids[$id])) {
			$plan['remove'][] = $id;
		}
	}

	return $plan;
}

/**
 * Work out an admin status change, or null for none.
 * Only ever moves a user between 'normal' and 'admin'; webmasters, guests
 * and generic accounts are never touched.
 */
function oidc_plan_status(array $claim, $current_status, $is_protected, array $config)
{
	$admin_group = trim((string)($config['admin_group'] ?? ''));
	if ($admin_group === '' || $is_protected) {
		return null;
	}
	$in_group = in_array(mb_strtolower($admin_group), array_map('mb_strtolower', $claim), true);
	if ($in_group && $current_status === 'normal') {
		return 'admin';
	}
	if (!$in_group && $current_status === 'admin') {
		return 'normal';
	}
	return null;
}

/**
 * Set the user's Piwigo group memberships (and optionally admin status)
 * from the groups claim. Never stops a login: problems are logged.
 * Returns true when something changed.
 */
function oidc_sync_groups(OpenIDConnectClient $oidc, $user_id)
{
	global $conf;
	$config = $conf['OIDC'];
	$user_id = (int)$user_id;

	if (empty($config['sync_groups']) || $user_id <= 0) {
		return false;
	}

	try {
		$claim = oidc_groups_claim($oidc);
		if ($claim === null) {
			oidc_log('no "' . ($config['groups_claim'] ?? 'groups') . '" claim for user ' . $user_id . '; groups left as they are');
			return false;
		}

		// Every group (a family site has a handful)
		$all_groups = [];
		$result = pwg_query('SELECT id, name FROM `' . GROUPS_TABLE . '`;');
		while ($row = pwg_db_fetch_assoc($result)) {
			$all_groups[] = $row;
		}

		$member_of = [];
		$result = pwg_query('SELECT group_id FROM `' . USER_GROUP_TABLE . '` WHERE user_id = ' . $user_id . ';');
		while ($row = pwg_db_fetch_assoc($result)) {
			$member_of[] = (int)$row['group_id'];
		}

		$plan = oidc_plan_group_sync($claim, $all_groups, $member_of, $config);
		$changed = false;

		// Create missing groups
		$created = [];
		foreach ($plan['create'] as $name) {
			single_insert(GROUPS_TABLE, [
				'name' => pwg_db_real_escape_string($name),
				'is_default' => 'false',
			], ['ignore' => true]);
			$id = (int)pwg_db_insert_id();
			if ($id <= 0) {
				// Made by a concurrent login; look it up
				$row = pwg_db_fetch_assoc(pwg_query('SELECT id FROM `' . GROUPS_TABLE . '` WHERE name = \'' . pwg_db_real_escape_string($name) . '\';'));
				$id = (int)($row['id'] ?? 0);
			} elseif (function_exists('pwg_activity')) {
				pwg_activity('group', $id, 'add', ['by' => 'OpenIdConnect group sync']);
			}
			if ($id > 0) {
				$created[$name] = $id;
				oidc_log('created group "' . $name . '"');
			}
		}

		// Add memberships
		$inserts = [];
		foreach ($plan['add'] as $group) {
			$id = is_int($group) ? $group : ($created[$group] ?? 0);
			if ($id > 0) {
				$inserts[] = ['user_id' => $user_id, 'group_id' => $id];
			}
		}
		if (!empty($inserts)) {
			mass_inserts(USER_GROUP_TABLE, ['user_id', 'group_id'], $inserts, ['ignore' => true]);
			$changed = true;
		}

		// Remove memberships of managed groups no longer in the claim
		if (!empty($plan['remove'])) {
			pwg_query('DELETE FROM `' . USER_GROUP_TABLE . '` WHERE user_id = ' . $user_id
				. ' AND group_id IN (' . implode(',', array_map('intval', $plan['remove'])) . ');');
			$changed = true;
		}

		// Admin status from a group
		$row = pwg_db_fetch_assoc(pwg_query('SELECT status FROM `' . USER_INFOS_TABLE . '` WHERE user_id = ' . $user_id . ';'));
		$status = $row['status'] ?? '';
		$protected = $user_id == ($conf['webmaster_id'] ?? 1) || $user_id == ($conf['guest_id'] ?? 2);
		$new_status = oidc_plan_status($claim, $status, $protected, $config);
		if ($new_status !== null) {
			single_update(USER_INFOS_TABLE, ['status' => $new_status], ['user_id' => $user_id]);
			oidc_log('user ' . $user_id . ' status ' . $status . ' -> ' . $new_status);
			$changed = true;
		}

		if ($changed) {
			if (function_exists('pwg_activity')) {
				pwg_activity('user', $user_id, 'edit', ['by' => 'OpenIdConnect group sync']);
			}
			// Album permissions are cached per user
			include_once(PHPWG_ROOT_PATH . 'admin/include/functions.php');
			invalidate_user_cache();
		}

		return $changed;
	} catch (\Throwable $e) {
		oidc_log('group sync failed for user ' . $user_id . ': ' . $e->getMessage());
		return false;
	}
}
?>
