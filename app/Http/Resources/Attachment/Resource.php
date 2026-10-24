<?php

declare(strict_types=1);

namespace App\Http\Resources\Attachment;

use App\Models\EntryAttachment;
use App\Support\Dates;
use Dedoc\Scramble\Attributes\SchemaName;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\URL;

/**
 * A receipt. `url` is a signed link valid for 30 minutes — it works in an
 * <img>, a new tab or the phone's viewer, none of which carry the bearer token.
 *
 * @property EntryAttachment $resource
 */
#[SchemaName('EntryAttachment')]
final class Resource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $attachment = $this->resource;

        return [
            'uuid' => (string) $attachment->uuid,
            'name' => (string) $attachment->original_name,
            'mime' => (string) $attachment->mime,
            'size_bytes' => (int) $attachment->size_bytes,
            'is_image' => $attachment->isImage(),
            'url' => URL::temporarySignedRoute(
                'attachments.file',
                now()->addMinutes(30),
                ['attachment' => $attachment->uuid],
            ),
            'created_at' => Dates::dateTime($attachment->created_at),
        ];
    }
}
