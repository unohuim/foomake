<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** Publish pre-signed public trust sets without ingesting issuer private keys. */
final class IqPublisherTrustController extends Controller
{
    /** Verify an operator-supplied keyset and preserve historical key lifecycle constraints. */
    public function store(Request $request, string $purpose): JsonResponse
    {
        Gate::authorize('commercial-publisher-manage');
        $input = $request->validate([
            'signed_keyset' => ['required', 'string', 'max:8192'],
            'password' => ['required', 'current_password:web'],
        ]);
        $envelope = $input['signed_keyset'];
        $claims = $this->verify($purpose, $envelope);
        abort_unless($claims !== null, 422, 'The signed public keyset is invalid.');
        $status = DB::transaction(function () use ($purpose, $claims, $envelope, $request): int {
            DB::table('iq_publisher_trust_state')->where('id', 1)->lockForUpdate()->firstOrFail();
            $head = $this->latest($purpose);
            if ($head && (int) $head->revision === $claims['revision'] && hash_equals($head->envelope, $envelope)) {
                return 200;
            }
            if ($head && (int) $head->revision >= $claims['revision']) {
                return 409;
            }
            if (! $this->recordKeyTransitions($purpose, $claims['keys'])) {
                return 409;
            }
            DB::table('iq_publisher_keysets')->insert([
                'purpose' => $purpose, 'revision' => $claims['revision'], 'expires_at' => $claims['expires'],
                'envelope' => $envelope, 'approved_by' => $request->user()->id, 'approved_at' => now(),
            ]);

            return 201;
        }, 3);
        abort_if($status === 409, 409, 'The keyset revision or key transition conflicts with publisher history.');

        return $this->result($purpose, $claims, $envelope, $status);
    }

    /**
     * Present only root-verified, newer public keysets to the publisher operator.
     *
     * @return list<array{purpose: string, revision: int, signed_keyset: string, url: string}>
     */
    public function prepared(): array
    {
        Gate::authorize('commercial-publisher-manage');

        $prepared = [];
        foreach (['entitlement', 'release'] as $purpose) {
            $envelope = config('services.iq.prepared_keysets.' . $purpose);
            $claims = is_string($envelope) && strlen($envelope) <= 8192 ? $this->verify($purpose, $envelope) : null;
            if ($claims === null || (int) ($this->latest($purpose)->revision ?? -1) >= $claims['revision']) {
                continue;
            }

            $prepared[] = [
                'purpose' => $purpose,
                'revision' => $claims['revision'],
                'signed_keyset' => $envelope,
                'url' => route('admin.iq-commercial.trust', ['purpose' => $purpose], absolute: false),
            ];
        }

        return $prepared;
    }

    /** Give clients the newest currently valid, root-verified public keyset. */
    public function show(string $purpose): JsonResponse
    {
        $head = $this->latest($purpose);
        $claims = $head ? $this->verify($purpose, $head->envelope) : null;
        abort_unless($claims !== null, 404);

        return $this->result($purpose, $claims, $head->envelope);
    }

    /** Resolve the approved lease ceiling for a key in the requested signing authority. */
    public function signingKeyDeadline(string $purpose, string $fingerprint, bool $issue): ?int
    {
        $head = $this->latest($purpose);
        $claims = $head ? $this->verify($purpose, $head->envelope) : null;
        $now = now()->timestamp;
        foreach ($claims['keys'] ?? [] as $key) {
            if ($key['active_at'] <= $now && $now < $key['retire_at']
                && ($key['status'] === 'active' || (! $issue && $key['status'] === 'retiring'))
                && hash_equals($fingerprint, hash('sha256', base64_decode($key['public_key_b64'], true)))) {
                return min($key['retire_at'], $claims['expires']);
            }
        }

        return null;
    }

