<?php
/*
   Default settings for the OpenID Connect plugin.

   Shared by maintain.class.php (install) and main.inc.php (load), so a
   setting added in a newer version gets its default on sites that were
   installed before it existed.

   Licensed under the Apache License, Version 2.0 (see LICENSE).
*/

defined('PHPWG_ROOT_PATH') or die('Hacking attempt!');

return [
	'issuer_url' => '',
	'client_id' => '',
	'client_secret' => '',
	'scope' => 'openid profile email',
	'preferred_username' => '',
	'proxy' => '',
	'verify_host' => true,
	'verify_peer' => true,
	'authparam' => '',
	'register_new_users' => true,
	'redirect_new_to_profile' => false,
	'notify_admins_on_register' => false,
	'notify_user_on_register' => false,
	'authorization_code_flow' => false,
	'password_flow' => false,
	'password_reset_url' => '',
	'registration_url' => '',

	// Group sync (added in 1.1.0)
	'sync_groups' => false,
	'groups_claim' => 'groups',
	'group_prefix' => 'piwigo-',
	'create_groups' => true,
	'admin_group' => '',
];
