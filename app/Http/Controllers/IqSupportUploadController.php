<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\User;
use App\Notifications\IqSupportConfirmation;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/** Stage site-scoped screenshots without exposing files before an approved scan. */
final class IqSupportUploadController extends Controller
{
    private const MAX_BYTES = 5 * 1024 * 1024;
    private const GRANT_SECONDS = 300;
    private const MAX_STAGED_PER_INSTALLATION = 3;
    private const DIRECTORY = 'iq-support/quarantine/';

    /** Open a write-only capability scoped to the active installation and exact byte identity. */
    public function start(Request $request): JsonResponse
    {
        abort_unless(app()->environment(['local', 'testing']), 404);
        $bearer = $request->bearerToken();
        abort_unless(is_string($bearer) && preg_match('/^[a-f0-9]{64}$/D', $bearer), 403);
        $access = hash('sha256', $bearer);
        abort_unless(DB::table('iq_installations')->where('access_digest', $access)->whereNull('revoked_at')
            ->where('access_expires_at', '>', now()->timestamp)->exists(), 403);
        $key = $request->header('Idempotency-Key');
        abort_unless(is_string($key) && preg_match('/^[!-~]{16,128}$/D', $key), 422);
        $data = $request->validate([
            'filename' => ['required', Rule::in(['screenshot.jpg', 'screenshot.png'])],
            'media_type' => ['required', Rule::in(['image/jpeg', 'image/png'])],
            'size' => ['required', 'integer', 'between:1,' . self::MAX_BYTES],
            'sha256' => ['required', 'regex:/^[a-f0-9]{64}$/D'],
        ]);
        abort_if(array_diff_key($request->all(), $data) !== [], 422);
        $data['size'] = (int) $data['size'];
        abort_unless($data['filename'] === ($data['media_type'] === 'image/png' ? 'screenshot.png' : 'screenshot.jpg'), 422);
        $origin = rtrim((string) config('app.url'), '/');
        abort_unless(preg_match('~^https://[a-z0-9.-]+$~D', $origin) && (string) config('app.key') !== '', 503);
        IqPublisherReleaseController::privateDisk();
        $grant = DB::transaction(function () use ($access, $data, $key): object {
            $site = DB::table('iq_installations')->where('access_digest', $access)->whereNull('revoked_at')
                ->where('access_expires_at', '>', now()->timestamp)->lockForUpdate()->first();
            abort_unless($site, 403);
            $scope = hash('sha256', $site->id . ':' . $site->connection_revision . ':' . $key);
            $existing = DB::table('iq_support_uploads')->where('request_digest', $scope)->first();
            if ($existing) {
                abort_unless($existing->expires_at > now()->timestamp && $existing->media_type === $data['media_type']
                    && (int) $existing->size === $data['size'] && hash_equals($existing->sha256, $data['sha256']), 409);

                return $existing;
            }
            abort_if(DB::table('iq_support_uploads')->where('installation_id', $site->id)->whereNull('submission_id')->count() >= self::MAX_STAGED_PER_INSTALLATION, 429);
            $row = [
                'id' => (string) Str::uuid(), 'installation_id' => $site->id, 'connection_revision' => $site->connection_revision,
                'request_digest' => $scope, 'media_type' => $data['media_type'], 'size' => $data['size'], 'sha256' => $data['sha256'],
                'expires_at' => min((int) $site->access_expires_at, now()->timestamp + self::GRANT_SECONDS),
            ];
            DB::table('iq_support_uploads')->insert($row);

            return (object) $row;
        }, 3);

        return response()->json([
            'id' => $grant->id, 'method' => 'PUT',
            'upload_url' => $origin . route('iq.support.upload', ['grantId' => $grant->id, 'proof' => $this->proof($grant->id)], false),
            'expires_at' => Carbon::createFromTimestampUTC((int) $grant->expires_at)->toIso8601String(),
        ], 201, ['Cache-Control' => 'no-store']);
    }