    /** Resolve the isolated online public key only while the current keyset authorizes issuance. */
    public function productionKey(string $purpose): ?array
    {
        $signers = config('services.iq.production_signers');
        $public = $signers[$purpose]['public_key'] ?? null;
        $path = $signers[$purpose]['socket'] ?? null;
        if (! app()->environment('production') || ! $this->publicKey($public)
            || ($signers['entitlement']['public_key'] ?? null) === ($signers['release']['public_key'] ?? null)
            || ! is_string($path) || ! str_starts_with($path, '/run/foomake-signing/')
            || $path !== '/run/foomake-signing/' . $purpose . '/sign.sock'
            || ! @is_readable($path) || @filetype($path) !== 'socket') {
            return null;
        }
        $bytes = base64_decode($public, true);
        $fingerprint = hash('sha256', $bytes);
        $deadline = $this->signingKeyDeadline($purpose, $fingerprint, issue: true);

        return $deadline === null ? null : ['public' => $bytes, 'path' => $path, 'deadline' => $deadline, 'fingerprint' => $fingerprint];
    }

    /** Send exact contract bytes to a local signing identity and verify its reply before use. */
    public function productionSignature(array $key, string $payload): ?string
    {
        if (strlen($payload) > 8192 || ! function_exists('sodium_crypto_sign_verify_detached')) {
            return null;
        }
        $socket = @stream_socket_client('unix://' . $key['path'], $error, $message, 0.5);
        if (! is_resource($socket)) {
            return null;
        }
        try {
            stream_set_timeout($socket, 1);
            $frame = $payload . "\n";
            if (@fwrite($socket, $frame) !== strlen($frame)) {
                return null;
            }
            $reply = @fgets($socket, 128);
            $signature = is_string($reply) ? base64_decode(rtrim($reply, "\r\n"), true) : false;
            if (! is_string($signature) || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES
                || ! sodium_crypto_sign_verify_detached($signature, $payload, $key['public'])) {
                return null;
            }

            return base64_encode($signature);
        } finally {
            fclose($socket);
        }
    }

    /** Return only the highest revision as expiration or root mismatch must fail closed. */
    private function latest(string $purpose): ?object
    {
        return DB::table('iq_publisher_keysets')->where('purpose', $purpose)->orderByDesc('revision')->first();
    }

    /** Verify the standard-base64 payload with the correct purpose-specific bootstrap key. */
    private function verify(string $purpose, string $envelope): ?array
    {
        $roots = config('services.iq.publisher_roots');
        if (! function_exists('sodium_crypto_sign_verify_detached') || ! is_array($roots)
            || ! $this->publicKey($roots['release'] ?? null) || ! $this->publicKey($roots['entitlement'] ?? null)
            || $roots['release'] === $roots['entitlement'] || substr_count($envelope, '.') !== 1) {
            return null;
        }
        [$payload, $signature] = explode('.', $envelope);
        $decoded = base64_decode($payload, true);
        $proof = base64_decode($signature, true);
        if ($decoded === false || $proof === false || base64_encode($decoded) !== $payload
            || base64_encode($proof) !== $signature || strlen($proof) !== SODIUM_CRYPTO_SIGN_BYTES
            || ! sodium_crypto_sign_verify_detached($proof, $payload, base64_decode($roots[$purpose], true))) {
            return null;
        }
        $data = json_decode($decoded, true, 12);
        if (! is_array($data)) {
            return null;
        }
        $values = Validator::make(['envelope' => $data], [
            'envelope' => ['required', 'array:format_version,purpose,issuer,audience,kid,issued_at,nbf,exp,claims'],
            'envelope.format_version' => ['required', 'integer', Rule::in([1])],
            'envelope.purpose' => ['required', Rule::in(['keyset'])],
            'envelope.issuer' => ['required', Rule::in(['foomake.com'])],
            'envelope.audience' => ['required', Rule::in(['foomake-iq'])],
            'envelope.kid' => ['required', Rule::in([$purpose . '-root'])],
            'envelope.issued_at' => ['required', 'integer', 'min:0', 'lte:envelope.nbf'],
            'envelope.nbf' => ['required', 'integer', 'min:0', 'max:' . now()->timestamp],
            'envelope.exp' => ['required', 'integer', 'min:' . (now()->timestamp + 1)],
            'envelope.claims' => ['required', 'array:signing_purpose,revision,keys'],
            'envelope.claims.signing_purpose' => ['required', Rule::in([$purpose])],
            'envelope.claims.revision' => ['required', 'integer', 'min:0'],
            'envelope.claims.keys' => ['required', 'array', 'list', 'min:1', 'max:100'],
            'envelope.claims.keys.*' => ['required', 'array:kid,use,status,active_at,retire_at,public_key_b64'],
            'envelope.claims.keys.*.kid' => ['required', 'regex:/^[a-z0-9][a-z0-9-]{0,127}$/D', 'distinct:strict'],
            'envelope.claims.keys.*.use' => ['required', Rule::in([$purpose])],
            'envelope.claims.keys.*.status' => ['required', Rule::in(['active', 'retiring', 'revoked'])],
            'envelope.claims.keys.*.public_key_b64' => ['required', 'string', 'distinct:strict', Rule::notIn(array_values($roots))],
            'envelope.claims.keys.*.active_at' => ['required', 'integer', 'min:0'],
            'envelope.claims.keys.*.retire_at' => ['required', 'integer', 'gt:envelope.claims.keys.*.active_at'],
        ]);
        if ($values->fails() || $data['format_version'] !== 1 || ! is_int($data['issued_at'])
            || ! is_int($data['nbf']) || ! is_int($data['exp']) || ! is_int($data['claims']['revision'])) {
            return null;
        }
        foreach ($data['claims']['keys'] as $key) {
            if (! $this->publicKey($key['public_key_b64']) || ! is_int($key['active_at']) || ! is_int($key['retire_at'])) {
                return null;
            }
        }

        return $data['claims'] + ['expires' => $data['exp']];
    }

