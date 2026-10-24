<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\CategoryType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Category\SaveCategory;
use App\Http\Resources\Category\Resource as CategoryResource;
use App\Models\Category;
use App\Services\CategoryService;
use App\Traits\ApiResponser;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Categories for entries — the built-in set plus the customer's own.
 *
 * @tags Categories
 */
#[Group('Categories', weight: 36)]
final class CategoryController extends Controller
{
    use ApiResponser;

    public function __construct(
        private readonly CategoryService $categories,
    ) {}

    /**
     * Everything the customer can pick. Built-in names come back in the
     * request's language.
     */
    #[QueryParameter('type', description: 'credit | debit — only categories that fit; `both` ones are always included.')]
    public function index(Request $request): JsonResponse
    {
        $type = is_string($request->input('type')) ? CategoryType::tryFrom($request->input('type')) : null;

        return $this->success(
            CategoryResource::collection($this->categories->list((int) Auth::id(), $type))->resolve(),
        );
    }

    public function store(SaveCategory $request): JsonResponse
    {
        $category = $this->categories->create((int) Auth::id(), $request->validated());

        return $this->resource(new CategoryResource($category), (string) __('category.created'), 201);
    }

    public function update(SaveCategory $request, Category $category): JsonResponse
    {
        $this->assertOwn($category);

        return $this->resource(
            new CategoryResource($this->categories->update($category, $request->validated())),
            (string) __('category.updated'),
        );
    }

    /**
     * Delete one of your own categories. Entries already tagged keep the name.
     */
    public function destroy(Category $category): JsonResponse
    {
        $this->assertOwn($category);

        $this->categories->delete($category);

        return $this->success(null, (string) __('category.deleted'));
    }

    /**
     * Money in and out per category — `GET /reports/category`. Moves between
     * your own accounts are left out.
     */
    #[QueryParameter('date_from', description: 'Y-m-d, inclusive.')]
    #[QueryParameter('date_to', description: 'Y-m-d, inclusive.')]
    public function report(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'date_from' => ['required', 'date_format:Y-m-d'],
            'date_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:date_from'],
        ]);

        // Same ceiling as the other reports.
        $days = (strtotime($validated['date_to']) - strtotime($validated['date_from'])) / 86400;
        abort_if($days > 366, 422, (string) __('report.range_too_wide', ['days' => 366]));

        return $this->success($this->categories->report(
            (int) Auth::id(),
            $validated['date_from'],
            $validated['date_to'],
        ));
    }

    /**
     * Someone else's category is a 404 (it must not be confirmed to exist); a
     * built-in one is a 403 — everyone can see those, they just cannot change
     * them.
     */
    private function assertOwn(Category $category): void
    {
        abort_if($category->user_id === null, 403, (string) __('category.system_locked'));
        abort_if((int) $category->user_id !== (int) Auth::id(), 404);
    }
}