    /** Validate the exact bytes, then retain them where neither WordPress nor staff can download them. */
    public function receive(Request $request, string $grantId): Response
    {
        $proof = $request->query('proof');
        abort_unless(app()->environment(['local', 'testing']) && (string) config('app.key') !== ''
            && is_string($proof) && hash_equals($this->proof($grantId), $proof), 404);
        $grant = DB::table('iq_support_uploads')->where('id', $grantId)->first();
        abort_unless($grant && $grant->expires_at > now()->timestamp, 404);
        abort_unless($request->header('Content-Type') === $grant->media_type, 422);
        $stream = $request->getContent(true);
        $bytes = stream_get_contents($stream, (int) $grant->size + 1);
        abort_unless(is_string($bytes) && strlen($bytes) === (int) $grant->size && hash_equals($grant->sha256, hash('sha256', $bytes)), 422);
        $image = @getimagesizefromstring($bytes);
        abort_unless($image && $image['mime'] === $grant->media_type && min($image[0], $image[1]) > 0
            && max($image[0], $image[1]) <= 8192 && $image[0] * $image[1] <= 8 * 1024 * 1024, 422);

        DB::transaction(function () use ($grant, $bytes): void {
            $site = DB::table('iq_installations')->where('id', $grant->installation_id)->whereNull('revoked_at')
                ->where('connection_revision', $grant->connection_revision)->lockForUpdate()->first();
            $current = DB::table('iq_support_uploads')->where('id', $grant->id)->lockForUpdate()->first();
            abort_unless($site && $current && $current->expires_at > now()->timestamp, 404);
            abort_if($current->state === 'rejected', 404);
            if ($current->state === 'pending') {
                abort_unless(IqPublisherReleaseController::privateDisk()->put(self::DIRECTORY . $current->id, $bytes, 'private'), 503);
                DB::table('iq_support_uploads')->where('id', $current->id)->update(['state' => 'quarantined']);
            }
        }, 3);

        return response()->noContent(204, ['Cache-Control' => 'no-store']);
    }

    /** Run a local scanner against the exact bounded bytes already in private quarantine. */
    public static function scanQuarantine(): void
    {
        if (! app()->environment(['local', 'testing']) || config('services.iq.sandbox_support_scan') !== true) {
            return;
        }
        $disk = IqPublisherReleaseController::privateDisk();
        $pending = DB::table('iq_support_uploads')->where('state', 'quarantined')
            ->where('expires_at', '>', now()->timestamp)->oldest('expires_at')->limit(2)->get();
        foreach ($pending as $grant) {
            $file = $disk->readStream(self::DIRECTORY . $grant->id);
            if (! is_resource($file)) {
                continue;
            }
            try {
                $bytes = stream_get_contents($file, min(self::MAX_BYTES, (int) $grant->size) + 1);
            } finally {
                fclose($file);
            }
            if (! is_string($bytes) || strlen($bytes) !== (int) $grant->size || ! hash_equals($grant->sha256, hash('sha256', $bytes))) {
                continue;
            }
            try {
                $result = Process::input($bytes)->timeout(20)->quietly()->run([
                    'clamscan', '--no-summary', '--fail-if-cvd-older-than=3', '--max-filesize=6M',
                    '--max-scansize=12M', '--alert-exceeds-max=yes', '-',
                ]);
            } catch (ProcessTimedOutException) {
                continue;
            }
            $state = match ($result->exitCode()) {
                0 => 'scanned',
                1 => 'rejected',
                default => null,
            };
            if ($state !== null) {
                DB::table('iq_support_uploads')->where('id', $grant->id)->where('state', 'quarantined')
                    ->where('expires_at', '>', now()->timestamp)->where('sha256', $grant->sha256)->update(['state' => $state]);
            }
        }
    }

