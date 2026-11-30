<?php
// Cloudflare Access sign-in check for requests that arrive through the local
// cloudflared tunnel. Cloudflare signs an RS256 JWT for every request that
// passed the Access login; this file verifies that signature, issuer, audience
// and lifetime against the team's published keys. A header alone is never
// trusted. The result is deliberately narrow: callers use it to unlock
// viewer-level features (reference sounds), never the admin menu.

declare(strict_types=1);

const AVIAN_CF_ACCESS_CONFIG = '/var/lib/avian-visitors/cloudflare-access.json';
const AVIAN_CF_ACCESS_KEY_TTL = 3600;
const AVIAN_CF_ACCESS_LEEWAY = 60;

function avian_cf_access_config(): ?array {
    $path = AVIAN_CF_ACCESS_CONFIG;
    // CLI-only override keeps tests away from the real station config.
    if (PHP_SAPI === 'cli') {
        $override = getenv('AV_CF_ACCESS_CONFIG');
        if (is_string($override) && $override !== '') $path = $override;
    }
    $raw = @file_get_contents($path);
    if (!is_string($raw) || strlen($raw) > 4096) return null;
    $config = json_decode($raw, true);
    if (!is_array($config)) return null;
    $team = $config['team_domain'] ?? null;
    $aud = $config['aud'] ?? null;
    if (!is_string($team) || preg_match('/\A[a-z0-9-]+\.cloudflareaccess\.com\z/D', $team) !== 1) return null;
    if (!is_string($aud) || preg_match('/\A[a-f0-9]{64}\z/D', $aud) !== 1) return null;
    return ['team_domain' => $team, 'aud' => $aud];
}

function avian_cf_access_b64(string $part): ?string {
    if ($part === '' || preg_match('/\A[A-Za-z0-9_-]+\z/D', $part) !== 1) return null;
    $decoded = base64_decode(strtr($part, '-_', '+/') . str_repeat('=', (4 - strlen($part) % 4) % 4), true);
    return is_string($decoded) ? $decoded : null;
}

/** @return array<string,string> kid => PEM certificate */
function avian_cf_access_parse_keys(string $raw): array {
    $decoded = json_decode($raw, true);
    $keys = [];
    foreach ((is_array($decoded) ? ($decoded['public_certs'] ?? []) : []) as $entry) {
        if (is_array($entry) && is_string($entry['kid'] ?? null) && is_string($entry['cert'] ?? null)) {
            $keys[$entry['kid']] = $entry['cert'];
        }
    }
    return $keys;
}

/** @return array<string,string> */
function avian_cf_access_keys(string $team, bool $refresh): array {
    $cache = sys_get_temp_dir() . '/avian-cf-access-' . hash('sha256', $team) . '.json';
    $age = @filemtime($cache);
    if (!$refresh && $age !== false && time() - $age < AVIAN_CF_ACCESS_KEY_TTL) {
        $keys = avian_cf_access_parse_keys((string)@file_get_contents($cache));
        if ($keys) return $keys;
    }
    // A forced refresh (unknown key id) is limited to once a minute.
    if ($refresh && $age !== false && time() - $age < 60) {
        return avian_cf_access_parse_keys((string)@file_get_contents($cache));
    }
    $context = stream_context_create(['http' => ['timeout' => 5, 'ignore_errors' => false]]);
    $raw = @file_get_contents('https://' . $team . '/cdn-cgi/access/certs', false, $context, 0, 65536);
    if (!is_string($raw)) return avian_cf_access_parse_keys((string)@file_get_contents($cache));
    $keys = avian_cf_access_parse_keys($raw);
    if ($keys) {
        $temp = @tempnam(sys_get_temp_dir(), 'avian-cf-access-');
        if ($temp !== false && @file_put_contents($temp, $raw) !== false) {
            @rename($temp, $cache);
        } elseif ($temp !== false) {
            @unlink($temp);
        }
    }
    return $keys;
}

/**
 * Returns the signed-in email for a verified Access request, otherwise null.
 * $keyLoader(team, refresh) and $now exist for tests.
 */
function avian_cloudflare_access_email(array $server, ?array $config = null, ?callable $keyLoader = null, ?int $now = null): ?string {
    // Only cloudflared on this Pi reaches Caddy from loopback with Access headers.
    $remote = (string)($server['REMOTE_ADDR'] ?? '');
    if ($remote !== '127.0.0.1' && $remote !== '::1') return null;
    $config ??= avian_cf_access_config();
    if ($config === null) return null;
    $token = (string)($server['HTTP_CF_ACCESS_JWT_ASSERTION'] ?? '');
    if ($token === '' || strlen($token) > 8192) return null;
    $parts = explode('.', $token);
    if (count($parts) !== 3) return null;
    [$headerRaw, $payloadRaw, $signature] = array_map('avian_cf_access_b64', $parts);
    if ($headerRaw === null || $payloadRaw === null || $signature === null) return null;
    $header = json_decode($headerRaw, true);
    $payload = json_decode($payloadRaw, true);
    if (!is_array($header) || !is_array($payload)) return null;
    if (($header['alg'] ?? '') !== 'RS256' || !is_string($header['kid'] ?? null)) return null;

    $keyLoader ??= 'avian_cf_access_keys';
    $keys = $keyLoader($config['team_domain'], false);
    if (!isset($keys[$header['kid']])) $keys = $keyLoader($config['team_domain'], true);
    $pem = $keys[$header['kid']] ?? null;
    if (!is_string($pem)) return null;
    $public = @openssl_pkey_get_public($pem);
    if ($public === false) return null;
    if (openssl_verify($parts[0] . '.' . $parts[1], $signature, $public, OPENSSL_ALGO_SHA256) !== 1) return null;

    $now ??= time();
    $aud = $payload['aud'] ?? null;
    $audiences = is_array($aud) ? $aud : [$aud];
    if (!in_array($config['aud'], $audiences, true)) return null;
    if (($payload['iss'] ?? '') !== 'https://' . $config['team_domain']) return null;
    if (!is_int($payload['exp'] ?? null) || $payload['exp'] < $now - AVIAN_CF_ACCESS_LEEWAY) return null;
    if (isset($payload['nbf']) && (!is_int($payload['nbf']) || $payload['nbf'] > $now + AVIAN_CF_ACCESS_LEEWAY)) return null;
    if (isset($payload['iat']) && (!is_int($payload['iat']) || $payload['iat'] > $now + AVIAN_CF_ACCESS_LEEWAY)) return null;
    $email = $payload['email'] ?? null;
    if (!is_string($email) || $email === '' || strlen($email) > 254) return null;
    return $email;
}
