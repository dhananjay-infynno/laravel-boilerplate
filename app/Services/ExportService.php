<?php

declare(strict_types=1);

namespace App\Services;

use App\DataObjects\EntryFilters;
use App\Enums\ExportStatus;
use App\Http\Resources\Category\Resource as CategoryResource;
use App\Models\Export;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Ledger exports — `docs/00-MASTER-PLAN.md` §4.7.
 *
 * ── The rule this file is built around ──────────────────────────────────────
 *
 * NOTHING is ever held in memory in full.
 *
 * A shopkeeper with three years of daily entries has tens of thousands of rows.
 * `Entry::all()` on that is a 512MB fatal on a shared host, and it fails for the
 * biggest, longest-standing — that is, the most valuable — customers first.
 *
 * So every row is streamed: `chunkById` off the database, written straight to a
 * file handle, flushed as it goes. Memory stays flat whether the export is
 * 50 rows or 500,000.
 *
 * ── Why the file is written to disk, not returned inline ────────────────────
 *
 * The request that asks for an export gets a 202 and an id. The work happens on
 * the queue and the user downloads afterwards. An HTTP request that takes two
 * minutes to build a spreadsheet times out at every proxy between here and the
 * phone.
 *
 * ── Format ──────────────────────────────────────────────────────────────────
 *
 * CSV is written natively. XLSX is written as SpreadsheetML 2003 — a plain XML
 * dialect Excel and Google Sheets both open — because it can be streamed a row
 * at a time. PhpSpreadsheet builds the whole workbook in memory first, which is
 * exactly the failure this class exists to avoid.
 */
