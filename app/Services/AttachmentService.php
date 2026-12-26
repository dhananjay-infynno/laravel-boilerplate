<?php

declare(strict_types = 1);

namespace App\Services;

use App\Models\User;
use App\Models\Entry;
use Illuminate\Support\Str;
use App\Models\EntryAttachment;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use App\Exceptions\Domain\FeatureNotInPlanException;

/**
 * Receipt attachments: a photo or PDF of the bill, on an entry.
 *
 * Rules:
 *   - the plan's `attachments` feature decides who may ADD (402 otherwise);
 *     viewing and deleting stay open, so a downgrade never hides a receipt
 *   - at most MAX_PER_ENTRY files per entry
 *   - files on the private disk, under attachments/{user}/{entry}/
 *   - `entries.attachment_count` is recounted in the same transaction as every
 *     add and delete, so it can never drift
 */
final class AttachmentService
{
    public const DISK = 'local';

    public const MAX_PER_ENTRY = 5;

    /** Kilobytes, for the `max:` validation rule. */
    public const MAX_KB = 5120;

    public const MIMES = ['jpg', 'jpeg', 'png', 'webp', 'pdf'];

    public function __construct(
        private readonly EntitlementService $entitlements,
    ) {}

    /** @return Collection<int, EntryAttachment> */
    public function list(Entry $entry): Collection
    {
        return EntryAttachment::query()
            ->where('entry_id', $entry->id)
            ->orderBy('id')
            ->get();
    }

    public function add(Entry $entry, UploadedFile $file): EntryAttachment
    {
        if (! $this->entitlements->for((int) $entry->user_id)->canAttach) {
            throw new FeatureNotInPlanException('attachments');
        }

        $user = User::query()->findOrFail($entry->user_id, ['id', 'uuid']);
        $extension = strtolower($file->guessExtension() ?: $file->getClientOriginalExtension() ?: 'bin');
        $uuid = (string) Str::uuid7();
        $path = "attachments/{$user->uuid}/{$entry->uuid}/{$uuid}.{$extension}";

        // The file first: if the DB write fails the orphan is cleaned below;
        // the other way round would leave a row pointing at nothing.
        Storage::disk(self::DISK)->putFileAs(dirname($path), $file, basename($path));

        try {
            return DB::transaction(function () use ($entry, $file, $path, $uuid): EntryAttachment {
                // Lock the entry row so two uploads cannot both pass the limit.
                Entry::query()->whereKey($entry->id)->lockForUpdate()->first();

                $count = EntryAttachment::query()->where('entry_id', $entry->id)->count();

                if ($count >= self::MAX_PER_ENTRY) {
                    throw ValidationException::withMessages([
                        'file' => (string) __('attachment.too_many', ['max' => self::MAX_PER_ENTRY]),
                    ]);
                }

                // forceCreate: every value here is server-generated, and `uuid`
                // must be the one already used as the file name above — it is
                // deliberately not fillable, so create() threw on it.
                $attachment = EntryAttachment::query()->forceCreate([
                    'uuid' => $uuid,
                    'user_id' => $entry->user_id,
                    'entry_id' => $entry->id,
                    'disk' => self::DISK,
                    'path' => $path,
                    'original_name' => mb_substr($file->getClientOriginalName() ?: basename($path), 0, 190),
                    'mime' => (string) ($file->getMimeType() ?: 'application/octet-stream'),
                    'size_bytes' => (int) $file->getSize(),
                ]);

                $this->recount($entry);

                return $attachment;
            });
        } catch (\Throwable $exception) {
            Storage::disk(self::DISK)->delete($path);

            throw $exception;
        }
    }

    public function delete(EntryAttachment $attachment): void
    {
        DB::transaction(function () use ($attachment): void {
            $entry = Entry::withTrashed()->whereKey($attachment->entry_id)->lockForUpdate()->first();
            $attachment->delete();

            if ($entry instanceof Entry) {
                $this->recount($entry);
            }
        });

        // After the commit: a rolled-back delete must not have lost the file.
        Storage::disk($attachment->disk)->delete($attachment->path);
    }

    /** Every receipt file of one customer — account purge. */
    public function deleteAllFilesFor(User $user): void
    {
        Storage::disk(self::DISK)->deleteDirectory("attachments/{$user->uuid}");
    }

    private function recount(Entry $entry): void
    {
        Entry::withTrashed()->whereKey($entry->id)->update([
            'attachment_count' => EntryAttachment::query()->where('entry_id', $entry->id)->count(),
        ]);
    }
}
