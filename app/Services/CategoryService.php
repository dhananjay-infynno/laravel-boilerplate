<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\CategoryType;
use App\Enums\EntryDirection;
use App\Enums\EntryType;
use App\Http\Resources\Category\Resource as CategoryResource;
use App\Models\Category;
use App\Models\EntryBalance;
use App\Support\Money;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Categories: the built-in set every customer shares (`user_id` NULL) plus
 * the customer's own. Only their own can be renamed or deleted.
 *
 * Deleting one is a soft delete. Entries already tagged keep pointing at it,
 * so a statement printed next year still says what the money was for; it just
 * stops being offered in the picker.
 */
final class CategoryService
{
    /** Own categories per customer. A picker with more than this is unusable anyway. */
    public const MAX_OWN = 100;

    /**
     * Everything this customer can pick, built-in first, then their own A–Z.
     *
     * @return Collection<int, Category>
     */
    public function list(int $userId, ?CategoryType $type = null): Collection
    {
        return Category::query()
            ->availableTo($userId)
            ->when($type !== null && $type !== CategoryType::Both, fn ($q) => $q->whereIn('type', [$type->value, CategoryType::Both->value]))
            ->orderByRaw('CASE WHEN user_id IS NULL THEN 0 ELSE 1 END')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();
    }

    /**
     * @param  array{name: string, type: string, color?: string|null}  $input
     */
    public function create(int $userId, array $input): Category
    {
        if (Category::query()->where('user_id', $userId)->count() >= self::MAX_OWN) {
            throw ValidationException::withMessages([
                'name' => (string) __('category.too_many', ['max' => self::MAX_OWN]),
            ]);
        }

        return Category::create([
            'user_id' => $userId,
            'name' => trim($input['name']),
            'type' => $input['type'],
            'icon' => 'tag',
            'color' => $input['color'] ?? null,
            'is_system' => false,
            'sort_order' => 0,
        ]);
    }

    /**
     * @param  array{name?: string, type?: string, color?: string|null}  $input
     */
    public function update(Category $category, array $input): Category
    {
        if (array_key_exists('name', $input)) {
            $input['name'] = trim((string) $input['name']);
        }

        $category->update(array_intersect_key($input, array_flip(['name', 'type', 'color'])));

        return $category->refresh();
    }

    public function delete(Category $category): void
    {
        $category->delete();
    }

    /**
     * Money in and out per category for a date range — `GET /reports/category`.
     *
     * Summed from `entry_balances` like the entries totals, so the figures
     * reconcile with the statements. Moves between the customer's own accounts
     * are left out: they are neither income nor spending, and counting them
     * would show every transfer twice. Per currency, because rupees and
     * dollars do not add up.
     *
     * @return array<string, mixed>
     */
    public function report(int $userId, string $from, string $to): array
    {
        $rows = EntryBalance::query()
            ->join('entries', 'entries.id', '=', 'entry_balances.entry_id')
            ->join('accounts', 'accounts.id', '=', 'entry_balances.account_id')
            ->where('entries.user_id', $userId)
            ->where('entry_balances.user_id', $userId)
            ->where('entry_balances.is_reversed', false)
            ->whereNull('entries.deleted_at')
            ->where('entries.type', '!=', EntryType::AccountToAccount->value)
            ->whereBetween('entry_balances.entry_date', [$from, $to])
            ->groupBy('entries.category_id', 'accounts.currency_code', 'entry_balances.direction')
            ->selectRaw('entries.category_id, accounts.currency_code, entry_balances.direction, COALESCE(SUM(entry_balances.amount), 0) AS total, COUNT(DISTINCT entries.id) AS entry_count')
            ->get();

        $categories = Category::withTrashed()
            ->whereIn('id', $rows->pluck('category_id')->filter()->unique()->all())
            ->get()
            ->keyBy('id');

        /** @var array<string, array<string, mixed>> $lines */
        $lines = [];
        /** @var array<string, array<string, string>> $totals */
        $totals = [];

        foreach ($rows as $row) {
            $categoryId = $row->category_id !== null ? (int) $row->category_id : null;
            $currency = (string) $row->currency_code;
            $key = ($categoryId ?? 0).'|'.$currency;
            $amount = Money::normalise((string) $row->total);
            $isIn = $row->direction === EntryDirection::In->value || $row->direction === EntryDirection::In;

            $lines[$key] ??= [
                'category' => $this->ref($categoryId !== null ? $categories->get($categoryId) : null),
                'currency_code' => $currency,
                'total_in' => Money::ZERO,
                'total_out' => Money::ZERO,
                'entry_count' => 0,
            ];
            $totals[$currency] ??= ['currency_code' => $currency, 'total_in' => Money::ZERO, 'total_out' => Money::ZERO];

            $side = $isIn ? 'total_in' : 'total_out';
            $lines[$key][$side] = Money::add($lines[$key][$side], $amount);
            $lines[$key]['entry_count'] += (int) $row->entry_count;
            $totals[$currency][$side] = Money::add($totals[$currency][$side], $amount);
        }

        $lines = array_map(function (array $line): array {
            $line['net'] = Money::sub($line['total_in'], $line['total_out']);

            return $line;
        }, array_values($lines));

        // Biggest first — what the customer wants to see is where most money went.
        usort($lines, fn (array $a, array $b): int => Money::compare(
            Money::add($b['total_in'], $b['total_out']),
            Money::add($a['total_in'], $a['total_out']),
        ));

        return [
            'from' => $from,
            'to' => $to,
            'totals' => array_values(array_map(function (array $total): array {
                $total['net'] = Money::sub($total['total_in'], $total['total_out']);

                return $total;
            }, $totals)),
            'categories' => $lines,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function ref(?Category $category): array
    {
        if ($category === null) {
            return [
                'uuid' => null,
                'name' => (string) __('category.uncategorised'),
                'color' => null,
                'is_system' => true,
            ];
        }

        return [
            'uuid' => (string) $category->uuid,
            'name' => CategoryResource::displayName($category),
            'color' => $category->color,
            'is_system' => (bool) $category->is_system,
        ];
    }
}
