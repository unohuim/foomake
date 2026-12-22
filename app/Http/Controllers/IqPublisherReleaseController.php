<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use ZipArchive;

/** Operate the private publisher registry without letting an upload approve its own release. */
final class IqPublisherReleaseController extends Controller
{
    private const PRODUCT = 'foomake-referrals';

    private const SLUG = 'foomake-referrals-pro';

    /** Only the explicitly approved bytes may open production sales. */
    public static function approvedStable(): bool
    {
        $digest = config('services.iq.approved_stable_digest');

        return is_string($digest) && preg_match('/^[a-f0-9]{64}$/D', $digest)
            && DB::table('iq_publisher_channels as channel')->join('iq_publisher_releases as release', 'release.id', '=', 'channel.release_id')
                ->where('channel.product_id', self::PRODUCT)->where('channel.channel', 'stable')
                ->where('release.product_id', self::PRODUCT)->where('release.status', 'published')->where('release.sha256', $digest)->exists();
    }

    /** Store only validated private candidates, idempotently within the publisher actor. */
    public function store(Request $request, string $productId): JsonResponse
    {
        Gate::authorize('commercial-publisher-manage');
        abort_unless($productId === self::PRODUCT, 404);
        return $this->ingest($request, $productId, $this->requestDigest($request, 'candidate'), $request->user()->id, []);
    }

    /** Accept a candidate from the restricted GitHub credential, never from browser auth alone. */
    public function github(Request $request): JsonResponse
    {
        $secret = $request->bearerToken();
        $digest = (string) config('services.iq.candidate_ingest_digest');
        $repository = (string) config('services.iq.candidate_repository');
        abort_unless(preg_match('/^[a-f0-9]{64}$/D', $digest) && preg_match('~^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$~D', $repository)
            && is_string($secret) && preg_match('/^[a-f0-9]{64}$/D', $secret)
            && hash_equals($digest, hash('sha256', $secret)), 403);
        $source = $request->validate([
            'commit' => ['required', 'regex:/^[a-f0-9]{40}$/D'],
            'workflow_run' => ['required', 'string', 'max:255',
                'regex:~^https://github\.com/' . preg_quote($repository, '~') . '/actions/runs/[1-9][0-9]*$~D'],
        ]);

        return $this->ingest($request, self::PRODUCT, $this->requestDigest($request, 'github-candidate', $repository), null, [
            'source_commit' => $source['commit'], 'source_run' => $source['workflow_run'],
        ]);
    }

    /** Run the same immutable archive validation for manual and automated candidates. */
    private function ingest(Request $request, string $productId, string $requestKey, ?int $uploadBy, array $source): JsonResponse
    {
        abort_unless(class_exists(ZipArchive::class), 503);
        $data = $request->validate([
            'archive' => ['required', 'file', 'max:16384'],
            'version' => ['required', 'string', 'max:32', 'regex:/^\d+(?:\.\d+){1,3}$/D'],
            'sha256' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'size' => ['required', 'integer', 'min:1', 'max:16777216'],
            'compatibility' => ['required', 'array:php,wp,wc,free,iq'],
            'compatibility.php' => ['required', 'string', 'max:32', 'regex:/^\d+(?:\.\d+){1,3}$/D'],
            'compatibility.wp' => ['required', 'string', 'max:32', 'regex:/^\d+(?:\.\d+){1,3}$/D'],
            'compatibility.wc' => ['required', 'string', 'max:32', 'regex:/^\d+(?:\.\d+){1,3}$/D'],
            'compatibility.free' => ['required', 'string', 'max:32', 'regex:/^\d+(?:\.\d+){1,3}$/D'],
            'compatibility.iq' => ['sometimes', 'required', 'string', 'max:32', 'regex:/^\d+(?:\.\d+){1,3}$/D'],
            'changelog' => ['required', 'string', 'max:4000'],
        ]);
        $file = $data['archive'];
        unset($data['archive']);
        ksort($data['compatibility']);
        $data['size'] = (int) $data['size'];
        abort_unless($file->getSize() === $data['size'] && hash_file('sha256', $file->getPathname()) === $data['sha256']
            && $this->validArchive($file, $data['version'], $data['compatibility']), 422, 'The archive did not match the declared plugin metadata.');
        $data['compatibility'] = json_encode($data['compatibility'], JSON_THROW_ON_ERROR);
        $fingerprint = hash('sha256', json_encode($data + $source, JSON_THROW_ON_ERROR));
        $prior = DB::table('iq_publisher_releases')->where('request_digest', $requestKey)->first();
        if ($prior) {
            abort_unless(hash_equals($prior->input_digest, $fingerprint), 409);

            return $this->json(self::descriptor($prior), 200);
        }
        $id = (string) Str::uuid();
        $path = 'iq-releases/' . $id . '.zip';
        $disk = self::privateDisk();
        abort_unless($disk->putFileAs('iq-releases', $file, $id . '.zip', 'private') !== false, 503);
        try {
            DB::table('iq_publisher_releases')->insert([
                'id' => $id, 'product_id' => $productId, 'request_digest' => $requestKey, 'input_digest' => $fingerprint,
                'uploaded_by' => $uploadBy, 'uploaded_at' => now(),
            ] + $data + $source);
        } catch (UniqueConstraintViolationException) {
            $disk->delete($path);
            $prior = DB::table('iq_publisher_releases')->where('request_digest', $requestKey)->first();
            abort_unless($prior && hash_equals($prior->input_digest, $fingerprint), 409);

            return $this->json(self::descriptor($prior), 200);
        } catch (\Throwable $exception) {
            $disk->delete($path);
            throw $exception;
        }

        return $this->json(self::descriptor(DB::table('iq_publisher_releases')->where('id', $id)->firstOrFail()), 201);
    }

