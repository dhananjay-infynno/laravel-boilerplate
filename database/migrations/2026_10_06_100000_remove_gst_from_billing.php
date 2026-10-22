<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The business is not GST-registered, so GST is gone — not switched off.
 *
 * An unregistered business may not issue a tax invoice or show tax on one, so
 * every GST field was either empty or actively wrong:
 *
 *   users.gstin, users.state_code   only ever existed to pick CGST+SGST vs IGST
 *   invoices.tax_amount             an 18% "tax" backed out of a price that
 *                                   carried no tax at all
 *   invoices.pdf_path               never written — invoices are rendered from
 *                                   the row on demand now (see InvoiceController)
 *
 * Existing invoices are rewritten so that `amount` equals what was actually
 * paid, and the GST keys are stripped from their billing snapshots. These were
 * all issued in test mode without a GSTIN, so none of them was ever a valid tax
 * document to begin with.
 */
return new class extends Migration
{
    /** Snapshot keys that only ever described GST. */
    private const GST_KEYS = [
        'customer_gstin',
        'customer_state_code',
        'supplier_gstin',
        'supplier_state_code',
        'sac_code',
        'gst_rate',
        'place_of_supply',
        'tax_breakup',
    ];

    public function up(): void
    {
        // The total is what the customer paid; with no tax it is the amount.
        DB::table('invoices')->update(['amount' => DB::raw('total_amount')]);

        DB::table('invoices')
            ->whereNotNull('billing_details')
            ->orderBy('id')
            ->chunkById(500, function ($rows): void {
                foreach ($rows as $row) {
                    $details = json_decode((string) $row->billing_details, true);

                    if (! is_array($details)) {
                        continue;
                    }

                    $clean = array_diff_key($details, array_flip(self::GST_KEYS));

                    if ($clean !== $details) {
                        DB::table('invoices')->where('id', $row->id)->update([
                            'billing_details' => json_encode($clean, JSON_UNESCAPED_UNICODE),
                        ]);
                    }
                }
            });

        Schema::table('invoices', function (Blueprint $table): void {
            $table->dropColumn(['tax_amount', 'pdf_path']);
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['state_code', 'gstin']);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->char('state_code', 2)->nullable()->after('billing_postal_code');
            $table->string('gstin', 15)->nullable()->after('state_code');
        });

        Schema::table('invoices', function (Blueprint $table): void {
            $table->decimal('tax_amount', 12, 2)->default(0)->after('amount');
            $table->string('pdf_path', 255)->nullable()->after('paid_at');
        });
    }
};
