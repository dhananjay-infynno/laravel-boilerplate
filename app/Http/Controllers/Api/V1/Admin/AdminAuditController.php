<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminAuditLog;
use App\Models\User;
use App\Traits\ApiResponser;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Reading the audit log.
 *
 * ── Why this existed as a write-only table ──────────────────────────────────
 *
 * `admin_audit_logs` has been recording every suspension, role change and
 * settings edit since the admin API was locked down, and the `audit.view`
 * permission has been grantable on the roles screen the whole time — with no
 * route behind it. A ticked checkbox that does nothing is worse than a missing
 * one: it tells whoever configured the role that somebody is watching.
 *
 * ── The log is not editable, and not deletable ─────────────────────────────
 *
 * Read-only by design — there is no PUT or DELETE here and there should never
 * be one. A log an administrator can quietly revise is not evidence of
 * anything, which is why the table has no `updated_at` and the actor foreign
 * key is `restrictOnDelete`.
 *
 * @tags Admin / Audit
 */
#[Group('Admin / Audit', weight: 74)]
final class AdminAuditController extends Controller
{
    use ApiResponser;

    /**
     * Recent staff actions, newest first.
     */
    #[QueryParameter('action', description: 'Exact action, e.g. `user.suspended`.')]
    #[QueryParameter('actor', description: 'Staff member uuid.')]
    #[QueryParameter('subject', description: 'Affected user uuid.')]
    #[QueryParameter('per_page', description: 'Default 50, max 200.')]
    public function index(Request $request): JsonResponse
    {
        $actorUuid = (string) $request->query('actor', '');
        $subjectUuid = (string) $request->query('subject', '');

        $page = AdminAuditLog::query()
            ->with(['actor:id,uuid,first_name,last_name,email'])
            ->when(
                $request->filled('action'),
                fn (Builder $query) => $query->where('action', $request->query('action')),
            )
            ->when($actorUuid !== '', function (Builder $query) use ($actorUuid): void {
                /*
                 * Resolved to an internal id rather than joined.
                 *
                 * Internal ids never leave the API, so the client can only
                 * send a uuid — and a `whereHas` here would run a correlated
                 * subquery against `users` for every row scanned. One lookup
                 * is cheaper and uses `idx_audit_actor_time` directly.
                 */
                $query->where('actor_id', $this->idFor($actorUuid));
            })
            ->when($subjectUuid !== '', function (Builder $query) use ($subjectUuid): void {
                $query->where('subject_type', User::class)
                    ->where('subject_id', $this->idFor($subjectUuid));
            })
            ->orderByDesc('id')
            ->cursorPaginate(min((int) $request->query('per_page', 50), 200));

        $rows = collect($page->items())->map(fn (AdminAuditLog $log): array => [
            'uuid' => $log->uuid,
            'action' => $log->action,
            'actor' => $log->actor === null ? null : [
                'uuid' => $log->actor->uuid,
                'name' => $log->actor->name,
                'email' => $log->actor->email,
            ],
            'subject_type' => $log->subject_type === null
                ? null
                : class_basename((string) $log->subject_type),
            'context' => $log->context,
            'ip_address' => $log->ip_address,
            'created_at' => $log->created_at?->format('d-m-Y H:i:s'),
        ])->all();

        return $this->success($rows, null, 200, [
            'next_cursor' => $page->nextCursor()?->encode(),
        ]);
    }

    /**
     * Internal id for a public uuid, or a value that matches nothing.
     *
     * `-1` rather than null on a miss: a null would make the `where` clause
     * `actor_id IS NULL`, which no row satisfies but reads like a bug. An
     * impossible id says "filter for something that does not exist" plainly,
     * and returns the empty list the caller asked for.
     */
    private function idFor(string $uuid): int
    {
        return (int) (User::query()->where('uuid', $uuid)->value('id') ?? -1);
    }
}