    /** Accept a sandbox support case and consume one clean screenshot grant in its scope. */
    public function submit(Request $request): HttpResponse
    {
        abort_unless(app()->environment(['local', 'testing']), 404);
        if ($request->headers->has('Authorization')) {
            $token = $request->bearerToken();
            abort_unless(is_string($token) && preg_match('/^[a-f0-9]{64}$/D', $token), 403);

            return $this->submitAuthorized($request, hash('sha256', $token), null);
        }
        $user = $request->user();
        abort_unless($user instanceof User && $user->tenant_id && $user->hasVerifiedEmail(), 403);

        return app(ValidateCsrfToken::class)->handle($request, fn (Request $request) => $this->submitAuthorized($request, null, $user));
    }

    /** Handle an installation bearer or a CSRF-protected, verified browser identity. */
    private function submitAuthorized(Request $request, ?string $access, ?User $user): JsonResponse
    {
        $retention = filter_var(config('services.iq.sandbox_support_retention'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 60, 'max_range' => 86400],
        ]);
        abort_unless($retention !== false, 503);
        $key = $request->header('Idempotency-Key');
        abort_unless(is_string($key) && preg_match('/^[!-~]{16,128}$/D', $key), 422);
        $data = $request->validate([
            'site_id' => ['required', 'uuid'],
            'product_id' => ['required', Rule::in(['foomake-iq', 'foomake-referrals'])],
            'subject' => ['required', 'string', 'max:4000'],
            'description' => ['required', 'string', 'max:4000'],
            'attachment_ids' => ['sometimes', 'array', 'list', 'max:1'],
            'attachment_ids.*' => ['required', 'uuid'],
            'verified_submitter_email' => ['sometimes', 'required', 'string', 'email', 'max:254'],
        ]);
        abort_if(array_diff_key($request->all(), $data) !== [], 422);
        if (isset($data['verified_submitter_email'])) {
            abort_unless($user && hash_equals(Str::lower($user->email), Str::lower($data['verified_submitter_email'])), 403);
            unset($data['verified_submitter_email']);
        }
        if ($user) {
            // Enqueue in the same database transaction as the case, including when the app's default queue is external.
            abort_unless((config('queue.connections.database.connection') ?: DB::getDefaultConnection()) === DB::getDefaultConnection(), 503);
        }
        $result = DB::transaction(function () use ($access, $user, $key, $data): ?object {
            $now = now()->timestamp;
            $sites = DB::table('iq_installations')->where('id', $data['site_id'])->whereNull('revoked_at');
            if ($user) {
                $sites->where('tenant_id', $user->tenant_id);
            } else {
                $sites->where('access_digest', $access)->where('access_expires_at', '>', $now);
            }
            $site = $sites->lockForUpdate()->first();
            abort_unless($site, 403);
            $scope = $user ? ':browser:' . $user->getAuthIdentifier() : '';
            $requestKey = hash('sha256', $site->id . ':' . $site->connection_revision . $scope . ':' . $key);
            $digest = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
            $prior = DB::table('iq_support_submissions')->where('request_digest', $requestKey)->first();
            if ($prior) {
                abort_unless(hash_equals($prior->input_digest, $digest)
                    && ($prior->retain_until === null || $prior->retain_until > $now), 409);

                return $prior;
            }
            $attachmentId = $data['attachment_ids'][0] ?? null;
            if ($attachmentId) {
                $attachment = DB::table('iq_support_uploads')->where('id', $attachmentId)
                    ->where('installation_id', $site->id)->where('connection_revision', $site->connection_revision)
                    ->where('expires_at', '>', $now)->whereNull('submission_id')->lockForUpdate()->first();
                abort_unless($attachment && $attachment->state !== 'rejected', 409, 'The screenshot is unavailable.');
                if ($attachment->state !== 'scanned') {
                    return null;
                }
                $disk = IqPublisherReleaseController::privateDisk();
                $stream = $disk->readStream(self::DIRECTORY . $attachmentId);
                abort_unless(is_resource($stream), 409);
                try {
                    $digestContext = hash_init('sha256');
                    abort_unless(hash_update_stream($digestContext, $stream, (int) $attachment->size + 1) === (int) $attachment->size
                        && hash_equals($attachment->sha256, hash_final($digestContext)), 409);
                } finally {
                    fclose($stream);
                }
            }
            $record = ['id' => (string) Str::uuid(), 'installation_id' => $site->id, 'tenant_id' => $site->tenant_id,
                'product_id' => $data['product_id'], 'subject' => $data['subject'], 'description' => $data['description'],
                'request_digest' => $requestKey, 'input_digest' => $digest, 'received_at' => $now, 'retain_until' => null];
            DB::table('iq_support_submissions')->insert($record);
            if ($attachmentId) {
                DB::table('iq_support_uploads')->where('id', $attachmentId)->update([
                    'submission_id' => $record['id'], 'retain_until' => $now + 30 * 86400, 'state' => 'attached',
                ]);
            }
            if ($user) {
                $user->notify((new IqSupportConfirmation($record['id'], IqSupportConfirmation::digestAddress($user->email)))
                    ->onConnection('database')->beforeCommit());
            }

            return (object) $record;
        }, 3);
        if ($result === null) {
            return response()->json(['code' => 'attachment_pending', 'message' => 'Screenshot scanning is pending. Retry the same request.'],
                409, ['Cache-Control' => 'no-store', 'Retry-After' => '10']);
        }

