<?php

declare(strict_types=1);

namespace App\DataObjects;

use App\Enums\EntryType;
use Illuminate\Http\Request;

/**
 * Filters for the entries list.
 *
 * Built from the request in ONE place so the controller cannot accidentally
 * pass an unvalidated value through, and so the shape is identical everywhere
 * the list is produced (screen, report, export).
 *
 * ── The rule that matters here ───────────────────────────────────────────────
 *
 * The account is identified by UUID, never by internal id. The previous
 * implementation exposed spatie's `filter[from_account_id]`, which meant the
 * client had to know an internal primary key — and that ANY integer could be
 * probed. Resolving a uuid scoped to the caller closes that: an id belonging to
 * someone else resolves to nothing, and the list comes back empty rather than
 * leaking a row.
 */
final readonly class EntryFilters
{
    public function __construct(
        public ?string $accountUuid = null,
        public ?EntryType $type = null,
        /** 'IN' | 'OUT' — the direction as the user thinks of it: money in or out. */
        public ?string $direction = null,
        public ?string $dateFrom = null,
        public ?string $dateTo = null,
        /** Matches remarks, reference_no, or the serial number. */
        public ?string $search = null,
        public int $perPage = 25,
        /** Entries linked to one party — its cash side. */
        public ?string $partyUuid = null,
        /** Entries tagged with one category; `none` means untagged. */
        public ?string $categoryUuid = null,
    ) {}

    public static function fromRequest(Request $request): self
    {
        $filter = (array) $request->input('filter', []);

        $type = $filter['type'] ?? $request->input('type');
        $direction = strtoupper((string) ($filter['direction'] ?? $request->input('direction') ?? ''));

        return new self(
            accountUuid: self::clean($filter['account_uuid'] ?? $filter['account_id'] ?? $request->input('account_uuid')),
            type: is_string($type) ? EntryType::tryFrom($type) : null,
            direction: in_array($direction, ['IN', 'OUT'], true) ? $direction : null,
            dateFrom: self::date($filter['date_from'] ?? $request->input('date_from')),
            dateTo: self::date($filter['date_to'] ?? $request->input('date_to')),
            search: self::clean($filter['search'] ?? $request->input('search')),
            // Capped. An unbounded `limit` is a trivial way to make the server
            // serialise a hundred thousand rows into memory.
            perPage: min(100, max(1, (int) ($request->input('limit') ?? 25))),
            partyUuid: self::clean($filter['party_uuid'] ?? $request->input('party_uuid')),
            categoryUuid: self::clean($filter['category_uuid'] ?? $request->input('category_uuid')),
        );
    }

    /** True when the caller narrowed the list at all — used to decide caching. */
    public function isFiltered(): bool
    {
        return $this->accountUuid !== null
            || $this->type !== null
            || $this->direction !== null
            || $this->dateFrom !== null
            || $this->dateTo !== null
            || $this->search !== null
            || $this->partyUuid !== null
            || $this->categoryUuid !== null;
    }

    private static function clean(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * Accept only `Y-m-d`.
     *
     * Anything else is discarded rather than passed to the database — a raw
     * string reaching a date comparison is how a filter turns into an error the
     * user cannot act on.
     */
    private static function date(mixed $value): ?string
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        return $value;
    }
}
