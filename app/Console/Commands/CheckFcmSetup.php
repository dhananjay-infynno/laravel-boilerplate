<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\PushToken;
use App\Services\Push\FcmClient;
use Illuminate\Console\Command;
use Throwable;

/**
 * `php artisan fcm:check` — is push actually going to work?
 *
 * ── Why a command rather than a paragraph in a README ───────────────────────
 *
 * Every failure mode in an FCM setup is silent. A wrong credential file, a
 * duplicated key in `.env`, a project id that does not match the service
 * account, a queue that is not running: none of them raise anything a person
 * sees. The app keeps working, transfers keep being created, and notifications
 * simply never arrive — which is indistinguishable from "nobody has sent me one
 * yet" until enough time passes that you start to doubt yourself.
 *
 * Two of these have already happened on this project:
 *
 *   - `service-account.json` was a copy of `google-services.json`. Both are
 *     Firebase JSON, both look right in a directory listing, and one of them
 *     cannot authenticate anything.
 *
 *   - `.env` ended up with two `FCM_ENABLED` lines. phpdotenv is immutable, so
 *     the first won and the second — the one that said `true` — was ignored
 *     without a word.
 *
 * So this asks the questions in order and stops at the first real answer.
 */
final class CheckFcmSetup extends Command
{
    protected $signature = 'fcm:check';

    protected $description = 'Verify the Firebase Cloud Messaging setup and explain anything wrong';

    public function handle(): int
    {
        $this->newLine();
        $this->line('  <options=bold>FCM setup check</>');
        $this->newLine();

        $problems = 0;

        $problems += $this->checkDuplicateEnvKeys();
        $problems += $this->checkEnabled();
        $problems += $this->checkProjectId();

        $credentials = $this->checkCredentials();
        $problems += $credentials === null ? 1 : 0;

        if ($credentials !== null) {
            $problems += $this->checkProjectMatch($credentials);
            $problems += $this->checkTokenExchange();
        }

        $this->checkRegisteredDevices();

        $this->newLine();

        if ($problems > 0) {
            $this->line("  <fg=red;options=bold>{$problems} problem(s).</> Push will not work until these are fixed.");
            $this->newLine();

            return self::FAILURE;
        }

        $this->line('  <fg=green;options=bold>All good.</> Remember the queue worker — these are queued notifications,');
        $this->line('  so with no worker running nothing is sent no matter how correct this is.');
        $this->newLine();

        return self::SUCCESS;
    }

    /**
     * Duplicate keys in `.env`.
     *
     * phpdotenv runs in IMMUTABLE mode under Laravel: the first assignment of a
     * key wins and later ones are discarded silently. Nothing warns. A block
     * pasted in twice — which is what happens when a file is edited from both
     * ends — produces a value that contradicts what you can plainly read.
     */
    private function checkDuplicateEnvKeys(): int
    {
        $path = base_path('.env');

        if (! is_readable($path)) {
            $this->warn('  ? .env not readable — skipping the duplicate-key check.');

            return 0;
        }

        $seen = [];
        $duplicates = [];

        foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (! preg_match('/^\s*([A-Z][A-Z0-9_]*)\s*=/', $line, $matches)) {
                continue;
            }

            $key = $matches[1];

            if (isset($seen[$key])) {
                $duplicates[$key] = true;
            }

            $seen[$key] = true;
        }

        if ($duplicates === []) {
            $this->line('  <fg=green>✓</> .env has no duplicate keys');

            return 0;
        }

        $this->line('  <fg=red>✗</> .env defines these keys more than once: '.implode(', ', array_keys($duplicates)));
        $this->line('     The FIRST one wins and the rest are ignored silently. Delete the extras.');

