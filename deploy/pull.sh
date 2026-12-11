#!/usr/bin/env bash
# Updates the Pi from git, as srs and without a password (uses the sudo rules that
# deploy/install-systemd.sh installs):
#   /var/www/srs-radio/deploy/pull.sh             pull, migrate, rebuild the cache
#   /var/www/srs-radio/deploy/pull.sh --restart   … and restart the radio (when on air) and the Jira monitor
# Dependencies (composer install) and system changes still need deploy.sh as root.
set -euo pipefail

DIR=/var/www/srs-radio
cd "$DIR"
console() { sudo -n -u www-data /usr/bin/php "$DIR/bin/console" "$@"; }

git pull --ff-only
console doctrine:migrations:migrate --no-interaction --allow-no-migration
# Production mode caches templates and config: without this a pull changes nothing on the site
console cache:clear

if [[ "${1:-}" == "--restart" ]]; then
    sudo -n /usr/bin/systemctl restart srs-jira-monitor.service
    if systemctl is-active --quiet srs-radio.service; then
        sudo -n /usr/bin/systemctl restart srs-radio.service
        echo "Radio restarted."
    else
        echo "Radio is off; it picks up the new code at its next start."
    fi
fi