    /** Require an existing private volume outside every checkout in production. */
    public static function privateDisk(): FilesystemAdapter
    {
        if (! app()->environment(['local', 'testing'])) {
            $path = config('filesystems.disks.commercial-private.root');
            $root = is_string($path) && str_starts_with($path, '/') ? realpath($path) : false;
            $application = realpath(base_path());
            abort_unless($root !== false && $root !== '/' && $application !== false
                && is_dir($root) && is_readable($root) && is_writable($root), 503);
            $releases = dirname($application);
            $forbidden = [basename($releases) === 'releases' ? $releases : $application,
                realpath(public_path()), realpath((string) config('filesystems.disks.public.root'))];
            foreach (array_filter($forbidden) as $directory) {
                abort_if($root === $directory || str_starts_with($root, $directory . DIRECTORY_SEPARATOR)
                    || str_starts_with($directory, $root . DIRECTORY_SEPARATOR), 503);
            }
            $permissions = fileperms($root);
            abort_unless($permissions !== false && ($permissions & 0007) === 0, 503);
        }

        return Storage::disk('commercial-private');
    }

    /** Show private release candidates and channels to the publisher workspace. */
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('commercial-publisher-manage');
        $filters = $request->validate([
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'product_id' => ['sometimes', 'string', 'max:128'],
            'channel' => ['sometimes', Rule::in(['stable', 'beta', 'development'])],
        ]);
        $page = DB::table('iq_publisher_releases')->when(isset($filters['product_id']),
            fn ($query) => $query->where('product_id', $filters['product_id']))
            ->when(isset($filters['channel']), fn ($query) => $query->whereExists(
                fn ($channels) => $channels->from('iq_publisher_channels')
                    ->whereColumn('iq_publisher_channels.release_id', 'iq_publisher_releases.id')
                    ->where('channel', $filters['channel'])
            ))->orderBy('id')->cursorPaginate((int) ($filters['limit'] ?? 25));
        $items = $page->getCollection()->map(fn (object $row) => self::descriptor($row) + [
            'revision' => (int) $row->revision,
            'action_url' => route('admin.iq-commercial.release-actions', ['releaseId' => $row->id], false),
        ] + ($row->source_run ? ['commit' => $row->source_commit, 'workflow_run' => $row->source_run] : []));

