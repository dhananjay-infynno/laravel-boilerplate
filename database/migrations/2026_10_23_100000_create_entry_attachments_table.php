<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Receipt attachments — a photo or PDF of the bill, on an entry.
 *
 * Files live on the PRIVATE `local` disk, never `public`: a receipt carries
 * names, amounts and sometimes a GST number of the customer's own customers.
 * They are served only through short-lived signed URLs.
 *
 * Its own table rather than the boilerplate's Mediable pivot so ownership is a
 * plain `user_id` column the queries can check, not a polymorphic join.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('entry_attachments', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid');
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // Cascade: a flush hard-deletes entries, and their receipts go with them.
            $table->foreignId('entry_id')->constrained('entries')->cascadeOnDelete();

            $table->string('disk', 20)->default('local');
            $table->string('path', 255);
            $table->string('original_name', 190);
            $table->string('mime', 100);
            $table->unsignedInteger('size_bytes');

            $table->timestamps();

            $table->unique('uuid', 'uk_entry_attachments_uuid');
            $table->index(['entry_id', 'id'], 'idx_entry_attachments_entry');
            $table->index('user_id', 'idx_entry_attachments_user');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('entry_attachments');
    }
};
