#!/command/with-contenv ash
# Patched copy of the piwigo/piwigo:16.5.0 image's /init-script.sh
# (github.com/Piwigo/piwigo-docker, config/init-script.sh), mounted over it
# from a ConfigMap. The only change: every step that writes to the volume
# skips $GALLERIES, where the NAS photos are mounted read-only. Upstream would
# abort on the read-only mount (set -e), and on a writable one it would chown
# and setfacl every photo. Re-copy it from the image when the tag changes.

set -eu

GALLERIES=/var/www/html/piwigo/galleries

# Copy Piwigo code onto the volume, leaving galleries/ alone
copy_source() {
    (cd /var/www/source/piwigo && tar -cf - --exclude=./galleries .) | tar -xpf - -C /var/www/html/piwigo/
}

TZVAL="${TZ}"
PHPV="${PHP_VERSION}"
PIWIGO_USER_ID="${PIWIGO_UID:-1000}"
PIWIGO_GROUP_ID="${PIWIGO_GID:-1000}"

## Set Timezone
# check the timezone in /usr/share/zoneinfo and fallback to UTC if it doesn't exist
if [ ! -f "/usr/share/zoneinfo/${TZVAL}" ]; then 
  echo "[timezone] '${TZVAL}' not found, fallback UTC" >&2
  TZVAL="UTC"
fi

# for nginx/cron/log etc..
ln -snf "/usr/share/zoneinfo/$TZVAL" /etc/localtime
echo "$TZVAL" > /etc/timezone
# for php-fpm
echo "date.timezone=${TZVAL}" > "/etc/php${PHPV}/conf.d/99-timezone.ini"

echo "[timezone] set to '${TZVAL}'" >&2

SOURCE_VERSION=$(php$PHPV -r "include '/var/www/source/piwigo/include/constants.php'; echo PHPWG_VERSION;" 2> /dev/null)
if [ -f '/var/www/html/piwigo/include/constants.php' ]; then
    # Check if the version of piwigo in the volume folder is different from the source
    VOLUME_VERSION=$(php$PHPV -r "include '/var/www/html/piwigo/include/constants.php'; echo PHPWG_VERSION;" 2> /dev/null)
    # Compare version number using php https://www.php.net/manual/en/function.version-compare.php
    VERSION_COMPARE=$(php$PHPV -r "echo version_compare('$SOURCE_VERSION','$VOLUME_VERSION');")
    case $VERSION_COMPARE in
        -1) echo "Please update your container to the latest version by running docker compose pull";;
        0)  echo "Current piwigo version $VOLUME_VERSION";;
        1)  echo "Updating to piwigo version $SOURCE_VERSION"
            copy_source;;
    esac
else
    echo "Installing piwigo $SOURCE_VERSION"
    copy_source
fi

## Ensure directories are readable and writable by nginx and the user with ACLs intenally and Unix ownership externally
## Default to chmod o+rwx in non bind-mount scenario
if setfacl -m u:nginx:rwx /var/www/html/piwigo ; then
    find /var/www/html/piwigo -path "$GALLERIES" -prune -o -exec setfacl -m u:nginx:rwx '{}' +
else
    echo "Non-bind-mount environment falling back to chmod o+rwx (expected on macOS and Windows, you can safely ignore setfacls warnings)"
    chmod o+rwx /var/www/html/piwigo 
fi

# Set ownership
find "/var/www/html/piwigo" -path "$GALLERIES" -prune -o \( ! -user $PIWIGO_USER_ID -o ! -group $PIWIGO_GROUP_ID \) -exec chown $PIWIGO_USER_ID:$PIWIGO_GROUP_ID '{}' \;
if [ -d "/usr/local/bin/scripts/" ]; then # Prevent faillure if user remove script mountpoint
    find "/usr/local/bin/scripts/" \( ! -user $PIWIGO_USER_ID -o ! -group $PIWIGO_GROUP_ID \) -exec chown $PIWIGO_USER_ID:$PIWIGO_GROUP_ID '{}' \;
fi

## Load user scripts if it exist
if [ -e "/usr/local/bin/scripts/user.sh" ]; then
    echo "Loading user script"
    chmod +x "/usr/local/bin/scripts/user.sh"
    /bin/ash -c "/usr/local/bin/scripts/user.sh"
fi