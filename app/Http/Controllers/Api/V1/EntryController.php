<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\DataObjects\EntryFilters;
use App\Http\Controllers\Controller;
use App\Http\Requests\Entry\StoreEntry;
use App\Http\Resources\Entry\Resource as EntryResource;
use App\Models\Entry;
use App\Services\EntryService;
use App\Traits\ApiResponser;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * @tags Entries
 */
#[Group('Entries', weight: 30)]
final class EntryController extends Controller
{
    use ApiResponser, AuthorizesRequests;

    public function __construct(
        private readonly EntryService $entryService,
    ) {}

    /**
     * List entries.
     *
     * Cursor paginated with no total count — COUNT(*) over a real ledger is the
     * query that takes the database down.
     */
    #[QueryParameter('filter[account_uuid]', description: 'Matches BOTH sides of a transfer.')]
    #[QueryParameter('filter[type]', description: 'CREDIT_ENTRY | DEBIT_ENTRY | ACCOUNT_TO_ACCOUNT | EXTERNAL_TRANSFER')]
    #[QueryParameter('filter[direction]', description: 'IN | OUT — money in or out, across both legs.')]
    #[QueryParameter('filter[date_from]', description: 'Y-m-d, inclusive.')]
    #[QueryParameter('filter[date_to]', description: 'Y-m-d, inclusive.')]
    #[QueryParameter('filter[search]', description: 'Remarks, reference number, or serial number.')]
    #[QueryParameter('limit')]
    #[QueryParameter('cursor')]
    public function index(Request $request): JsonResponse
    {
        $userId = (int) Auth::id();
        $filters = EntryFilters::fromRequest($request);

        /*
         * Totals ride in `meta`, computed over the WHOLE filtered range rather
         * than the current page. A client summing the 25 rows it can see would
         * display a figure that is wrong and that changes as the user scrolls —
         * in a money app that reads as the ledger being broken.
         */
        return $this->collection(
            EntryResource::collection($this->entryService->paginate($userId, $filters)),
            null,
            $this->entryService->totals($userId, $filters),
        );
    }

    /**
     * Create an entry.
     *
     * Requires an `Idempotency-Key` header — the middleware refuses without
     * one. Returns the entry plus the affected accounts' new balances so the
     * client updates its cache without a second round trip.
     */
    public function store(StoreEntry $request): JsonResponse
    {
        $result = $this->entryService->create($request->toData());

        return $this->success([
            'entry' => new EntryResource($result['entry']),
            'balances' => $result['balances'],
        ], (string) __('entry.created'), 201);
    }

    /**
     * Show an entry.
     */
    public function show(Entry $entry): JsonResponse
    {
        $this->authorize('view', $entry);

        $entry->load(['fromAccount', 'toAccount', 'category', 'balances']);

        return $this->resource(new EntryResource($entry));
    }

    /**
     * Delete an entry.
     *
     * Soft delete, synchronous balance reversal, then an async replay of the
     * later snapshots.
     */
    public function destroy(Entry $entry): JsonResponse
    {
        $this->authorize('delete', $entry);

        $this->entryService->delete($entry);

        return $this->success(null, (string) __('entry.deleted'));
    }
}
