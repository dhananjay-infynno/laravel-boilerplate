<?php

declare(strict_types=1);

namespace App\Jobs\Export;

use App\Enums\ExportStatus;
use App\Models\Export;
use App\Notifications\Export\ExportReady;
use App\Services\ExportService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Builds an export file.
 *
 * Long-running by nature — a three-year ledger is tens of thousands of rows —
 * which is exactly why it is not done inline in the request.
 *
 * `tries = 1`: a retry would restart from row zero and produce a second full
 * file. If the first attempt failed on something transient the user can simply
 * ask again, and they will know to, because the record says `failed` with the
 * reason on it. Silently burning three more attempts helps nobody.
 */
final class GenerateExportJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** Ten minutes. A very large ledger legitimately takes minutes to stream. */
    public int $timeout = 600;

    public function __construct(public readonly int $exportId)
    {
        $this->onQueue('exports');
    }

    /**
     * One export at a time per USER.
     *
     * Exports are heavy and a user who taps twice should not get two workers
     * walking the same ledger. Different users still run in parallel.
     */
    public function middleware(): array
    {
        $userId = Export::query()->whereKey($this->exportId)->value('user_id');

        return [(new WithoutOverlapping("export:user:{$userId}"))->releaseAfter(30)->expireAfter(900)];
    }

    public function handle(ExportService $exports): void
    {
        $export = Export::find($this->exportId);

        if (! $export instanceof Export) {
            return;
        }

        // Already built — a duplicate dispatch must not overwrite a file the
        // user may already have downloaded and be about to flush against.
        if ($export->status === ExportStatus::Completed) {
            return;
        }

        $export = $exports->generate($export);

        $export->user?->notify(new ExportReady($export));
    }

    public function failed(?Throwable $e): void
    {
        // The service already marked the record `failed` with the message, so
        // the user sees why. This is for us.
        Log::error('Export generation failed.', [
            'export_id' => $this->exportId,
            'exception' => $e?->getMessage(),
        ]);
    }
}
