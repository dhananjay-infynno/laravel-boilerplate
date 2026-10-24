<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Entry;
use App\Models\Party;
use App\Models\User;
use App\Services\Admin\AdminLedgerService;
use App\Services\PartyService;
use App\Traits\ApiResponser;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Customer accounts and transactions.
 *
 * ── Read-only, and audited ──────────────────────────────────────────────────
 *
 * There is no write in this controller and there should not be one. Staff
 * correcting somebody's books by hand would put an entry in a ledger the
 * customer believes only they can write to — and the balance chain, the
 * immutable snapshots and the serial numbering all assume the owner made every
 * movement. A genuine correction is the customer's to make, or an adjustment
 * entry attributed to them.
 *
 * Opening a customer's books writes to the audit log. See `AdminLedgerService`.
 *
 * ── Amounts are strings, start to finish ────────────────────────────────────
 *
 * DECIMAL columns, cast with `(string)`, never summed. Balances come from
 * `accounts.current_balance` — the server's authority — and are never derived
 * by adding entries up here.
 *
 * @tags Admin / Ledger
 */
#[Group('Admin / Ledger', weight: 76)]
final class AdminLedgerController extends Controller
{
    use ApiResponser;

    public function __construct(
        private readonly AdminLedgerService $ledger,
        private readonly PartyService $parties,
    ) {}

    /**
     * One customer's accounts, with balances.
     */
    #[QueryParameter('search', description: 'Account name or number.')]
    #[QueryParameter('status', description: 'active | archived …')]
    public function accounts(string $uuid, Request $request): JsonResponse
    {
        $user = User::query()->where('uuid', $uuid)->firstOrFail();

        /** @var User $actor */
        $actor = $request->user();

        $page = $this->ledger->accounts(
            $actor,
            $user,
            $request->only(['search', 'status', 'per_page', 'cursor']),
        );

        $rows = collect($page->items())->map(fn (Account $account): array => [
            'uuid' => $account->uuid,
            'name' => $account->name,
            'account_number' => $account->account_number,
            'currency_code' => $account->currency_code,
            'opening_balance' => (string) $account->opening_balance,
            'current_balance' => (string) $account->current_balance,
            'is_main' => (bool) $account->is_main,
            'status' => $account->status?->value,
            /*
             * Surfaced deliberately. A recalculating account has a balance
             * that is mid-rebuild, and quoting it to a customer as final is
             * exactly the mistake this flag exists to prevent.
             */
            'is_recalculating' => (bool) $account->is_recalculating,
            'color' => $account->color,
            'created_at' => $account->created_at?->format('d-m-Y'),
        ])->all();

        return $this->success($rows, null, 200, [
            'next_cursor' => $page->nextCursor()?->encode(),
        ]);
    }

    /**
     * One customer's parties with their balances, plus the customer's
     * "you will get / you will give" totals in `meta` — the same figures the
     * app shows them.
     */
    #[QueryParameter('search', description: 'Name or phone.')]
    public function parties(string $uuid, Request $request): JsonResponse
    {
        $user = User::query()->where('uuid', $uuid)->firstOrFail();

        /** @var User $actor */
        $actor = $request->user();

        $page = $this->ledger->parties($actor, $user, $request->only(['search', 'per_page', 'cursor']));

        $rows = collect($page->items())->map(fn (Party $party): array => [
            'uuid' => $party->uuid,
            'name' => $party->name,
            'phone' => $party->phone,
            'type' => $party->type?->value,
            'currency_code' => $party->currency_code,
            // Strings; positive = the party owes the customer.
            'opening_balance' => (string) $party->opening_balance,
            'current_balance' => (string) $party->current_balance,
            'created_at' => $party->created_at?->format('d-m-Y'),
        ])->all();

        return $this->success($rows, null, 200, [
            'next_cursor' => $page->nextCursor()?->encode(),
            'totals' => $this->parties->totals((int) $user->id),
        ]);
    }

    /**
     * One customer's transactions, newest first.
     */
    #[QueryParameter('search', description: 'Remarks, reference, or serial number.')]
    #[QueryParameter('type', description: 'CREDIT_ENTRY | DEBIT_ENTRY | ACCOUNT_TO_ACCOUNT | EXTERNAL_TRANSFER')]
    #[QueryParameter('direction', description: 'IN | OUT')]
    #[QueryParameter('account_uuid', description: 'Limit to one account (either leg).')]
    #[QueryParameter('from', description: 'Entry date from, YYYY-MM-DD.')]
    #[QueryParameter('to', description: 'Entry date to, YYYY-MM-DD.')]
    public function entries(string $uuid, Request $request): JsonResponse
    {
        $user = User::query()->where('uuid', $uuid)->firstOrFail();

        /** @var User $actor */
        $actor = $request->user();

        return $this->entryPage($this->ledger->entries($actor, $user, $this->filters($request)));
    }

    /**
     * Transactions across every customer.
     *
     * The same query with no user scope — which is why it is the same service
     * method. Two near-identical builders is one that drifts, and the one that
     * drifts is the one with the missing filter.
     */
    #[QueryParameter('search', description: 'Remarks, reference, or serial number.')]
    #[QueryParameter('type', description: 'Entry type.')]
    #[QueryParameter('direction', description: 'IN | OUT')]
    #[QueryParameter('from', description: 'Entry date from, YYYY-MM-DD.')]
    #[QueryParameter('to', description: 'Entry date to, YYYY-MM-DD.')]
    public function allEntries(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        return $this->entryPage($this->ledger->entries($actor, null, $this->filters($request)));
    }

    /**
     * @return array<string, mixed>
     */
    private function filters(Request $request): array
    {
        return $request->only([
            'search', 'type', 'direction', 'status',
            'account_uuid', 'from', 'to', 'per_page', 'cursor',
        ]);
    }

    private function entryPage(mixed $page): JsonResponse
    {
        $rows = collect($page->items())->map(fn (Entry $entry): array => [
            'uuid' => $entry->uuid,
            'sr_no' => $entry->sr_no,
            'entry_date' => $entry->entry_date?->format('d-m-Y'),
            'entry_time' => $entry->entry_time,
            'type' => $entry->type?->value,
            'direction' => $entry->direction?->value,
            'status' => $entry->status?->value,
            // String. Never parsed, never totalled.
            'amount' => (string) $entry->amount,
            'currency_code' => $entry->currency_code,
            'remarks' => $entry->remarks,
            'reference_no' => $entry->reference_no,
            'from_account' => $entry->fromAccount === null ? null : [
                'uuid' => $entry->fromAccount->uuid,
                'name' => $entry->fromAccount->name,
            ],
            'to_account' => $entry->toAccount === null ? null : [
                'uuid' => $entry->toAccount->uuid,
                'name' => $entry->toAccount->name,
            ],
            /*
             * The owner, on every row.
             *
             * The global list is useless without it, and on a per-customer
             * list it costs nothing — the relation is already eager loaded, so
             * one shape serves both and the client links the same way in both.
             */
            'user' => $entry->user === null ? null : [
                'uuid' => $entry->user->uuid,
                'name' => $entry->user->name,
                'email' => $entry->user->email,
            ],
            'created_at' => $entry->created_at?->format('d-m-Y H:i:s'),
        ])->all();

        return $this->success($rows, null, 200, [
            'next_cursor' => $page->nextCursor()?->encode(),
        ]);
    }
}
