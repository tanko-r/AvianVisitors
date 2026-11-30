# System journal

Raspberry Pi OS keeps the journal in RAM only (about 36 MB here). On
2026-11-30 a live-stream timestamp fault logged 2,500 lines a minute, filled
that space in about 15 minutes and erased the only record of why the
RubenNET reset failed. A reboot also erases everything.

`50-avian-journal.conf` makes the journal persistent under `/var/log/journal`
(capped at 200 MB, 3 months, keeping 2 GB free) and limits each service to
1,000 lines a minute. Install or reinstall with:

```sh
sudo sh ops/logging/install.sh
```

Useful checks: `journalctl --list-boots`, `journalctl -b -1` (previous boot),
`journalctl --disk-usage`, and `journalctl -g Suppressed` to find services
that hit the rate limit. Roll back by deleting
`/etc/systemd/journald.conf.d/50-avian-journal.conf` and restarting
`systemd-journald`.
