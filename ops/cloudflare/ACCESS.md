# Cloudflare Access for birdnet.rigid-dreamy-sweep.us

Set up 2026-11-30 at David's request: the whole app on the public tunnel
hostname sits behind Cloudflare Access. The frame, the home LAN and Tailscale
do not pass through Cloudflare and are unaffected.

- Access application "Avian Visitors" on team `tanko-r`, one-time PIN login,
  30-day (730h) session. Its single allow policy lists the permitted emails;
  add or remove people in the Cloudflare Zero Trust dashboard (Access →
  Applications → Avian Visitors → Policies).
- cloudflared on the Pi also checks the Access token itself
  (`originRequest.access` with `required: true`, `teamName: tanko-r` and the
  app's audience tag) on the birdnet ingress in `/etc/cloudflared/config.yml`.
  Backup of the earlier file: `config.yml.bak-pre-access-20261130`.
- The app accepts a verified Access sign-in only for the Cornell reference
  player (`avian/api/cloudflare-access.php`, used by `typical-birdsong.php`).
  It checks the RS256 signature against the team's published keys, issuer,
  audience, lifetime and that the request came from local cloudflared. It never
  unlocks the admin menu. Its settings live in
  `/var/lib/avian-visitors/cloudflare-access.json` (root:caddy 0640):

  ```json
  {"team_domain": "tanko-r.cloudflareaccess.com", "aud": "<64-hex audience tag>"}
  ```

  Without that file the unlock is off and the old admin-menu sign-in applies.

Test the verifier with `php tests/cloudflare_access_harness.php` (php-cli and
openssl).
