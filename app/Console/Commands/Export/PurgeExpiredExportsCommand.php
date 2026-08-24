<?php

declare(strict_types=1);

namespace App\Console\Commands\Export;

use App\Services\ExportService;
use Illuminate\Console\Command;

/**
 * Deletes expired export files.
 *
 * An abandoned export is a permanent, downloadable copy of somebody's complete
 * financial history sitting on disk. Keeping it forever is a data-retention
 * problem, a storage cost, and a much larger blast radius if the server is ever
 * compromised.
 *
 * The `exports` row survives with status `expired` — the user should be able to
 * see that they made an export in March even when the file is long gone.
 */
final class PurgeExpiredExportsCommand extends Command
{
    protected $signature = 'exports:purge-expired';

    protected $description = 'Delete expired export files and mark their records expired';

    public function handle(ExportService $exports): int
    {
        $purged = $exports->purgeExpired();

        $this->info("Purged {$purged} expired export(s).");

        return self::SUCCESS;
    }
}
