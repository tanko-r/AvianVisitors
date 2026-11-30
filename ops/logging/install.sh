#!/bin/sh
# Run as root on the Pi: sudo sh ops/logging/install.sh
set -eu
here=$(dirname "$0")
install -d -o root -g root -m 0755 /etc/systemd/journald.conf.d
install -o root -g root -m 0644 "$here/50-avian-journal.conf" \
    /etc/systemd/journald.conf.d/50-avian-journal.conf
systemd-tmpfiles --create --prefix /var/log/journal
systemctl restart systemd-journald
journalctl --flush
journalctl --header -q | grep -m1 -E '^File path:' || true
journalctl --disk-usage
