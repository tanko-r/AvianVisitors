<?php
// Run: php tests/cloudflare_access_harness.php  (needs php-cli with openssl)
// Signs Cloudflare Access style RS256 tokens with a throwaway key and checks
// that only a genuine, current token for this app's audience is accepted.

declare(strict_types=1);
require __DIR__ . '/../avian/api/cloudflare-access.php';

$failures = 0;
function check(string $name, bool $ok): void {
    global $failures;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n";
    if (!$ok) $failures++;
}
function b64u(string $raw): string { return rtrim(strtr(base64_encode($raw), '+/', '-_'), '='); }
function cert_for($key): string {
    $csr = openssl_csr_new(['commonName' => 'test'], $key, ['digest_alg' => 'sha256']);
    openssl_x509_export(openssl_csr_sign($csr, null, $key, 1, ['digest_alg' => 'sha256']), $pem);
    return $pem;
}
function sign_token($key, array $payload, string $kid = 'kid-1', string $alg = 'RS256'): string {
    $head = b64u(json_encode(['alg' => $alg, 'kid' => $kid, 'typ' => 'JWT']));
    $body = b64u(json_encode($payload));
    openssl_sign($head . '.' . $body, $sig, $key, OPENSSL_ALGO_SHA256);
    return $head . '.' . $body . '.' . b64u($sig);
}

$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
$other = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
$keys = ['kid-1' => cert_for($key)];
$loads = [];
$loader = function (string $team, bool $refresh) use (&$keys, &$loads): array {
    $loads[] = [$team, $refresh];
    return $keys;
};
$config = ['team_domain' => 'example.cloudflareaccess.com', 'aud' => str_repeat('ab', 32)];
$now = 1800000000;
$good = ['aud' => [$config['aud']], 'iss' => 'https://example.cloudflareaccess.com',
    'email' => 'viewer@example.com', 'exp' => $now + 600, 'iat' => $now - 10, 'nbf' => $now - 10];
$server = fn(string $token, string $remote = '127.0.0.1') =>
    ['REMOTE_ADDR' => $remote, 'HTTP_CF_ACCESS_JWT_ASSERTION' => $token];
$verify = fn(array $srv) => avian_cloudflare_access_email($srv, $config, $loader, $now);

check('genuine token returns the email', $verify($server(sign_token($key, $good))) === 'viewer@example.com');
check('string audience is accepted', $verify($server(sign_token($key, ['aud' => $config['aud']] + $good))) === 'viewer@example.com');
check('missing header is rejected', $verify(['REMOTE_ADDR' => '127.0.0.1']) === null);
check('non-loopback client is rejected', $verify($server(sign_token($key, $good), '192.168.68.63')) === null);
check('token signed by another key is rejected', $verify($server(sign_token($other, $good))) === null);
check('wrong audience is rejected', $verify($server(sign_token($key, ['aud' => [str_repeat('cd', 32)]] + $good))) === null);
check('wrong issuer is rejected', $verify($server(sign_token($key, ['iss' => 'https://evil.cloudflareaccess.com'] + $good))) === null);
check('expired token is rejected', $verify($server(sign_token($key, ['exp' => $now - 120] + $good))) === null);
check('not-yet-valid token is rejected', $verify($server(sign_token($key, ['nbf' => $now + 600] + $good))) === null);
check('missing email is rejected', $verify($server(sign_token($key, array_diff_key($good, ['email' => 1])))) === null);
check('alg other than RS256 is rejected', $verify($server(sign_token($key, $good, 'kid-1', 'HS256'))) === null);
$tampered = explode('.', sign_token($key, $good));
$tampered[1] = b64u(json_encode(['email' => 'admin@example.com'] + $good));
check('edited payload is rejected', $verify($server(implode('.', $tampered))) === null);
check('garbage token is rejected', $verify($server('not.a.jwt')) === null);

$loads = [];
check('unknown key id is rejected', $verify($server(sign_token($key, $good, 'kid-2'))) === null);
check('unknown key id triggers one key refresh', $loads === [['example.cloudflareaccess.com', false], ['example.cloudflareaccess.com', true]]);
$keys['kid-2'] = $keys['kid-1'];
check('rotated key is accepted after refresh', $verify($server(sign_token($key, $good, 'kid-2'))) === 'viewer@example.com');

putenv('AV_CF_ACCESS_CONFIG=' . __DIR__ . '/does-not-exist.json');
check('missing config disables the unlock', avian_cloudflare_access_email($server(sign_token($key, $good)), null, $loader, $now) === null);

echo $failures === 0 ? "cloudflare access harness: ok\n" : "cloudflare access harness: $failures failed\n";
exit($failures === 0 ? 0 : 1);
