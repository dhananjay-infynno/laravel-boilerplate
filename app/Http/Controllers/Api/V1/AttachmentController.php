<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Attachment\StoreAttachment;
use App\Http\Resources\Attachment\Resource as AttachmentResource;
use App\Models\Entry;
use App\Models\EntryAttachment;
use App\Services\AttachmentService;
use App\Traits\ApiResponser;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Receipt attachments on an entry.
 *
 * @tags Attachments
 */
#[Group('Attachments', weight: 31)]
final class AttachmentController extends Controller
{
    use ApiResponser;

    public function __construct(
        private readonly AttachmentService $attachments,
    ) {}

    public function index(Entry $entry): JsonResponse
    {
        $this->assertOwned($entry);

        return $this->success(AttachmentResource::collection($this->attachments->list($entry))->resolve());
    }

    /**
     * Upload a photo or PDF (multipart, field `file`). 402
     * `FEATURE_NOT_IN_PLAN` when the plan has no attachments.
     */
    public function store(StoreAttachment $request, Entry $entry): JsonResponse
    {
        $this->assertOwned($entry);

        $attachment = $this->attachments->add($entry, $request->file('file'));

        return $this->resource(new AttachmentResource($attachment), (string) __('attachment.uploaded'), 201);
    }

    public function destroy(Entry $entry, string $attachment): JsonResponse
    {
        $this->assertOwned($entry);

        /** @var EntryAttachment $model */
        $model = EntryAttachment::query()
            ->where('entry_id', $entry->id)
            ->where('uuid', $attachment)
            ->firstOrFail();

        $this->attachments->delete($model);

        return $this->success(null, (string) __('attachment.deleted'));
    }

    /**
     * The file itself, behind a temporary signed URL (the route has `signed`).
     * Private cache, and inline so an image or PDF opens in place.
     */
    public function file(string $attachment): StreamedResponse
    {
        /** @var EntryAttachment $model */
        $model = EntryAttachment::query()->where('uuid', $attachment)->firstOrFail();

        return Storage::disk($model->disk)->response($model->path, $model->original_name, [
            'Content-Type' => $model->mime,
            'Cache-Control' => 'private, max-age=600',
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex',
        ], 'inline');
    }

    /** 404, not 403 — see AccountController::assertOwned. */
    private function assertOwned(Entry $entry): void
    {
        abort_if((int) $entry->user_id !== (int) Auth::id(), 404);
    }
}
