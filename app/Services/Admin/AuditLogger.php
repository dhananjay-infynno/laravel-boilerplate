<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\AdminAuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Records staff actions.
 *
 * ── Never fails the action it is recording ──────────────────────────────────
 *
 * If the log write throws, the suspension it was describing has usually already
 * happened — the caller writes the change first and records it after. Letting
 * the exception escape would return a 500 for an action that DID take effect,
 * and the natural response to that is to try again, which on a toggle means
 * undoing it. So a failure here is logged loudly and swallowed.
 *
 * That is a deliberate trade and it points one way: a missing audit row is
 * recoverable from the application log, whereas a lie about whether the action
 * succeeded is not.
 */
final class AuditLogger
{
    /**
     * @param  array<string, mixed>  $context
     */
    public function record(
        User $actor,
        string $action,
        ?Model $subject = null,
        array $context = [],
    ): void {
        try {
            AdminAuditLog::query()->create([
                'actor_id' => $actor->id,
                'action' => $action,
                'subject_type' => $subject?->getMorphClass(),
                'subject_id' => $subject?->getKey(),
                'context' => $context === [] ? null : $context,

                /*
                 * Read from the request, not passed in by the caller. A caller
                 * that has to remember to supply its own IP is a caller that
                 * eventually forgets, and the entries that go missing are the
                 * ones written in a hurry.
                 */
                'ip_address' => request()->ip(),
                'user_agent' => mb_substr((string) request()->userAgent(), 0, 255),
                'created_at' => Carbon::now(),
            ]);
        } catch (Throwable $exception) {
            Log::error('Admin audit log write failed.', [
                'actor_id' => $actor->id,
                'action' => $action,
                'subject_type' => $subject?->getMorphClass(),
                'subject_id' => $subject?->getKey(),
                'context' => $context,
                'message' => $exception->getMessage(),
            ]);
        }
    }
}