        return response()->json($this->receipt($result), 201, ['Cache-Control' => 'no-store']);
    }

    /** List retained support case receipts without including merchant descriptions. */
    public function review(Request $request): JsonResponse
    {
        abort_unless(app()->environment(['local', 'testing']), 404);
        Gate::authorize('commercial-publisher-manage');
        $input = $request->validate(['limit' => ['sometimes', 'integer', 'between:1,100'], 'cursor' => ['sometimes', 'uuid']]);
        $now = now()->timestamp;
        $cases = DB::table('iq_support_submissions')
            ->where(fn ($query) => $query->whereNull('retain_until')->orWhere('retain_until', '>', $now))
            ->when(isset($input['cursor']), fn ($query) => $query->where('id', '>', $input['cursor']))
            ->orderBy('id')->limit(($input['limit'] ?? 25) + 1)->get();
        $limit = (int) ($input['limit'] ?? 25);
        $items = $cases->take($limit)->map($this->receipt(...))->values();
        $response = ['items' => $items];
        if ($cases->count() > $limit) {
            $response['next_cursor'] = $items->last()['id'];
        }

        return response()->json($response, 200, ['Cache-Control' => 'no-store']);
    }

    /** Read the contents of a retained support submission. */
    public function detail(string $submissionId): JsonResponse
    {
        abort_unless(app()->environment(['local', 'testing']), 404);
        Gate::authorize('commercial-publisher-manage');
        $now = now()->timestamp;
        $case = DB::table('iq_support_submissions')->where('id', $submissionId)
            ->where(fn ($query) => $query->whereNull('retain_until')->orWhere('retain_until', '>', $now))->first();
        abort_unless($case, 404);
        $attachments = DB::table('iq_support_uploads')->where('submission_id', $case->id)
            ->where('state', 'attached')->where('retain_until', '>', $now)->pluck('id');

        return response()->json([
            'receipt' => $this->receipt($case), 'product_id' => $case->product_id, 'site_id' => $case->installation_id,
            'subject' => $case->subject, 'description' => $case->description, 'attachment_ids' => $attachments,
        ], 200, ['Cache-Control' => 'no-store']);
    }

    /** Close the case once and start the case-text deletion clock. */
    public function close(Request $request, string $submissionId): JsonResponse
    {
        abort_unless(app()->environment(['local', 'testing']), 404);
        Gate::authorize('commercial-publisher-manage');
        $case = DB::transaction(function () use ($request, $submissionId): object {
            $now = Carbon::now('UTC');
            $query = DB::table('iq_support_submissions')->where('id', $submissionId);
            $case = $query->lockForUpdate()->first();
            abort_unless($case && ($case->retain_until === null || $case->retain_until > $now->timestamp), 404);
            if ($case->closed_at !== null) {
                return $case;
            }
            $reviewDeadline = $now->copy()->addDays(30)->timestamp;
            DB::table('iq_support_uploads')->where('submission_id', $case->id)->where('state', 'attached')
                ->where('retain_until', '>', $reviewDeadline)->update(['retain_until' => $reviewDeadline]);
            $closed = ['closed_at' => $now->timestamp, 'closed_by' => $request->user()->id,
                'retain_until' => min($case->retain_until ?? PHP_INT_MAX, $now->copy()->addYearNoOverflow()->timestamp)];
            $query->update($closed);

            return (object) array_replace((array) $case, $closed);
        }, 3);

        return response()->json($this->receipt($case), 200, ['Cache-Control' => 'no-store']);
    }

    /** Extend an open case attachment after documenting a specific review need. */
    public function retain(Request $request, string $attachmentId): Response
    {
        abort_unless(app()->environment(['local', 'testing']), 404);
        Gate::authorize('commercial-publisher-manage');
        $reason = $request->validate(['reason' => ['required', 'string', 'max:500']])['reason'];
        $attachment = $this->retainedAttachment($attachmentId);
        DB::transaction(function () use ($request, $attachment, $reason): void {
            $case = DB::table('iq_support_submissions')->where('id', $attachment->submission_id)->lockForUpdate()->first();
            abort_unless($case && $case->closed_at === null && $case->retain_until === null, 409);
            $now = now()->timestamp;
            $updated = DB::table('iq_support_uploads')->where('id', $attachment->id)->where('state', 'attached')
                ->where('retain_until', '>', $now)->update([
                    'retain_until' => $now + 30 * 86400, 'reviewed_at' => $now,
                    'reviewed_by' => $request->user()->id, 'review_reason' => $reason,
                ]);
            abort_unless($updated === 1, 409);
        }, 3);

        return response()->noContent(204, ['Cache-Control' => 'no-store']);
    }

    /** Erase an attached file and invalidate every previously issued download URL. */
    public function deleteAttachment(Request $request, string $attachmentId): Response
    {
        abort_unless(app()->environment(['local', 'testing']), 404);
        Gate::authorize('commercial-publisher-manage');
        DB::transaction(function () use ($request, $attachmentId): void {
            $query = DB::table('iq_support_uploads')->where('id', $attachmentId)->whereNotNull('submission_id');
            $attachment = $query->lockForUpdate()->first();
            abort_unless($attachment && in_array($attachment->state, ['attached', 'deleted'], true), 404);
            if ($attachment->state === 'attached') {
                abort_unless(IqPublisherReleaseController::privateDisk()->delete(self::DIRECTORY . $attachmentId), 503);
                $query->update(['state' => 'deleted', 'deleted_at' => now()->timestamp, 'deleted_by' => $request->user()->id]);
            }
        }, 3);

        return response()->noContent(204, ['Cache-Control' => 'no-store']);
    }

    /** Mint a short-lived link bound to the authenticated publisher operator. */
    public function grant(Request $request, string $attachmentId): JsonResponse
    {
        abort_unless(app()->environment(['local', 'testing']), 404);
        Gate::authorize('commercial-publisher-manage');
        $attachment = $this->retainedAttachment($attachmentId);
        $expires = Carbon::createFromTimestampUTC(min(now()->timestamp + 300, (int) $attachment->retain_until));

        return response()->json([
            'url' => URL::temporarySignedRoute('admin.iq-commercial.support-file', $expires, [
                'attachmentId' => $attachment->id, 'reviewer' => $request->user()->getAuthIdentifier(),
            ]),
            'expires_at' => $expires->toIso8601String(), 'delivery' => 'private_attachment',
            'artifact_sha256' => $attachment->sha256,
        ], 200, ['Cache-Control' => 'no-store']);
    }

    /** Serve verified bytes as a download, while requiring the original reviewer to remain authorized. */
    public function download(Request $request, string $attachmentId): Response
    {
        abort_unless(app()->environment(['local', 'testing']), 404);
        Gate::authorize('commercial-publisher-manage');
        abort_unless($request->hasValidSignature() && (string) $request->user()->getAuthIdentifier() === $request->query('reviewer'), 403);
        $attachment = $this->retainedAttachment($attachmentId);
        $stream = IqPublisherReleaseController::privateDisk()->readStream(self::DIRECTORY . $attachment->id);
        abort_unless(is_resource($stream), 404);
        try {
            $bytes = stream_get_contents($stream, (int) $attachment->size + 1);
        } finally {
            fclose($stream);
        }
        abort_unless(is_string($bytes) && strlen($bytes) === (int) $attachment->size
            && hash_equals($attachment->sha256, hash('sha256', $bytes)), 404);

        return response($bytes, 200, [
            'Content-Type' => 'application/octet-stream', 'Content-Disposition' => 'attachment; filename="support-screenshot'
                . ($attachment->media_type === 'image/png' ? '.png' : '.jpg') . '"',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Read a clean attachment only while both it and its case are retained. */
    private function retainedAttachment(string $attachmentId): object
    {
        $now = now()->timestamp;
        $attachment = DB::table('iq_support_uploads as uploads')->join('iq_support_submissions as cases', 'cases.id', '=', 'uploads.submission_id')
            ->where('uploads.id', $attachmentId)->where('uploads.state', 'attached')->where('uploads.retain_until', '>', $now)
            ->where(fn ($query) => $query->whereNull('cases.retain_until')->orWhere('cases.retain_until', '>', $now))
            ->whereBetween('uploads.size', [1, self::MAX_BYTES])
            ->select('uploads.*')->first();
        abort_unless($attachment, 404);

        return $attachment;
    }

    /**
     * Format the stable support receipt for tenant and operator interfaces.
     *
     * @return array{id: string, received_at: string, status: string}
     */
    private function receipt(object $submission): array
    {
        return ['id' => $submission->id, 'received_at' => Carbon::createFromTimestampUTC((int) $submission->received_at)->toIso8601String(),
            'status' => ($submission->closed_at ?? null) === null ? 'received' : 'reviewed'];
    }

    /** Remove expired sandbox uploads without exposing a generalized deletion API. */
    public static function purgeExpired(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            return;
        }
        $disk = IqPublisherReleaseController::privateDisk();
        $expired = DB::table('iq_support_uploads')
            ->whereRaw('COALESCE(retain_until, expires_at) <= ?', [now()->timestamp])->limit(100)->pluck('id');
        foreach ($expired as $id) {
            DB::transaction(function () use ($disk, $id): void {
                $grant = DB::table('iq_support_uploads')->where('id', $id)->lockForUpdate()->first();
                if ($grant && ($grant->retain_until ?? $grant->expires_at) <= now()->timestamp
                    && $disk->delete(self::DIRECTORY . $id)) {
                    DB::table('iq_support_uploads')->where('id', $id)->delete();
                }
            }, 3);
        }
        DB::table('iq_support_submissions')->where('retain_until', '<=', now()->timestamp)
            ->whereNotExists(fn ($builder) => $builder->from('iq_support_uploads')
                ->whereColumn('iq_support_uploads.submission_id', 'iq_support_submissions.id'))->delete();
    }

    /** Derive a scoped URL capability without storing or logging the bearer. */
    private function proof(string $grantId): string
    {
        return hash_hmac('sha256', 'iq-support-upload:' . $grantId, (string) config('app.key'));
    }
}
