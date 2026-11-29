# One-time reset on recipient Wi-Fi

When armed, the root-only state file under `/var/lib/avian-visitors/rubennet-reset/`
binds the reset to the saved `Don WiFi` NetworkManager profile's UUID and its
`RubenNET` SSID. A dispatcher event starts the service as soon as Wi-Fi comes
up; a two-minute timer also checks after boot or a missed event.

The service records `started` durably before invoking the existing
`avian-educators clear-all` maintenance transaction. A successful run records
`complete`. A failure records `failed`; an interrupted run remains `started`.
Neither is automatically retried, to avoid deleting new detections twice. The
existing Educators maintenance recovery may resume an interrupted transaction
on reboot. Inspect that recovery and the journal before taking further action.

Check the local status without printing private state:

```sh
sudo /usr/local/lib/avianvisitors/reset-on-rubennet.py --status
systemctl status avian-rubennet-reset.timer
journalctl -u avian-rubennet-reset.service
```

Only an explicit owner request authorizes arming or re-arming this destructive
operation. The normal Pi reset clears detections, recordings, charts and any
Educators listening history; it does not delete the separate development-PC
backups or the reference-sound library. BirdWeather remains separately disabled
until its station token and accurate current location are configured.
