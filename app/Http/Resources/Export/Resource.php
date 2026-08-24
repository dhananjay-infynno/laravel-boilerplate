<?php

declare(strict_types=1);

namespace App\Http\Resources\Export;

use App\Models\Export;
use Dedoc\Scramble\Attributes\SchemaName;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property Export $resource
 */
#[SchemaName('Export')]
final class Resource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'uuid' => (string) $this->resource->uuid,
            'type' => (string) $this->resource->type,
            'format' => (string) $this->resource->format,
            'status' => $this->resource->status->value,
            'filters' => (array) ($this->resource->filters ?? []),
            'row_count' => $this->resource->row_count,
            'file_size' => $this->resource->file_size,
            // Lets the client confirm the download arrived intact, and gives
            // support something to compare against a disputed file.
            'file_hash' => $this->resource->file_hash,
            'expires_at' => $this->resource->expires_at,
            'downloaded_at' => $this->resource->downloaded_at,
            'download_count' => (int) $this->resource->download_count,
            'flush_requested' => (bool) $this->resource->flush_requested,
            'flushed_at' => $this->resource->flushed_at,
            // Surfaced so a failed export explains itself instead of sitting
            // there looking stuck.
            'error' => $this->resource->error,
            'created_at' => $this->resource->created_at,

            /*
             * `file_path` is deliberately ABSENT. It is a server-side storage
             * location, not a capability — downloads go through the endpoint,
             * which re-checks ownership.
             */
            'download_url' => $this->resource->status->value === 'completed'
                ? route('exports.download', ['export' => $this->resource->uuid])
                : null,
        ];
    }
}
