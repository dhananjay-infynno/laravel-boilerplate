<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\Account;
use App\Models\Entry;
use App\Models\Party;
use App\Models\User;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * Customer accounts and transactions, for support.
 *
 * ── Reads are recorded ──────────────────────────────────────────────────────
 *
 * Opening somebody's cashbook writes an audit entry. Not every page — the
 * FIRST page of a view, which is what "somebody opened this customer's books"
 * actually means. Auditing each scroll would bury the signal under its own
 * noise, and a log nobody can read is the same as no log.
 *
 * ── Balances come from the server, never summed here ───────────────────────
 *
 * `accounts.current_balance` is the authority; this never adds entries up to
 * derive one. That rule holds in the admin panel for the same reason it holds
 * in the app — a second way of computing a balance is a second answer, and on
 * a support screen the wrong one gets quoted to a customer.
 */
final readonly class AdminLedgerService
{
    public function __construct(
        private AuditLogger $audit,
    ) {}

    /**
     * One customer's accounts, with balances.
     *
     * @param  array<string, mixed>  $filters
     * @return CursorPaginator<int, Account>
     */
    public function accounts(User $actor, User $user, array $filters): CursorPaginator
    {
        $this->recordOpen($actor, $user, 'accounts', $filters);

        $search = trim((string) ($filters['search'] ?? ''));

        return Account::query()
            ->where('user_id', $user->id)
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $inner) use ($search): void {
                    $inner->where('name', 'like', "%{$search}%")
                        ->orWhere('account_number', 'like', "{$search}%");
                });
            })
            ->when(
                ! empty($filters['status']),
                fn (Builder $q) => $q->where('status', $filters['status']),
            )
            /*
             * `is_main` first so the primary account leads, then the user's own
             * ordering — the same order they see in the app, so a support agent
             * and a customer are looking at the same list in the same sequence.
             */
            ->orderByDesc('is_main')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->cursorPaginate(min((int) ($filters['per_page'] ?? 12), 50));
    }

    /**
     * Transactions — for one customer, or across all of them.
     *
     * `$user` null is the global transactions module; passing one scopes it to
     * that customer's books. One query either way, because the filtering,
     * ordering and eager loads are identical and two copies would drift.
     *
     * @param  array<string, mixed>  $filters
     * @return CursorPaginator<int, Entry>
     */
    public function entries(User $actor, ?User $user, array $filters): CursorPaginator
    {
        if ($user !== null) {
            $this->recordOpen($actor, $user, 'entries', $filters);
        }

        $search = trim((string) ($filters['search'] ?? ''));

        return Entry::query()
            // `fromAccount`, not `account` — the model names both legs
            // explicitly, because an ACCOUNT_TO_ACCOUNT entry has two.
            ->with([
                'user:id,uuid,first_name,last_name,email',
                'fromAccount:id,uuid,name,account_number',
                'toAccount:id,uuid,name,account_number',
            ])
            ->when($user !== null, fn (Builder $q) => $q->where('entries.user_id', $user->id))
            ->when(
                ! empty($filters['type']),
                fn (Builder $q) => $q->where('type', $filters['type']),
            )
            ->when(
                ! empty($filters['direction']),
                fn (Builder $q) => $q->where('direction', $filters['direction']),
            )
            ->when(
                ! empty($filters['status']),
                fn (Builder $q) => $q->where('status', $filters['status']),
            )
            /*
             * Either leg. A transfer between two of the customer's own
             * accounts belongs in the list for both of them — filtering on the
             * "from" side only would hide half the movements on the account
             * somebody is asking about.
             */
            ->when(
                ! empty($filters['account_uuid']),
                fn (Builder $q) => $q->where(function (Builder $inner) use ($filters): void {
                    $inner->whereHas(
                        'fromAccount',
                        fn (Builder $a) => $a->where('uuid', $filters['account_uuid']),
                    )->orWhereHas(
                        'toAccount',
                        fn (Builder $a) => $a->where('uuid', $filters['account_uuid']),
                    );
                }),
            )
            ->when(! empty($filters['from']), fn (Builder $q) => $q->where('entry_date', '>=', $filters['from']))
            ->when(! empty($filters['to']), fn (Builder $q) => $q->where('entry_date', '<=', $filters['to']))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $inner) use ($search): void {
                    $inner->where('remarks', 'like', "%{$search}%")
                        ->orWhere('reference_no', 'like', "{$search}%")
                        // Serial numbers are how customers refer to an entry
                        // on the phone — "show me entry 100043".
                        ->orWhere('sr_no', $search);
                });
            })
            /*
             * Newest first, and tie-broken on id.
             *
             * `entry_date` is a DATE: a day's worth of entries all share one
             * value, so ordering on it alone leaves their order to the engine
             * and a cursor paginator can then repeat or skip rows across
             * pages. The id is the stable second key.
             */
            ->orderByDesc('entry_date')
            ->orderByDesc('id')
            ->cursorPaginate(min((int) ($filters['per_page'] ?? 25), 100));
    }

    /**
     * One customer's parties — who owes them and whom they owe. Read-only, for
     * support: "the app says Ramesh owes me 500, why?" starts here.
     *
     * @param  array<string, mixed>  $filters
     * @return CursorPaginator<int, Party>
     */
    public function parties(User $actor, User $user, array $filters): CursorPaginator
    {
        $this->recordOpen($actor, $user, 'parties', $filters);

        $search = trim((string) ($filters['search'] ?? ''));

        return Party::query()
            ->where('user_id', $user->id)
            ->when($search !== '', function (Builder $query) use ($search): void {
                $like = '%'.addcslashes($search, '\\%_').'%';
                $query->where(function (Builder $inner) use ($like): void {
                    $inner->where('name', 'like', $like)->orWhere('phone', 'like', $like);
                });
            })
            ->orderBy('name')
            ->orderBy('id')
            ->cursorPaginate(min((int) ($filters['per_page'] ?? 25), 50));
    }

    /**
     * Note that staff looked at this customer's books.
     *
     * Only on the first page — see the class docblock.
     *
     * @param  array<string, mixed>  $filters
     */
    private function recordOpen(User $actor, User $user, string $view, array $filters): void
    {
        if (! empty($filters['cursor'])) {
            return;
        }

        $this->audit->record($actor, "ledger.viewed_{$view}", $user, [
            'email' => $user->email,
        ]);
    }
}
