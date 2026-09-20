<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\PushToken;
use App\Traits\ApiResponser;
use Illuminate\Http\JsonResponse;
use App\Http\Controllers\Controller;
use Dedoc\Scramble\Attributes\Group;
use App\Services\NotificationService;
use App\Services\PushTokenService;
use Dedoc\Scramble\Attributes\QueryParameter;
use App\Http\Requests\Notification\RegisterPushToken;
use App\Http\Resources\UserDevice\Resource as UserDeviceResource;
use App\Http\Requests\Notification\Request as NotificationRequest;
use App\Http\Resources\Notification\Resource as NotificationResource;

/**
 * @tags Notification
 */
#[Group('Notification', weight: 40)]
class NotificationController extends Controller
{
    use ApiResponser;

    private NotificationService $notificationService;

    public function __construct(private readonly PushTokenService $pushTokens)
    {
        $this->notificationService = new NotificationService;
    }

    /**
     * List.
     */
    #[QueryParameter('appends')]
    public function index()
    {
        $data = $this->notificationService->collection();

        return NotificationResource::collection($data);
    }

    /**
     * Mark read.
     *
     * @response array{message: string}
     */
    public function readAllNotification(NotificationRequest $request)
    {
        $data = $this->notificationService->readAllNotification($request->validated());

        return $data;
    }

    /**
     * Mark unread.
     *
     * @response array{message: string}
     */
    public function markAsUnread(NotificationRequest $request)
    {
        $data = $this->notificationService->markAsUnread($request->validated());

        return $data;
    }

    /**
     * Register this device for push.
     *
     * Called after the client has permission and FCM has issued a token.
     * Idempotent by design: the same token posted twice updates one row rather
     * than creating two, and a token that had been marked dead comes back to
     * life — see PushTokenService.
     */
    public function registerPushToken(RegisterPushToken $request): JsonResponse
    {
        $this->pushTokens->register(
            $request->user(),
            (string) $request->validated('token'),
            // The body wins over the header: the web client registers a token
            // for a BROWSER, which is not necessarily the client making this
            // particular request.
            $request->validated('device_type') ?? $request->header('X-Device-Type'),
            $request->validated('device_name') ?? $request->header('X-Device-Name'),
        );

        return $this->success(null, (string) __('message.success'));
    }

    /**
     * Stop pushing to this device.
     *
     * The client calls this when the user turns notifications off, and on
     * sign-out — a token left registered on a shared computer keeps delivering
     * somebody's transfer notifications to whoever uses it next.
     */
    public function forgetPushToken(RegisterPushToken $request): JsonResponse
    {
        $this->pushTokens->forget($request->user(), (string) $request->validated('token'));

        return $this->success(null, (string) __('message.success'));
    }

    /**
     * The devices this user can actually be pushed to.
     *
     * ── Why a client needs to see this ──────────────────────────────────────
     *
     * Every switch in both apps describes an INTENTION — "I would like
     * notifications". Whether one can actually be delivered depends on a row in
     * `push_tokens`, and until now nothing on either client could see that
     * table. So a browser that had quietly failed to register still showed
     * "On for this browser", because that reads the browser permission.
     *
     * Registration failures are swallowed on purpose (they happen in the
     * background, and a user not thinking about notifications should not be
     * shown an error about them) — which is exactly why the state has to be
     * visible somewhere the user goes looking.
     *
     * The token itself is never returned: `$hidden` on the model, and it is a
     * credential for pushing to that device.
     *
     * @response array{data: array<int, array{platform: string, platform_label: string, device_name: string|null, last_used_at: string|null, failed_at: string|null, failure_reason: string|null}>}
     */
    public function pushTokens(): JsonResponse
    {
        $tokens = PushToken::query()
            ->ownedBy((int) auth()->id())
            ->orderByDesc('last_used_at')
            ->get()
            ->map(fn (PushToken $token): array => [
                'platform' => $token->platform->value,
                'platform_label' => $token->platform->label(),
                'device_name' => $token->device_name,
                'last_used_at' => $token->last_used_at?->format('d-m-Y H:i:s'),
                'failed_at' => $token->failed_at?->format('d-m-Y H:i:s'),
                'failure_reason' => $token->failure_reason,
            ])
            ->all();

        return $this->success($tokens);
    }

    public function unreadCount(): JsonResponse
    {
        $data = $this->notificationService->unreadCount();

        return $this->success($data);
    }
}