    /** Accept only canonical Ed25519 public key encodings. */
    private function publicKey(?string $value): bool
    {
        return $value !== null && preg_match('/^[A-Za-z0-9+\/]{43}=$/D', $value) === 1
            && base64_encode(base64_decode($value, true)) === $value;
    }

    /** Record retirement and revocation permanently, and reject cross-purpose key reuse. */
    private function recordKeyTransitions(string $purpose, array $keys): bool
    {
        $previous = DB::table('iq_publisher_public_keys')->where('purpose', $purpose)->get()->keyBy('kid');
        $next = array_column($keys, null, 'kid');
        foreach ($previous as $kid => $old) {
            if (! isset($next[$kid]) && $old->status !== 'revoked' && (int) $old->retire_at > now()->timestamp) {
                return false;
            }
        }
        $rows = [];
        foreach ($keys as $key) {
            $fingerprint = hash('sha256', base64_decode($key['public_key_b64'], true));
            $old = $previous->get($key['kid']);
            if ($old && (! hash_equals($old->fingerprint, $fingerprint) || (int) $old->active_at !== $key['active_at']
                || (($old->status === 'revoked' || (int) $old->retire_at <= now()->timestamp) && $key['status'] !== 'revoked')
                || ($old->status === 'retiring' && ($key['status'] === 'active' || $key['retire_at'] > (int) $old->retire_at)))) {
                return false;
            }
            if (! $old && DB::table('iq_publisher_public_keys')->where('fingerprint', $fingerprint)->exists()) {
                return false;
            }
            $rows[] = [
                'purpose' => $purpose, 'kid' => $key['kid'], 'fingerprint' => $fingerprint,
                'active_at' => $key['active_at'], 'retire_at' => $key['retire_at'], 'status' => $key['status'],
            ];
        }
        DB::table('iq_publisher_public_keys')->upsert($rows, ['purpose', 'kid'], ['retire_at', 'status']);

        return true;
    }

    /** Render only public signed trust information. */
    private function result(string $purpose, array $claims, string $envelope, int $status = 200): JsonResponse
    {
        return response()->json([
            'purpose' => $purpose, 'revision' => $claims['revision'],
            'expires_at' => Carbon::createFromTimestampUTC($claims['expires'])->toIso8601String(),
            'signed_keyset' => $envelope,
        ], $status, ['Cache-Control' => 'no-store']);
    }
}
