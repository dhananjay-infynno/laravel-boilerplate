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
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * @tags Entries
 */
#[Group('Entries', weight: 30)]
final class EntryController extends Controller
{
    use ApiResponser;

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
    #[QueryParameter('filter[party_uuid]', description: 'Entries linked to one party.')]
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
        $result['entry']->load(['fromAccount', 'toAccount', 'party', 'category']);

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
        $this->assertOwned($entry);

        $entry->load([
            'fromAccount', 'toAccount', 'balances',
            'category' => fn ($q) => $q->withTrashed(),
            'party' => fn ($q) => $q->withTrashed(),
        ]);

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
        $this->assertOwned($entry);

        $this->entryService->delete($entry);

        return $this->success(null, (string) __('entry.deleted'));
    }

    /**
     * Ownership, checked directly rather than through the Gate.
     *
     * ── Why this is not `$this->authorize('view', $entry)` ──────────────────
     *
     * It used to be, and tapping any row in a listing returned a 500.
     *
     * `authorize()` runs the Gate, and Spatie's permission package installs a
     * `Gate::before` hook (`permission.register_permission_check_method`) that
     * consults the permissions tables and their cache on the way past EVERY
     * ability check. So a comparison of two integers was reaching a package
     * this ledger does not otherwise use, over the database, before it could
     * answer — and anything wrong anywhere in that path (unmigrated tables, a
     * cache store that is not there, a guard that does not resolve) surfaces as
     * a 500 on "show me this transaction".
     *
     * EntryPolicy::view was `$user->id === $entry->user_id` and nothing else,
     * so nothing is lost by asking that question here: no Gate, no round trip,
     * no dependency on an unrelated package's schema. The policy stays for
     * anything that legitimately wants Gate semantics (Filament, admin).
     *
     * 404, NOT 403. `user_id` is the owner of the BOOK the entry appears in, so
     * each side of an accepted external transfer sees its own row and not the
     * other's — and a 403 would confirm that someone else's entry exists at
     * that uuid, which is information the caller has no business having.
     */
    private function assertOwned(Entry $entry): void
    {
        abort_if((int) $entry->user_id !== (int) Auth::id(), 404);
    }
}
