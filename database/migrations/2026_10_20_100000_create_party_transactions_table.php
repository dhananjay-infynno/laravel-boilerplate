<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The party ledger — "who owes me".
 *
 * ── Why a table of its own, and not just `entries.party_id` ──────────────────
 *
 * The heart of this feature is udhaar: goods sold on credit. No cash moves, so
 * there is no entry to hang it on — and the cashbook must not invent one, or
 * the cash box would show money that is not in it. So a party's balance is its
 * own small ledger:
 *
 *   gave  (+)  you gave them money or goods — they owe you more
 *   got   (−)  you got money or goods from them — they owe you less
 *
 * A cash entry linked to a party writes ONE row here as well (`entry_id` set):
 * money out to them is `gave`, money in from them is `got`. Rows written
 * without an entry are the non-cash ones. Either way the party's balance is
 * read from this table alone, so there is one source of truth for it.
 *
 * `parties.current_balance` is a cache of opening + Σ rows, maintained under a
 * row lock in the same transaction as each write — the same discipline as
 * `accounts.current_balance`.
 *
 * ── `parties.currency_code` ──────────────────────────────────────────────────
 *
 * A party's balance is one number in one currency. Linking a USD cash entry to
 * a party kept in INR would add dollars to rupees, so entries are only
 * linkable when the account's currency matches the party's.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('parties', function (Blueprint $table) {
            $table->char('currency_code', 3)->default('INR')->after('type');
        });

        Schema::create('party_transactions', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid');
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('party_id')->constrained('parties')->restrictOnDelete();

            /*
             * Set when the row mirrors a cash entry. NULL ON DELETE so a flush,
             * which hard-deletes the cash history, leaves the dues standing —
             * clearing the cashbook does not mean the customer stopped owing.
             */
            $table->foreignId('entry_id')->nullable()->constrained('entries')->nullOnDelete();

            $table->string('direction', 4)->comment('gave | got — see App\\Enums\\PartyTransactionDirection');
            $table->decimal('amount', 18, 4);
            $table->date('txn_date');
            $table->string('remarks', 500)->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('deleted_by')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamps();
            $table->softDeletes();

            $table->unique('uuid', 'uk_party_txn_uuid');
            // One mirror row per entry, at most.
            $table->unique('entry_id', 'uk_party_txn_entry');
            // The statement: one party, in date order.
            $table->index(['party_id', 'deleted_at', 'txn_date', 'id'], 'idx_party_txn_statement');
            $table->index(['user_id', 'deleted_at'], 'idx_party_txn_user');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('party_transactions');

        Schema::table('parties', function (Blueprint $table) {
            $table->dropColumn('currency_code');
        });
    }
};
