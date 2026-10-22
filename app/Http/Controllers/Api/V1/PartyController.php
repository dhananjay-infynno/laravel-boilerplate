<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\PartyTransactionDirection;
use App\Http\Controllers\Controller;
use App\Http\Requests\Party\StoreParty;
use App\Http\Requests\Party\StorePartyTransaction;
use App\Http\Requests\Party\UpdateParty;
use App\Http\Resources\Party\Resource as PartyResource;
use App\Http\Resources\Party\TransactionResource;
use App\Models\Party;
use App\Models\PartyTransaction;
use App\Services\PartyService;
use App\Support\Money;
use App\Traits\ApiResponser;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Parties — the "who owes me" ledger.
 *
 * Cash payments to or from a party are ENTRIES with a `party_uuid`; they move
 * the cash box and the party's balance together. The transactions endpoints
 * here are for what moves no cash — goods given or received on credit.
 *
 * @tags Parties
 */
#[Group('Parties', weight: 35)]
final class PartyController extends Controller
{
    use ApiResponser;

    public function __construct(
        private readonly PartyService $parties,
    ) {}

    /**
     * List parties, with "you will get / you will give" totals in `meta`.
     */
    #[QueryParameter('search', description: 'Name or phone.')]
    #[QueryParameter('type', description: 'customer | supplier | other')]
    #[QueryParameter('balance', description: 'receivable | payable | settled')]
    #[QueryParameter('limit')]
    #[QueryParameter('cursor')]
    public function index(Request $request): JsonResponse
    {
        $userId = (int) Auth::id();

        return $this->collection(
            PartyResource::collection($this->parties->paginate($userId, [
                'search' => is_string($request->input('search')) ? trim($request->input('search')) : null,
                'type' => is_string($request->input('type')) ? $request->input('type') : null,
                'balance' => is_string($request->input('balance')) ? $request->input('balance') : null,
            ], (int) ($request->input('limit') ?? 50))),
            null,
            $this->parties->totals($userId),
        );
    }

    public function store(StoreParty $request): JsonResponse
    {
        $party = $this->parties->create((int) Auth::id(), $request->validated());

        return $this->resource(new PartyResource($party), (string) __('party.created'), 201);
    }

    public function show(Party $party): JsonResponse
    {
        $this->assertOwned($party);

        return $this->resource(new PartyResource($party));
    }

    public function update(UpdateParty $request, Party $party): JsonResponse
    {
        $this->assertOwned($party);

        return $this->resource(
            new PartyResource($this->parties->update($party, $request->validated())),
            (string) __('party.updated'),
        );
    }

    /**
     * Delete a party. Refused while money is outstanding (`PARTY_HAS_BALANCE`).
     */
    public function destroy(Party $party): JsonResponse
    {
        $this->assertOwned($party);

        $this->parties->delete($party);

        return $this->success(null, (string) __('party.deleted'));
    }

    /**
     * A party's statement: opening figure for the range, every line with the
     * running balance after it, and the closing figure.
     */
    #[QueryParameter('date_from', description: 'Y-m-d, inclusive.')]
    #[QueryParameter('date_to', description: 'Y-m-d, inclusive.')]
    public function statement(Request $request, Party $party): JsonResponse
    {
        $this->assertOwned($party);

        $from = $this->date($request->input('date_from'));
        $to = $this->date($request->input('date_to'));

        $statement = $this->parties->statement($party, $from, $to);

        $lines = array_map(function (array $row) use ($request): array {
            $resource = new TransactionResource($row['line']);
            $resource->balanceAfter = $row['balance'];

            return $resource->toArray($request);
        }, $statement['lines']);

        return $this->success([
            'party' => (new PartyResource($party))->toArray($request),
            'opening_balance' => $statement['opening_balance'],
            'closing_balance' => $statement['closing_balance'],
            'total_gave' => $statement['total_gave'],
            'total_got' => $statement['total_got'],
            'lines' => $lines,
        ]);
    }

    /**
     * Record a non-cash line: goods given or received on credit.
     */
    public function storeTransaction(StorePartyTransaction $request, Party $party): JsonResponse
    {
        $this->assertOwned($party);

        $data = $request->validated();

        $txn = $this->parties->record(
            party: $party,
            direction: PartyTransactionDirection::from($data['direction']),
            amount: Money::normalise((string) $data['amount']),
            date: (string) $data['txn_date'],
            remarks: $data['remarks'] ?? null,
        );

        return $this->success([
            'transaction' => (new TransactionResource($txn))->toArray($request),
            'party' => (new PartyResource($party->refresh()))->toArray($request),
        ], (string) __('party.transaction_recorded'), 201);
    }

    /**
     * Delete a non-cash line. A line that mirrors a cash entry is refused —
     * delete the entry instead, which removes both.
     */
    public function destroyTransaction(Party $party, string $transaction): JsonResponse
    {
        $this->assertOwned($party);

        /** @var PartyTransaction $txn */
        $txn = $party->transactions()->where('uuid', $transaction)->firstOrFail();

        $this->parties->deleteTransaction($txn);

        return $this->resource(new PartyResource($party->refresh()), (string) __('party.transaction_deleted'));
    }

    /**
     * Everyone with money outstanding, largest first — `GET /reports/party`.
     */
    public function outstanding(): JsonResponse
    {
        $result = $this->parties->outstanding((int) Auth::id());

        return $this->success([
            'totals' => $result['totals'],
            'parties' => PartyResource::collection($result['parties'])->resolve(),
        ]);
    }

    /**
     * 404, not 403 — same reasoning as AccountController::assertOwned: a 403
     * would confirm a party exists at that uuid.
     */
    private function assertOwned(Party $party): void
    {
        abort_if((int) $party->user_id !== (int) Auth::id(), 404);
    }

    private function date(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value : null;
    }
}
