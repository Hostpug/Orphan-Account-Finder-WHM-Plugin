#!/bin/bash
# GenHost Orphan Finder: uninstaller. Accounts are not touched.
#   bash uninstall.sh          remove the plugin, keep its settings and results
#   bash uninstall.sh --purge  remove those too
set -euo pipefail
[ "$(id -u)" -eq 0 ] || { echo "Run this as root." >&2; exit 1; }

if [ -x /usr/local/cpanel/bin/unregister_appconfig ]; then
    /usr/local/cpanel/bin/unregister_appconfig genhost_orphan >/dev/null 2>&1 || true
fi
rm -f /etc/cron.d/genhost-orphan
rm -rf /usr/local/cpanel/whostmgr/docroot/cgi/genhost-orphan /usr/local/genhost-orphan
if [ "${1:-}" = "--purge" ]; then
    rm -rf /var/cpanel/genhost-orphan
    echo "Removed the plugin and its data."
else
    echo "Removed the plugin. Its data is still in /var/cpanel/genhost-orphan."
fi
