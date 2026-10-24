<?php

declare(strict_types=1);

namespace App\Http\Requests\Category;

use App\Enums\CategoryType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Create (POST) or rename (PATCH) one of the customer's own categories. */
final class SaveCategory extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('post');
        $category = $this->route('category');

        return [
            'name' => [
                $creating ? 'required' : 'sometimes',
                'string',
                'max:60',
                // Unique among this customer's live categories.
                Rule::unique('categories', 'name')
                    ->where('user_id', $this->user()->id)
                    ->whereNull('deleted_at')
                    ->ignore($category?->id),
            ],
            'type' => [$creating ? 'required' : 'sometimes', Rule::in(CategoryType::values())],
            'color' => ['sometimes', 'nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
        ];
    }
}