final readonly class ExportService
{
    /** Downloads expire, so an abandoned export is not a permanent copy of someone's finances. */
    private const TTL_DAYS = 7;

    private const DISK = 'local';

    public function __construct(
        private EntryService $entries,
    ) {}

    /**
     * Record the request. The file is produced later, on the queue.
     *
     * @param  array<string, mixed>  $filters
     */
    public function request(User $user, string $format, array $filters, bool $flushAfter = false): Export
    {
        return Export::create([
            'user_id' => $user->id,
            'type' => ($filters['date_from'] ?? null) !== null ? 'date_range' : 'full',
            'format' => in_array($format, ['csv', 'xlsx'], true) ? $format : 'xlsx',
            'filters' => $filters,
            'status' => ExportStatus::Queued,
            /*
             * The flush INTENT is recorded here, but nothing is deleted until
             * the user confirms separately after the file exists. Deleting as
             * part of the export would destroy the ledger on the strength of a
             * file nobody has checked, or even downloaded.
             */
            'flush_requested' => $flushAfter,
            'expires_at' => CarbonImmutable::now()->addDays(self::TTL_DAYS),
        ]);
    }

    /**
     * Produce the file. Called from the queue.
     */
    public function generate(Export $export): Export
    {
        $export->update(['status' => ExportStatus::Processing]);

        $path = sprintf(
            'exports/%d/%s.%s',
            $export->user_id,
            $export->uuid,
            $export->format,
        );

        $absolute = Storage::disk(self::DISK)->path($path);
        @mkdir(dirname($absolute), 0775, true);

        $handle = fopen($absolute, 'wb');

        if ($handle === false) {
            throw new RuntimeException("Could not open {$absolute} for writing.");
        }

        try {
            $rows = $export->format === 'csv'
                ? $this->writeCsv($handle, $export)
                : $this->writeSpreadsheet($handle, $export);

            fclose($handle);

            $export->update([
                'status' => ExportStatus::Completed,
                'file_path' => $path,
                'file_size' => filesize($absolute) ?: null,
                // Lets the client verify the download arrived intact, and gives
                // support something to compare against a disputed file.
                'file_hash' => hash_file('sha256', $absolute),
                'row_count' => $rows,
                'error' => null,
            ]);

            return $export->refresh();
        } catch (Throwable $e) {
            if (is_resource($handle)) {
                fclose($handle);
            }

            // A half-written file must never be downloadable — it would look
            // like a complete export with rows silently missing.
            @unlink($absolute);

            $export->update([
                'status' => ExportStatus::Failed,
                'error' => mb_substr($e->getMessage(), 0, 1000),
            ]);

            throw $e;
        }
    }

    /**
     * @param  resource  $handle
     */
    private function writeCsv($handle, Export $export): int
    {
        // BOM, so Excel on Windows opens UTF-8 correctly instead of mangling
        // every rupee sign and every non-Latin name in the file.
        fwrite($handle, "\xEF\xBB\xBF");

        fputcsv($handle, $this->headings());

        $count = 0;

        foreach ($this->stream($export) as $row) {
            fputcsv($handle, $row);
            $count++;
        }

        return $count;
    }

    /**
     * SpreadsheetML 2003 — streamable XML that Excel and Sheets both open.
     *
     * @param  resource  $handle
     */
    private function writeSpreadsheet($handle, Export $export): int
    {
        fwrite($handle, <<<'XML'
            <?xml version="1.0" encoding="UTF-8"?>
            <?mso-application progid="Excel.Sheet"?>
            <Workbook xmlns="urn:schemas-microsoft-com:office:spreadsheet"
             xmlns:o="urn:schemas-microsoft-com:office:office"
             xmlns:x="urn:schemas-microsoft-com:office:excel"
             xmlns:ss="urn:schemas-microsoft-com:office:spreadsheet">
            <Styles>
             <Style ss:ID="hdr"><Font ss:Bold="1"/><Interior ss:Color="#EEEEEE" ss:Pattern="Solid"/></Style>
             <Style ss:ID="money"><NumberFormat ss:Format="#,##0.00"/></Style>
            </Styles>
            <Worksheet ss:Name="Entries"><Table>

            XML);

        fwrite($handle, '<Row ss:StyleID="hdr">');
        foreach ($this->headings() as $heading) {
            fwrite($handle, '<Cell><Data ss:Type="String">'.$this->escape($heading).'</Data></Cell>');
        }
        fwrite($handle, "</Row>\n");

        $count = 0;

        foreach ($this->stream($export) as $row) {
            fwrite($handle, '<Row>');

            foreach ($row as $index => $value) {
                /*
                 * Money goes out as a NUMBER so the spreadsheet can total it —
                 * an accountant who cannot sum the amount column will simply
                 * re-type the whole file. The string form is preserved
                 * everywhere else in this codebase; this is the one boundary
                 * where a numeric cell is the correct output.
                 */
                $isMoney = in_array($index, [6, 7, 8], true) && $value !== '';

                if ($isMoney) {
                    fwrite($handle, '<Cell ss:StyleID="money"><Data ss:Type="Number">'.$this->escape((string) $value).'</Data></Cell>');
                } else {
                    fwrite($handle, '<Cell><Data ss:Type="String">'.$this->escape((string) $value).'</Data></Cell>');
                }
            }

            fwrite($handle, "</Row>\n");
            $count++;
        }

        fwrite($handle, "</Table></Worksheet></Workbook>\n");

        return $count;
    }

    /**
     * Stream the rows, 500 at a time.
     *
     * ── Two bugs lived here, and both produced a short file, not an error ────
     *
     * 1. `lazyById(500, 'entries.id')`.
     *    `lazyById($size, $column, $alias)` defaults `$alias` to `$column`. It
     *    puts `$column` in the WHERE but reads the cursor back off the model
     *    with `$model->{$alias}` — and `$entry->{'entries.id'}` is not an
     *    attribute. It resolved to null, the next chunk asked for
     *    `entries.id > null`, matched nothing, and the export stopped at 500
     *    rows. Under `preventAccessingMissingAttributes` it threw instead and
     *    the job failed, which is how this surfaced as "export is not working".
     *
     * 2. Even spelled correctly, id-chunking was wrong for THIS query.
     *    `exportQuery` orders by `entry_date` first. `lazyById` keeps that
     *    order and appends `id > $lastId`, where `$lastId` is the id of the
     *    last row BY DATE — not the largest id in the chunk. Any row with a
     *    smaller id and a later date is then permanently skipped. Backdated
     *    entries are exactly that case, and a silently missing row in an export
     *    the user takes before flushing is data loss.
     *
     * So: cursor pagination over `(entry_date, id)`, the composite the query is
     * actually ordered by. Correct under concurrent writes, keeps the ledger in
     * date order, and holds one page in memory at a time.
     *
     * NOT `->cursor()`: PDO buffers MySQL results by default, so a lazy
     * generator over a million-row ledger still loads the whole set into PHP
     * memory and the worker dies.
     *
     * @return \Generator<int, array<int, string>>
     */
    private function stream(Export $export): \Generator
    {
        $filters = new EntryFilters(
            accountUuid: data_get($export->filters, 'account_uuid'),
            dateFrom: data_get($export->filters, 'date_from'),
            dateTo: data_get($export->filters, 'date_to'),
        );

        $query = $this->entries
            ->exportQuery((int) $export->user_id, $filters)
            ->with([
                'fromAccount:id,name,account_number',
                'toAccount:id,name,account_number',
                'balances',
                // withTrashed: a deleted party or category still names old rows.
                'party' => fn ($q) => $q->withTrashed()->select('id', 'name'),
                'category' => fn ($q) => $q->withTrashed()->select('id', 'name', 'is_system'),
            ]);

        $cursor = null;

        do {
            $page = (clone $query)->cursorPaginate(500, ['*'], 'cursor', $cursor);

            foreach ($page->items() as $entry) {
                /** @var \App\Models\EntryBalance|null $leg */
                $leg = $entry->balances->first();

                yield [
                    (string) $entry->sr_no,
                    (string) $entry->entry_date?->format('Y-m-d'),
                    (string) $entry->type?->value,
                    (string) ($entry->fromAccount->name ?? ''),
                    (string) ($entry->toAccount->name ?? ''),
                    (string) ($entry->remarks ?? ''),
                    (string) $entry->amount,
                    (string) ($leg->opening_balance ?? ''),
                    (string) ($leg->closing_balance ?? ''),
                    (string) ($entry->reference_no ?? ''),
                    (string) ($entry->status?->value ?? ''),
                    // Appended, not inserted: the money columns stay at 6–8,
                    // which is what writeSpreadsheet() formats as numbers.
                    (string) ($entry->party->name ?? ''),
                    $entry->category !== null ? CategoryResource::displayName($entry->category) : '',
                ];
            }

            $cursor = $page->nextCursor();
        } while ($cursor !== null);
    }

    /** @return array<int, string> */
    private function headings(): array
    {
        return [
            'Sr No', 'Date', 'Type', 'From Account', 'To Account', 'Remarks',
            'Amount', 'Opening Balance', 'Closing Balance', 'Reference', 'Status',
            'Party', 'Category',
        ];
    }

    /**
     * Escape for XML.
     *
     * Also strips control characters. A stray 0x0B from a pasted remark makes
     * the whole workbook unopenable, and the user has no way to know why.
     */
    private function escape(string $value): string
    {
        $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $value) ?? $value;

        return htmlspecialchars($clean, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    /** Marks expired exports and deletes their files. Called from the scheduler. */
    public function purgeExpired(): int
    {
        $purged = 0;

        Export::query()
            ->whereIn('status', [ExportStatus::Completed, ExportStatus::Failed])
            ->where('expires_at', '<', now())
            ->chunkById(100, function ($exports) use (&$purged): void {
                foreach ($exports as $export) {
                    if ($export->file_path !== null) {
                        Storage::disk(self::DISK)->delete($export->file_path);
                    }

                    $export->update([
                        'status' => ExportStatus::Expired,
                        'file_path' => null,
                    ]);

                    $purged++;
                }
            });

        return $purged;
    }
}
