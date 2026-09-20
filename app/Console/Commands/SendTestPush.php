<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\PushToken;
use App\Models\User;
use App\Services\Push\FcmClient;
use Illuminate\Console\Command;
use Throwable;

/**
 * `php artisan fcm:test you@example.com` — send a real notification, now.
 *
 * ── Why this exists ─────────────────────────────────────────────────────────
 *
 * "No notification arrived" is the least informative bug report a system can
 * produce, because the chain has six links and a break in any one is silent:
 *
 *     transfer created -> notification queued -> worker picks it up ->
 *     database channel -> fcm channel -> a live token -> Google -> the device
 *
 * This command cuts out the first four. It talks straight to FCM with the
 * tokens on record and prints exactly what Google says about each one. If it
 * succeeds and the device stays quiet, the problem is on the device — a
 * notification channel, a permission, a battery optimiser. If it fails, the
 * reason is printed verbatim, and the reasons are specific:
 *
 *   SENDER_ID_MISMATCH   the token belongs to a DIFFERENT Firebase project —
 *                        usually a client still running an older build
 *   UNREGISTERED         the app was uninstalled, or the browser revoked it
 *   INVALID_ARGUMENT     malformed token; often an Expo token where a native
 *                        FCM one was expected
 *   401 / 403            the service account cannot send for this project
 *
 * None of those are guessable from silence, and each has a different fix.
 */
final class SendTestPush extends Command
{
    protected $signature = 'fcm:test {user : Email address, or a user id}';

    protected $description = 'Send a test push notification to every registered device for one user';

    public function handle(): int
    {
        $identifier = (string) $this->argument('user');

        $user = User::query()
            ->when(
                is_numeric($identifier),
                fn ($query) => $query->where('id', (int) $identifier),
                fn ($query) => $query->where('email', $identifier),
            )
            ->first();

        if (! $user) {
            $this->error("No user matching \"{$identifier}\".");

            return self::FAILURE;
        }

        $this->newLine();
        $this->line("  Sending to <options=bold>{$user->email}</> (id {$user->id})");
        $this->newLine();

        if (! config('fcm.enabled')) {
            $this->error('  FCM_ENABLED is false. Run `php artisan fcm:check` first.');

            return self::FAILURE;
        }

        /** @var \Illuminate\Database\Eloquent\Collection<int, PushToken> $tokens */
        $tokens = PushToken::query()->ownedBy((int) $user->id)->get();

        if ($tokens->isEmpty()) {
            /*
             * The single most common cause, and the one people look for last —
             * because every visible switch says notifications are on. Those
             * switches describe an INTENTION; this table is the fact.
             */
            $this->error('  No device tokens on record for this user.');
            $this->newLine();
            $this->line('  Nothing can be delivered until a client registers one:');
            $this->line('   • Web — open Settings and check the "Browser notifications" card.');
            $this->line('     It now says what is blocking registration. Push needs https or');
            $this->line('     localhost; on a LAN address there is no service worker at all.');
            $this->line('   • Mobile — Settings → Notifications. The switch reads OFF until the');
            $this->line('     OS permission is granted, so turn it on there and accept the prompt.');
            $this->line('     Requires a development or release build, never Expo Go.');

            return self::FAILURE;
        }

        $delivered = 0;

        foreach ($tokens as $token) {
            $label = $token->device_name ?: $token->platform->label();

            if ($token->failed_at !== null) {
                $this->line("  <fg=yellow>skipped</> {$label} — marked dead ({$token->failure_reason})");
                $this->line('           It will register again by itself next time the client opens.');

                continue;
            }

            try {
                $result = app(FcmClient::class)->sendDetailed(
                    $token,
                    'FinTrack test',
                    'If you can read this, push notifications are working.',
                    ['type' => 'test', 'route' => '/external-transfers'],
                );
            } catch (Throwable $exception) {
                $this->line("  <fg=red>failed</>  {$label} — {$exception->getMessage()}");

                continue;
            }

            if ($result['ok']) {
                $delivered++;
                $this->line("  <fg=green>sent</>    {$label} ({$token->platform->value})");

                if ($token->platform->needsApns()) {
                    /*
                     * FCM accepts an iOS message whether or not Apple will take
                     * it. Without the APNs key uploaded, this line is the only
                     * indication that "sent" does not mean "delivered".
                     */
                    $this->line('           iOS: accepted by FCM. Apple will drop it unless the APNs');
                    $this->line('           .p8 key is uploaded to the Firebase project.');
                }

                continue;
            }

            $this->line("  <fg=red>failed</>  {$label} — {$result['reason']}");

            if ($result['reason'] === 'SENDER_ID_MISMATCH') {
                $this->line('           This token was issued by a DIFFERENT Firebase project.');
                $this->line('           Usually a client still running an older build — reinstall it.');
            }

            if ($result['detail']) {
                $this->line("           {$result['detail']}");
            }
        }

        $this->newLine();

        if ($delivered === 0) {
            $this->line('  <fg=red;options=bold>Nothing was delivered.</>');
            $this->newLine();

            return self::FAILURE;
        }

        $this->line("  <fg=green;options=bold>Handed {$delivered} message(s) to Google.</>");
        $this->line('  If a device stays quiet from here, the problem is on the device:');
        $this->line('  notification permission, the "Transfers" channel being muted, or');
        $this->line('  battery optimisation holding the app.');
        $this->newLine();

        return self::SUCCESS;
    }
}
