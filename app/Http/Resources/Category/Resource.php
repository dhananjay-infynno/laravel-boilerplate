<?php

declare(strict_types=1);

namespace App\Http\Resources\Category;

use App\Models\Category;
use Dedoc\Scramble\Attributes\SchemaName;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;

/**
 * A category. Built-in ones are shown in the request's language; a customer's
 * own are shown exactly as typed.
 *
 * @property Category $resource
 */
#[SchemaName('Category')]
final class Resource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $category = $this->resource;

        return [
            'uuid' => (string) $category->uuid,
            'name' => self::displayName($category),
            'type' => $category->type?->value,
            'icon' => $category->icon,
            'color' => $category->color,
            'is_system' => (bool) $category->is_system,
        ];
    }

    public static function displayName(Category $category): string
    {
        if (! $category->is_system) {
            return (string) $category->name;
        }

        $key = 'category.system.'.Str::slug((string) $category->name, '_');

        return Lang::has($key) ? (string) __($key) : (string) $category->name;
    }
}
