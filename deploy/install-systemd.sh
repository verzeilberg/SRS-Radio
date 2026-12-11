#!/usr/bin/env bash
# Moves the radio from root's cron job to systemd and switches the app to production mode.
# Run once on the Pi:
#   sudo /var/www/srs-radio/deploy/install-systemd.sh
#
# Afterwards the radio always runs as www-data: Mon–Fri 09:00–17:05 by timer, or started from
# the admin page. srs can update without root via deploy/pull.sh.
set -euo pipefail

DIR=/var/www/srs-radio
cd "$DIR"

if [[ $EUID -ne 0 ]]; then
    echo "Run this script with sudo." >&2
    exit 1
fi

step() { echo; echo "== $1"; }

step "1. Root's cron job for the radio"
if crontab -l 2>/dev/null | grep -q 'radio:start'; then
    backup="/root/crontab.backup-$(date +%Y%m%d-%H%M%S)"
    crontab -l > "$backup"
    echo "Removing these lines (backup: $backup):"
    grep 'radio:start' "$backup" | sed 's/^/   /'
    grep -v 'radio:start' "$backup" | crontab -
else
    echo "No radio:start line in root's crontab."
fi
for user in www-data srs; do
    if crontab -u "$user" -l 2>/dev/null | grep -q 'radio:start'; then
        echo "NOTE: the crontab of $user also starts the radio; remove that line yourself (crontab -u $user -e)."
    fi
done

step "2. systemd units"
install -m 644 deploy/systemd/srs-radio.service deploy/systemd/srs-radio-start.timer \
    deploy/systemd/srs-radio-stop.timer deploy/systemd/srs-radio-stop.service \
    deploy/systemd/srs-radio-start.path /etc/systemd/system/
systemctl daemon-reload
echo "Installed srs-radio.service, its start/stop timers and the start flag watcher."

step "3. Sudo rules so srs can deploy without a password"
rules=/etc/sudoers.d/srs-radio-deploy
cat > "$rules.tmp" <<'RULES'
# srs updates the Pi over SSH (deploy/pull.sh): console commands as the web server's user,
# and restarting the radio and the Jira monitor.
srs ALL=(www-data) NOPASSWD: /usr/bin/php /var/www/srs-radio/bin/console *
srs ALL=(root) NOPASSWD: /usr/bin/systemctl restart srs-radio.service, /usr/bin/systemctl start srs-radio.service, /usr/bin/systemctl stop srs-radio.service, /usr/bin/systemctl restart srs-jira-monitor.service
RULES
chmod 440 "$rules.tmp"
if visudo -c -q -f "$rules.tmp"; then
    mv "$rules.tmp" "$rules"
    echo "Installed $rules."
else
    rm -f "$rules.tmp"
    echo "ERROR: the sudo rules did not validate; nothing installed." >&2
    exit 1
fi

step "4. Production mode"
set_env() {
    if grep -q "^$1=" .env.local; then
        sed -i "s/^$1=.*/$1=$2/" .env.local
    else
        printf '%s=%s\n' "$1" "$2" >> .env.local
    fi
}
set_env APP_ENV prod
set_env APP_DEBUG 0
grep -E '^APP_(ENV|DEBUG)=' .env.local | sed 's/^/   /'

step "5. Files, database and cache"
mkdir -p var/log
chown -R www-data:www-data var public/sounds
chmod 2775 var/log
sudo -u www-data php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration
sudo -u www-data php bin/console cache:clear
sudo -u www-data php bin/console cache:warmup

step "6. Stop the radio that root's cron job started"
pids=$(pgrep -f '^(/usr/bin/)?php .*bin/console radio:start' || true)
if [[ -n "$pids" ]]; then
    echo "Stopping PID(s) $pids ..."
    kill -TERM $pids || true
    for _ in $(seq 1 45); do
        sleep 1
        pgrep -f '^(/usr/bin/)?php .*bin/console radio:start' > /dev/null || break
    done
    pids=$(pgrep -f '^(/usr/bin/)?php .*bin/console radio:start' || true)
    [[ -n "$pids" ]] && kill -KILL $pids || true
fi
rm -f var/radio.pid

step "7. Enable and start"
systemctl enable --now srs-radio-start.timer srs-radio-stop.timer srs-radio-start.path
systemctl restart srs-jira-monitor.service
systemctl reload php8.4-fpm
# Within broadcasting hours the radio goes back on air right away
# 10#: "0930" would otherwise be read as an (invalid) octal number
now=$((10#$(date +%H%M)))
if [[ $(date +%u) -le 5 && $now -ge 900 && $now -lt 1705 ]]; then
    systemctl start srs-radio.service
fi

step "Done"
systemctl --no-pager list-timers 'srs-radio-*'
echo
systemctl --no-pager --lines=5 status srs-radio.service || true
