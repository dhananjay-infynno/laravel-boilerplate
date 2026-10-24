<?php

declare(strict_types=1);

namespace App\Http\Requests\Attachment;

use App\Services\AttachmentService;
use Illuminate\Foundation\Http\FormRequest;

/** A photo or PDF of the receipt. Checked by content, not by the file name. */
final class StoreAttachment extends FormRequest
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
            'file' => [
                'required',
                'file',
                'mimes:'.implode(',', AttachmentService::MIMES),
                'max:'.AttachmentService::MAX_KB,
            ],
        ];
    }
}