        return $this->json(['items' => $items->all()] + ($page->nextCursor() ? ['next_cursor' => $page->nextCursor()->encode()] : []));
    }

    /** Publish, promote or withdraw explicitly using current administrator reauthentication. */
    public function moderate(Request $request, string $releaseId): JsonResponse
    {
        Gate::authorize('commercial-publisher-manage');
        $production = app()->environment('production');
        abort_unless($production || (app()->environment(['local', 'testing'])
            && config('services.iq.allow_release_publication') === true), 503);
        $input = $request->validate([
            'action' => ['required', Rule::in(['publish', 'promote', 'withdraw', 'emergency_publish'])],
            'channel' => ['required_unless:action,withdraw', 'prohibited_if:action,withdraw', Rule::in(['stable', 'beta', 'development'])],
            'reason' => ['required', 'string', 'max:4000'],
            'advisory_ref' => ['required_if:action,emergency_publish', 'string', 'max:255'],
            'expected_revision' => ['required', 'integer', 'min:0'],
            'password' => ['required', 'current_password:web'],
        ]);
        unset($input['password']);
        $key = $this->requestDigest($request, 'moderation');
        $fingerprint = hash('sha256', json_encode([$releaseId, $input], JSON_THROW_ON_ERROR));
        $id = DB::transaction(function () use ($releaseId, $input, $key, $fingerprint, $request, $production): string {
            DB::table('iq_publisher_trust_state')->where('id', 1)->lockForUpdate()->firstOrFail();
            $prior = DB::table('iq_publisher_release_actions')->where('request_digest', $key)->first();
            if ($prior) {
                abort_unless(hash_equals($prior->input_digest, $fingerprint), 409);

                return $prior->id;
            }
            $release = DB::table('iq_publisher_releases')->where('id', $releaseId)->lockForUpdate()->first();
            abort_unless($release, 404);
            $publish = in_array($input['action'], ['publish', 'emergency_publish'], true);
            abort_unless((int) $release->revision === (int) $input['expected_revision']
                && $release->status === ($publish ? 'candidate' : 'published'), 409);

            $withdraw = $input['action'] === 'withdraw';
            if ($withdraw) {
                DB::table('iq_publisher_channels')->where('release_id', $releaseId)->delete();
            } else {
                if ($production) {
                    $approved = config('services.iq.approved_stable_digest');
                    $trust = app(IqPublisherTrustController::class);
                    abort_unless($input['channel'] === 'stable' && is_string($approved)
                        && hash_equals($release->sha256, $approved) && $trust->productionKey('release')
                        && $trust->productionKey('entitlement'), 503);
                }
                abort_unless($this->storedDigestMatches($release), 409, 'The validated bytes are unavailable.');
                DB::table('iq_publisher_channels')->upsert([[
                    'product_id' => $release->product_id, 'channel' => $input['channel'], 'release_id' => $releaseId,
                ]], ['product_id', 'channel'], ['release_id']);
            }
            DB::table('iq_publisher_releases')->where('id', $releaseId)->increment('revision', 1, [
                'status' => $withdraw ? 'withdrawn' : 'published', 'released_at' => $release->released_at ?? now(),
            ]);
            $actionId = (string) Str::uuid();
            DB::table('iq_publisher_release_actions')->insert([
                'id' => $actionId, 'release_id' => $releaseId, 'actor_id' => $request->user()->id,
                'request_digest' => $key, 'input_digest' => $fingerprint, 'action' => $input['action'],
                'channel' => $input['channel'] ?? null, 'reason' => $input['reason'],
                'advisory_ref' => $input['advisory_ref'] ?? null, 'occurred_at' => now(),
            ]);

            return $actionId;
        }, 3);

        return $this->json(['id' => $id, 'state' => 'succeeded'], 202);
    }

    /** Return the existing Release contract without disclosing a private storage path. */
    public static function descriptor(object $row): array
    {
        $channels = DB::table('iq_publisher_channels')->where('release_id', $row->id)->orderBy('channel')->pluck('channel')->all();
        $metadata = [
            'id' => $row->id, 'product_id' => $row->product_id, 'slug' => self::SLUG, 'version' => $row->version,
            'status' => $row->status, 'origin' => 'private', 'channels' => $channels,
            'size' => (int) $row->size, 'sha256' => $row->sha256, 'changelog' => $row->changelog,
            'compatibility' => json_decode($row->compatibility, true, 8, JSON_THROW_ON_ERROR),
            'rollback_eligibility' => 'unverified',
        ];

        return $row->released_at ? $metadata + ['released_at' => Carbon::parse($row->released_at)->toIso8601String()] : $metadata;
    }

    /** Recheck the privately stored content before publication or promotion. */
    private function storedDigestMatches(object $release): bool
    {
        $stream = self::privateDisk()->readStream('iq-releases/' . $release->id . '.zip');
        if (! is_resource($stream)) {
            return false;
        }
        try {
            $hash = hash_init('sha256');

            return hash_update_stream($hash, $stream, (int) $release->size + 1) === (int) $release->size
                && hash_equals($release->sha256, hash_final($hash));
        } finally {
            fclose($stream);
        }
    }

    /** Inspect a bounded ZIP in place, without extracting or executing its contents. */
    private function validArchive(UploadedFile $file, string $version, array $compatibility): bool
    {
        $zip = new ZipArchive();
        if ($zip->open($file->getPathname(), ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
            return false;
        }
        try {
            if ($zip->numFiles > 3000) {
                return false;
            }
            $seen = [];
            $expanded = 0;
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $entry = $zip->statIndex($index);
                if (! $entry || ! preg_match('~^' . self::SLUG . '(?:/[A-Za-z0-9_. -]+)*/?$~D', $entry['name'])
                    || preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $entry['name'])
                    || (int) ($entry['encryption_method'] ?? 0) !== 0) {
                    return false;
                }
                $name = strtolower(rtrim($entry['name'], '/'));
                if (isset($seen[$name]) || preg_match('~(?:^|/)(?:\.env|\.htaccess|\.user\.ini)(?:$|/)|\.(?:pem|key|p12|pfx|zip)$~D', $name)) {
                    return false;
                }
                $seen[$name] = true;
                $expanded += $entry['size'];
                if ($expanded > 64 * 1024 * 1024) {
                    return false;
                }
                if ($zip->getExternalAttributesIndex($index, $system, $attributes) && $system === ZipArchive::OPSYS_UNIX
                    && ! in_array(($attributes >> 16) & 0170000, [0, 0040000, 0100000], true)) {
                    return false;
                }
            }
            return $this->matchesArchiveMetadata($zip, $version, $compatibility);
        } finally {
            $zip->close();
        }
    }

    /** Check declared compatibility floors against the exact plugin bytes under review. */
    private function matchesArchiveMetadata(ZipArchive $zip, string $version, array $compatibility): bool
    {
        $prefix = self::SLUG . '/';
        $header = $zip->getFromName($prefix . self::SLUG . '.php', 8192);
        $readme = $zip->getFromName($prefix . 'readme.txt', 8192);
        if (! is_string($header) || ! is_string($readme)) {
            return false;
        }
        foreach ([
            'Plugin Name' => 'Foomake Referrals Pro', 'Version' => $version,
            'Requires PHP' => $compatibility['php'], 'Requires at least' => $compatibility['wp'],
            'WC requires at least' => $compatibility['wc'],
        ] as $field => $value) {
            if (! preg_match('~^[ \t/*#@]*' . $field . ':[ \t]*' . preg_quote($value, '~') . '[ \t]*\r?$~mi', $header)) {
                return false;
            }
        }
        if (! preg_match('~\bReferrals Free ' . preg_quote($compatibility['free'], '~') . ' or later\b~', $readme)) {
            return false;
        }
        $entitlement = $zip->getFromName($prefix . 'keys/entitlement-root.pub', 128);
        $release = $zip->getFromName($prefix . 'keys/release-root.pub', 128);
        if ($entitlement === false && $release === false) {
            return ! isset($compatibility['iq']);
        }

        return isset($compatibility['iq']) && is_string($entitlement) && is_string($release)
            && trim($entitlement) === config('services.iq.publisher_roots.entitlement')
            && trim($release) === config('services.iq.publisher_roots.release')
            && trim($entitlement) !== trim($release)
            && preg_match('~rotating publisher keys requires IQ ' . preg_quote($compatibility['iq'], '~') . ' or later\b~', $readme);
    }

    /** Scope transport retries to the actor and publisher operation. */
    private function requestDigest(Request $request, string $operation, ?string $principal = null): string
    {
        $key = $request->header('Idempotency-Key');
        abort_unless(is_string($key) && preg_match('/^[!-~]{16,128}$/D', $key), 422, 'An idempotency key is required.');

        return hash('sha256', $operation . ':' . ($principal ?? $request->user()->id) . ':' . $key);
    }

    /** Keep administrative views out of shared caches. */
    private function json(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, ['Cache-Control' => 'no-store']);
    }
}
