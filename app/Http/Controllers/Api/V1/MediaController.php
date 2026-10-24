<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Media;
use App\Traits\ApiResponser;
use App\Services\MediaService;
use Illuminate\Http\JsonResponse;
use App\Http\Controllers\Controller;
use Dedoc\Scramble\Attributes\Group;

/**
 * @tags Media
 */
#[Group('Media', weight: 50)]
class MediaController extends Controller
{
    use ApiResponser;

    public function __construct(private MediaService $mediaService) {}

    /**
     * Delete.
     *
     * @response array{message: string}
     */
    public function destroy(Media $media): JsonResponse
    {
        /*
         * Ownership. This route took a bare numeric id and deleted whatever it
         * pointed at, so any signed-in user could delete anyone's media by
         * counting. Only media attached to the caller's own user record may go;
         * anything else is a 404, which does not confirm it exists.
         */
        $owned = \Illuminate\Support\Facades\DB::table('mediables')
            ->where('media_id', $media->id)
            ->where('mediable_type', \App\Models\User::class)
            ->where('mediable_id', \Illuminate\Support\Facades\Auth::id())
            ->exists();

        abort_unless($owned, 404);

        $data = $this->mediaService->destroy($media);

        return $this->success($data);
    }
}
