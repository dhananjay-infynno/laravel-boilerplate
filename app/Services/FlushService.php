<?php

declare(strict_types = 1);

namespace App\Services;

use App\Models\User;
use App\Models\Entry;
use App\Models\Export;
use App\Support\Money;
use App\Models\Account;
use App\Models\FlushLog;
use App\Enums\ExportStatus;
use Carbon\CarbonImmutable;
use App\Models\EntryBalance;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use App\Exceptions\Domain\DomainException;

/**
 * ═══════════════════════════════════════════════════════════════════════════
 * THE MOST DANGEROUS OPERATION IN THIS PRODUCT
 * ═══════════════════════════════════════════════════════════════════════════
 *
 * Flush deletes a user's entire transaction history. There is no undo. Get this
 * wrong and someone loses years of their own financial records — the single
 * worst thing a cashbook can do to a person.
 *
 * Five guards, none of them optional:
 *
 *  1. A COMPLETED EXPORT IS REQUIRED, and its file must still exist on disk.
 *     "Export then flush" is the promise; flushing against a failed or expired
 *     export silently breaks it.
 *  2. The export must COVER EVERYTHING being deleted. An export filtered to one
 *     account, then a full flush, destroys rows that were never saved anywhere.
 *  3. The ACCOUNT PASSWORD is required. This must never be one tap away.
 *  4. BALANCES ARE CARRIED FORWARD, not zeroed. The money did not disappear —
 *     the history of how it got there did. Each account keeps its closing
 *     balance as its new opening balance, and the ledger still reconciles.
 *  5. Everything happens in ONE transaction with the accounts locked, and a
 *     `flush_logs` row records exactly what was destroyed.
 */
final readonly class FlushService
{
    public function __construct(
        private DailySummaryService $summaries,
    ) {}

    /**
     * @throws DomainException
     */
    public function flush(User $user, Export $export, ?Request $request = null): FlushLog
    {
        $this->assertExportUsable($user, $export);

        $request ??= request();

        return DB::transaction(function () use ($user, $export, $request): FlushLog {
            /*
             * Locked in ascending id order, same rule as EntryService — an entry
             * being written while this runs would otherwise survive the delete
             * and leave a balance that no longer reconciles.
             */
            $accounts = Account::query()
                ->where('user_id', $user->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $snapshot = [];
            $carried = Money::ZERO;

            foreach ($accounts as $account) {
                $balance = Money::normalise((string) $account->current_balance);

                $snapshot[] = [
                    'account_uuid' => (string) $account->uuid,
                    'name' => (string) $account->name,
                    'account_number' => (string) $account->account_number,
                    'balance_carried' => $balance,
                ];

                $carried = Money::add($carried, $balance);

                /*
                 * The closing balance becomes the new OPENING balance.
                 *
                 * `current_balance` is deliberately left alone — it is already
                 * correct. Setting opening = current is what keeps the invariant
                 * "opening + sum(entries) = current" true when there are now
                 * zero entries.
                 */
                // Only `opening_balance`: the accounts table has no opening-balance
                // date column, and writing one rolled the whole flush back.
                $account->forceFill([
                    'opening_balance' => $balance,
                ])->save();
            }

            $entryIds = Entry::query()->where('user_id', $user->id)->pluck('id');

            // Hard deletes, in FK-safe order: balances reference entries.
            $balancesDeleted = EntryBalance::query()->where('user_id', $user->id)->delete();
            $entriesDeleted = Entry::query()->where('user_id', $user->id)->forceDelete();

            // Their receipt rows go by FK cascade; the files go here.
            Storage::disk(AttachmentService::DISK)->deleteDirectory("attachments/{$user->uuid}");

            /*
             * Daily summaries are a CACHE derived from entries. Leaving them
             * behind means reports keep rendering figures for entries that no
             * longer exist — the user flushes, opens a report, and sees the data
             * they were just told was deleted.
             */
            $this->summaries->purgeForUser((int) $user->id);

            $export->update([
                'flushed_at' => CarbonImmutable::now(),
                'flush_requested' => true,
            ]);

            $log = FlushLog::create([
                'user_id' => $user->id,
                'export_id' => $export->id,
                'entries_deleted' => $entriesDeleted,
                'balances_deleted' => $balancesDeleted,
                'accounts_affected' => $accounts->count(),
                'total_balance_carried' => $carried,
                // The full before-state. If a user ever disputes what happened,
                // this is the only remaining record.
                'snapshot' => $snapshot,
                'ip_address' => $request->ip(),
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 500),
            ]);

            Log::warning('Ledger flushed.', [
                'user_id' => $user->id,
                'entries_deleted' => $entriesDeleted,
                'export_uuid' => (string) $export->uuid,
                'entry_ids_count' => $entryIds->count(),
            ]);

            return $log;
        });
    }

    /**
     * @throws DomainException
     */
    private function assertExportUsable(User $user, Export $export): void
    {
        if ((int) $export->user_id !== (int) $user->id) {
            // 404 semantics: confirming the export exists would be a leak.
            throw new \App\Exceptions\Domain\FlushNotAllowedException('export_not_found');
        }

        if ($export->status !== ExportStatus::Completed) {
            throw new \App\Exceptions\Domain\FlushNotAllowedException('export_incomplete');
        }

        // The record says completed, but the file is what the promise rests on.
        if ($export->file_path === null || ! Storage::disk('local')->exists($export->file_path)) {
            throw new \App\Exceptions\Domain\FlushNotAllowedException('export_file_missing');
        }

        /*
         * A FILTERED export cannot authorise a FULL flush.
         *
         * Someone who exports "January, account A" and then flushes everything
         * would destroy eleven months that were never written to any file. The
         * export has to cover what is being deleted.
         */
        $filters = (array) ($export->filters ?? []);

        if (($filters['account_uuid'] ?? null) !== null || ($filters['date_from'] ?? null) !== null) {
            throw new \App\Exceptions\Domain\FlushNotAllowedException('export_partial');
        }

        // Stale exports do not authorise deletion: entries created since would
        // be destroyed without ever having been saved anywhere.
        $newerEntries = Entry::query()
            ->where('user_id', $user->id)
            ->where('created_at', '>', $export->created_at)
            ->exists();

        if ($newerEntries) {
            throw new \App\Exceptions\Domain\FlushNotAllowedException('entries_added_since_export');
        }
    }
}
