#!/bin/bash
# GenHost Orphan Finder: installer for cPanel & WHM servers.
# Run as root from the unpacked folder:  bash install.sh
# Running it again upgrades the code and keeps all data.
set -euo pipefail

APP_DIR=/usr/local/genhost-orphan
CGI_DIR=/usr/local/cpanel/whostmgr/docroot/cgi/genhost-orphan
DATA_DIR=/var/cpanel/genhost-orphan
CRON=/etc/cron.d/genhost-orphan
PHP=/usr/local/cpanel/3rdparty/bin/php
SRC="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

die() { printf '\nERROR: %s\n\n' "$*" >&2; exit 1; }

[ "$(id -u)" -eq 0 ] || die "Run this as root."
[ -x /usr/local/cpanel/cpanel ] || die "cPanel & WHM is not installed on this server."
[ -x "$PHP" ] || die "cPanel's PHP ($PHP) was not found."
[ -x /usr/local/cpanel/bin/whmapi1 ] || die "whmapi1 was not found."
[ -x /usr/local/cpanel/bin/register_appconfig ] || die "register_appconfig was not found."
[ -d /etc/cron.d ] || die "/etc/cron.d was not found."
"$PHP" -r 'exit(PHP_VERSION_ID >= 70400 ? 0 : 1);' || die "cPanel's PHP is older than 7.4."
for f in src/bootstrap.php bin/scan.php whm/app.cgi whm/index.cgi whm/frame.tmpl whm/genhost_orphan.conf; do
    [ -f "$SRC/$f" ] || die "Missing $f. Run this script from the unpacked plugin folder."
done
for f in "$SRC"/src/*.php "$SRC"/bin/*.php "$SRC"/whm/app.cgi; do
    "$PHP" -l "$f" >/dev/null || die "PHP syntax error in $f"
done

echo "Installing the code to $APP_DIR"
install -d -m 0700 -o root -g root "$APP_DIR" "$APP_DIR/src" "$APP_DIR/bin"
rm -f "$APP_DIR"/src/*.php "$APP_DIR"/bin/*.php
install -m 0600 -o root -g root "$SRC"/src/*.php "$APP_DIR/src/"
install -m 0600 -o root -g root "$SRC"/bin/*.php "$APP_DIR/bin/"

echo "Installing the WHM pages to $CGI_DIR"
install -d -m 0755 -o root -g root "$CGI_DIR"
install -m 0755 -o root -g root "$SRC/whm/app.cgi" "$SRC/whm/index.cgi" "$CGI_DIR/"
install -m 0644 -o root -g root "$SRC/whm/frame.tmpl" "$CGI_DIR/frame.tmpl"
install -d -m 0700 -o root -g root "$DATA_DIR"

echo "Registering with WHM"
/usr/local/cpanel/bin/register_appconfig "$SRC/whm/genhost_orphan.conf" >/dev/null

if [ ! -f "$CRON" ]; then
    # A random minute, so several servers do not all query DNS at the same moment.
    cat > "$CRON.tmp" <<CRONEOF
# GenHost Orphan Finder: nightly scan.
SHELL=/bin/sh
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
$((RANDOM % 60)) 4 * * * root $PHP $APP_DIR/bin/scan.php >/dev/null 2>&1
CRONEOF
    chmod 0644 "$CRON.tmp"
    mv -f "$CRON.tmp" "$CRON"
    echo "Added the nightly scan ($CRON)"
fi

echo
echo "Installed. Open WHM as root, find 'GenHost Orphan Finder' under Plugins and click Scan now."
echo "Or run the first scan here:  $PHP $APP_DIR/bin/scan.php"