        return 1;
    }

    private function checkEnabled(): int
    {
        if (config('fcm.enabled')) {
            $this->line('  <fg=green>✓</> FCM_ENABLED is true');

            return 0;
        }

        $this->line('  <fg=red>✗</> FCM_ENABLED is false — every send is skipped.');
        $this->line('     If you have set it to true in .env, check for a duplicate above,');
        $this->line('     and run `php artisan config:clear` if the config is cached.');

        return 1;
    }

    private function checkProjectId(): int
    {
        $projectId = (string) config('fcm.project_id');

        if ($projectId !== '') {
            $this->line("  <fg=green>✓</> FCM_PROJECT_ID is {$projectId}");

            return 0;
        }

        $this->line('  <fg=red>✗</> FCM_PROJECT_ID is empty.');

        return 1;
    }

    /**
     * The credential file, and whether it is the RIGHT Firebase JSON.
     *
     * @return array<string, mixed>|null
     */
    private function checkCredentials(): ?array
    {
        $source = (string) config('fcm.credentials');

        if ($source === '') {
            $this->line('  <fg=red>✗</> No credentials configured.');

            return null;
        }

        $inline = str_starts_with(trim($source), '{');

        if (! $inline) {
            /*
             * A path starting at the filesystem root is almost always the
             * `${APP_BASE_PATH}` trap: phpdotenv substitutes an undefined
             * variable with an empty string rather than failing, so
             * "${APP_BASE_PATH}/storage/..." becomes "/storage/...".
             */
            if (str_starts_with($source, '/storage/') || str_starts_with($source, '/app/')) {
                $this->line("  <fg=red>✗</> Credentials path looks truncated: {$source}");
                $this->line('     That is what an undefined ${VARIABLE} in .env expands to. Remove');
                $this->line('     FCM_CREDENTIALS entirely and let config/fcm.php default to');
                $this->line('     storage/app/firebase/service-account.json.');

                return null;
            }

            if (! is_readable($source)) {
                $this->line("  <fg=red>✗</> Credentials not readable at {$source}");
                $this->line('     Firebase console -> Project settings -> Service accounts');
                $this->line('     -> Generate new private key.');

                return null;
            }
        }

        $raw = $inline ? $source : (string) file_get_contents($source);
        $decoded = json_decode($raw, true);

        if (! is_array($decoded)) {
            $this->line('  <fg=red>✗</> The credentials file is not valid JSON.');

            return null;
        }

        /*
         * THE ONE THAT ACTUALLY HAPPENED.
         *
         * `google-services.json` and the service account are both Firebase
         * JSON, both are downloaded from the same console, and one of them is
         * called "google services" — so copying the wrong one into place is an
         * easy mistake with no visible consequence until a notification does
         * not arrive. It is identifiable on sight: only the Android config has
         * `project_info`.
         */
        if (isset($decoded['project_info'], $decoded['client'])) {
            $this->line('  <fg=red>✗</> That file is <options=bold>google-services.json</>, not a service account.');
            $this->line('     google-services.json is the ANDROID app config and belongs in');
            $this->line('     fintrack-rn/. The API needs the service account:');
            $this->line('     Firebase console -> Project settings -> Service accounts');
            $this->line('     -> Generate new private key. It is about 2 KB and contains');
            $this->line('     "private_key" and "client_email".');

            return null;
        }

        if (! isset($decoded['client_email'], $decoded['private_key'])) {
            $this->line('  <fg=red>✗</> The credentials JSON has no client_email/private_key.');

            return null;
        }

        $this->line('  <fg=green>✓</> Service account readable ('.(string) $decoded['client_email'].')');

        return $decoded;
    }

    /**
     * @param  array<string, mixed>  $credentials
     */
    private function checkProjectMatch(array $credentials): int
    {
        $configured = (string) config('fcm.project_id');
        $actual = (string) ($credentials['project_id'] ?? '');

        if ($actual === '' || $configured === '' || $actual === $configured) {
            return 0;
        }

        $this->line("  <fg=red>✗</> FCM_PROJECT_ID is {$configured}, but the service account belongs to {$actual}.");
        $this->line('     Every send will 403. They must be the same project.');

        return 1;
    }

    /**
     * The only check that proves anything: ask Google for a token.
     *
     * Everything above is inference from the shape of a file. This is the one
     * that catches a revoked key, a disabled service account, or a clock so far
     * out of step that the JWT is rejected as expired.
     */
    private function checkTokenExchange(): int
    {
        // Through the real client, so this cannot drift from what sends.
        try {
            $failure = app(FcmClient::class)->probeCredentials();
        } catch (Throwable $exception) {
            $this->line('  <fg=red>✗</> Could not reach Google: '.$exception->getMessage());

            return 1;
        }

        if ($failure === null) {
            $this->line('  <fg=green>✓</> Google issued an access token');

            return 0;
        }

        $this->line('  <fg=red>✗</> '.$failure);
        $this->line('     A key deleted in the console still looks perfectly valid on disk.');

        return 1;
    }

    /**
     * Not a failure — just the fact that most often explains the silence.
     */
    private function checkRegisteredDevices(): void
    {
        $live = PushToken::query()->live()->count();
        $dead = PushToken::query()->whereNotNull('failed_at')->count();

        if ($live === 0) {
            $this->line('  <fg=yellow>!</> No devices registered. Nothing can be delivered yet.');
            $this->line('     Web: Settings -> Browser notifications -> Turn on (https or localhost only).');
            $this->line('     Mobile: a development build, not Expo Go.');

            return;
        }

        $this->line("  <fg=green>✓</> {$live} live device token(s)".($dead > 0 ? ", {$dead} marked dead" : ''));
    }
}
