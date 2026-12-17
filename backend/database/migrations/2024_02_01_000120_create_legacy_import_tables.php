<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bringing agents, customers, bookings, payments and wallet history over
 * from the old portal (legacy:import). Every row the importer creates is
 * recorded in legacy_import_map against the old system's id, so a re-run
 * skips what is already there (idempotent), a later run picks up only what
 * is new (final sync at cut-over), and a batch can be undone on demo.
 *
 * bookings.imported_from marks a booking that was made on the old portal:
 * automated jobs (reminders, review mails, loyalty points, auto-ticketing,
 * payment alerts) and money actions (self-cancel refunds, new GST invoice
 * numbers) leave those bookings alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('legacy_import_batches')) {
            Schema::create('legacy_import_batches', function (Blueprint $table) {
                $table->id();
                $table->string('source', 30);
                $table->string('label', 191)->nullable();
                $table->string('status', 20)->default('running'); // running | done | failed | rolled_back
                $table->json('summary')->nullable();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('finished_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('legacy_import_map')) {
            Schema::create('legacy_import_map', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('batch_id')->index();
                $table->string('source', 30);
                // tenant | user | booking | payment | ledger | wallet | activity
                $table->string('entity', 20);
                $table->string('legacy_id', 100);
                $table->unsignedBigInteger('new_id');
                $table->char('checksum', 40)->nullable();
                // false = the old record was matched to a row that already
                // existed here (e.g. a customer who had signed up on the new
                // site); a rollback never deletes those.
                $table->boolean('created_new')->default(true);
                $table->timestamps();
                $table->unique(['source', 'entity', 'legacy_id'], 'legacy_map_unique');
                $table->index(['entity', 'new_id'], 'legacy_map_new');
            });
        }

        if (! Schema::hasColumn('bookings', 'imported_from')) {
            Schema::table('bookings', function (Blueprint $table) {
                $table->string('imported_from', 30)->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('bookings', 'imported_from')) {
            Schema::table('bookings', function (Blueprint $table) {
                $table->dropIndex(['imported_from']);
                $table->dropColumn('imported_from');
            });
        }
        Schema::dropIfExists('legacy_import_map');
        Schema::dropIfExists('legacy_import_batches');
    }
};
