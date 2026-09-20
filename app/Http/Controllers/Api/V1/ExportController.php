<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\ErrorCode;
use App\Enums\ExportStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Export\RequestExport;
use App\Http\Resources\Export\Resource as ExportResource;
use App\Jobs\Export\GenerateExportJob;
use App\Models\Export;
use App\Services\ExportService;
use App\Services\FlushService;
use App\Traits\ApiResponser;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Export and flush.
 *
 * Export sits OUTSIDE `can.write`, deliberately — a lapsed subscriber must
 * always be able to get their own financial records out. Holding someone's
 * bookkeeping hostage over an unpaid invoice is both wrong and, under GDPR and
 * India's DPDP Act, a legal problem.
 *
 * @tags Export
 */
#[Group('Export', weight: 55)]
final class ExportController extends Controller
{
    use ApiResponser;

    public function __construct(
        private readonly ExportService $exports,
        private readonly FlushService $flush,
    ) {}

    /**
     * List the caller's exports.
     */
    public function index(): JsonResponse
    {
        $exports = Export::query()
            ->where('user_id', Auth::id())
            ->orderByDesc('id')
            ->limit(20)
            ->get();

        return $this->success(ExportResource::collection($exports));
    }

    /**
     * Request an export.
     *
     * Returns 202 with the record — the file is built on the queue. Generating
     * it inline would hold the request open for as long as it takes to walk the
     * whole ledger, and time out at every proxy in between.
     */
    public function store(RequestExport $request): JsonResponse
    {
        $export = $this->exports->request(
            $request->user(),
            (string) $request->validated('format', 'xlsx'),
            $request->filters(),
            $request->boolean('flush_after'),
        );

        GenerateExportJob::dispatch((int) $export->id)->afterCommit();

        return $this->resource(new ExportResource($export), (string) __('export.queued'), 202);
    }

    /**
     * Poll one export.
     */
    public function show(string $export): JsonResponse
    {
        return $this->resource(new ExportResource($this->findOrFail($export)));
    }

    /**
     * Download the file — bearer-authenticated.
     *
     * For API clients that can set an Authorization header. The mobile app
     * cannot, because it hands the URL to the OS downloader, so it uses the
     * signed route instead. See `downloadSigned`.
     */
    public function download(string $export): StreamedResponse|JsonResponse
    {
        return $this->send($this->findOrFail($export));
    }

    /**
     * Download the file — signed URL, no bearer token.
     *
     * `signed` middleware has already verified the HMAC over the whole URL by
     * the time this runs, so the caller demonstrably holds a link this server
     * minted for THIS export, minutes ago. That is why there is no `Auth::id()`
     * check here and no `findOrFail`: there is no session to check against, and
     * the uuid cannot be swapped for someone else's without breaking the
     * signature.
     */
    public function downloadSigned(string $export): StreamedResponse|JsonResponse
    {
        $record = Export::query()->where('uuid', $export)->first();

        abort_if($record === null, 404);

        return $this->send($record);
    }

    private function send(Export $record): StreamedResponse|JsonResponse
    {
        if ($record->status !== ExportStatus::Completed || $record->file_path === null) {
            return $this->error((string) __('export.not_ready'), ErrorCode::ExportNotReady);
        }

        if (! Storage::disk('local')->exists($record->file_path)) {
            return $this->error((string) __('export.expired'), ErrorCode::ExportNotReady);
        }

        // Recorded before streaming: if the connection drops mid-download we
        // still know the file was handed out, which matters when the next step
        // is deleting the ledger it came from.
        $record->increment('download_count');
        $record->update(['downloaded_at' => now()]);

        $filename = sprintf('fintrack-%s.%s', now()->format('Y-m-d'), $record->format);

        return Storage::disk('local')->download($record->file_path, $filename);
    }

    /**
     * Delete every entry, keeping the balances.
     *
     * Guarded five ways — see FlushService. The password check is here because
     * it is an authentication concern, not a ledger one.
     */
    public function flush(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'export_uuid' => ['required', 'uuid'],
            'current_password' => ['required', 'string'],
            // Typed, not tapped. This must never be one gesture away.
            'confirmation' => ['required', 'in:DELETE'],
        ]);

        $user = $request->user();

        if (! Hash::check((string) $validated['current_password'], (string) $user->password)) {
            return $this->error(
                (string) __('validation.custom_messages.current_password'),
                ErrorCode::ValidationFailed,
                422,
            );
        }

        $export = $this->findOrFail((string) $validated['export_uuid']);

        $log = $this->flush->flush($user, $export, $request);

        return $this->success([
            'entries_deleted' => (int) $log->entries_deleted,
            'accounts_affected' => (int) $log->accounts_affected,
            'total_balance_carried' => (string) $log->total_balance_carried,
        ], (string) __('export.flushed'));
    }

    /**
     * Scoped by user_id in the QUERY, not authorised after the fact — an IDOR
     * here hands over somebody's complete financial history.
     */
    private function findOrFail(string $uuid): Export
    {
        $export = Export::query()
            ->where('user_id', Auth::id())
            ->where('uuid', $uuid)
            ->first();

        abort_if($export === null, 404);

        return $export;
    }
}
