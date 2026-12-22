#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Sign the existing IQ wire transcripts in a dedicated local service identity.
 * The socket directory's group ACL is the authorization boundary.
 */
if (PHP_SAPI !== 'cli' || count($argv) !== 3 || ! in_array($argv[1], ['entitlement', 'release'], true)
    || ! function_exists('sodium_crypto_sign_seed_keypair') || ! function_exists('posix_geteuid')) {
    exit(64);
}

[$script, $purpose, $seedPath] = $argv;
$socketPath = "/run/foomake-signing/{$purpose}/sign.sock";
$seedStat = is_link($seedPath) ? false : @stat($seedPath);
if (! is_file($seedPath) || ! $seedStat || $seedStat['uid'] !== posix_geteuid()
    || ($seedStat['mode'] & 0077) !== 0 || $seedStat['size'] !== 32
    || file_exists($socketPath) || is_link($socketPath)) {
    exit(78);
}
$seed = @file_get_contents($seedPath);
if (! is_string($seed) || strlen($seed) !== SODIUM_CRYPTO_SIGN_SEEDBYTES) {
    exit(78);
}
$pair = sodium_crypto_sign_seed_keypair($seed);
sodium_memzero($seed);
$key = sodium_crypto_sign_secretkey($pair);
$fingerprint = hash('sha256', sodium_crypto_sign_publickey($pair));
sodium_memzero($pair);

umask(0117);
$server = @stream_socket_server('unix://' . $socketPath);
if (! is_resource($server)) {
    sodium_memzero($key);
    exit(73);
}
register_shutdown_function(static function () use ($socketPath): void {
    @unlink($socketPath);
});

while ($client = @stream_socket_accept($server, -1)) {
    stream_set_timeout($client, 1);
    $line = @fgets($client, 8194);
    $payload = is_string($line) && str_ends_with($line, "\n") ? substr($line, 0, -1) : '';
    $raw = base64_decode($payload, true);
    $claims = $raw !== false && base64_encode($raw) === $payload ? json_decode($raw, true, 8) : null;
    $now = time();
    $allowed = is_array($claims) && ($purpose === 'entitlement'
        ? ($claims['product'] ?? null) === 'foomake-referrals-pro' && is_string($claims['installation'] ?? null)
            && is_string($claims['site'] ?? null) && is_int($claims['nbf'] ?? null) && is_int($claims['exp'] ?? null)
            && $claims['nbf'] >= $now - 10 && $claims['nbf'] <= $now + 1
            && $claims['exp'] > $now && $claims['exp'] <= $claims['nbf'] + 604800
        : ($claims['slug'] ?? null) === 'foomake-referrals-pro' && is_string($claims['version'] ?? null)
            && is_string($claims['sha256'] ?? null) && preg_match('/^[a-f0-9]{64}$/D', $claims['sha256'])
            && is_int($claims['size'] ?? null) && $claims['size'] > 0 && $claims['size'] <= 16777216
            && is_string($claims['url'] ?? null) && str_starts_with($claims['url'], 'https://foomake.com/')
            && is_int($claims['expires'] ?? null) && $claims['expires'] > $now && $claims['expires'] <= $now + 300);
    $signature = $allowed ? base64_encode(sodium_crypto_sign_detached($payload, $key)) : '';
    @fwrite($client, $signature . "\n");
    fclose($client);
    fwrite(STDERR, json_encode([
        'purpose' => $purpose, 'key' => $fingerprint, 'result' => $allowed ? 'signed' : 'denied',
    ], JSON_THROW_ON_ERROR) . "\n");
}
sodium_memzero($key);
