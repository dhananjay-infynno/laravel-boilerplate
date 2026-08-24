<?php

declare(strict_types=1);

namespace App\Http\Requests\Export;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class RequestExport extends FormRequest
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
        return [
            'format' => ['sometimes', Rule::in(['xlsx', 'csv'])],
            'date_from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'date_to' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'account_uuid' => ['sometimes', 'nullable', 'uuid'],
            /*
             * Records the INTENT only. Nothing is deleted by this request —
             * flushing needs a separate call with the password and a typed
             * confirmation, made after the file exists and can be checked.
             *
             * A single call that exported and deleted in one step would destroy
             * a ledger on the strength of a file nobody had opened.
             */
            'flush_after' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function filters(): array
    {
        return array_filter([
            'date_from' => $this->input('date_from'),
            'date_to' => $this->input('date_to'),
            'account_uuid' => $this->input('account_uuid'),
        ], static fn ($value) => $value !== null && $value !== '');
    }
}
