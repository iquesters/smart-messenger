<?php

namespace Iquesters\SmartMessenger\Tests\Concerns;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The messaging tables, built directly rather than through the package
 * migrations.
 *
 * WHY THIS EXISTS, and it is not a preference.
 *
 * `database/migrations` cannot run in order on `main`:
 *
 *   2025_02_04_000006_add_integration_id_to_messages_table.php
 *   2025_12_11_000002_create_messages_table.php
 *
 * Laravel runs migrations in filename order, and February 2025 sorts before
 * December 2025, so the ALTER runs before the CREATE and every test that
 * calls `loadMigrationsFrom` dies with
 *
 *   SQLSTATE[HY000]: no such table: messages
 *   (SQL: alter table "messages" add column "integration_id" integer)
 *
 * That is 36 pre-existing errors across 91 tests on `main`, and it is not
 * fixed here: renaming a published package's migration makes Laravel re-run
 * it on every installation that has already applied it, because the
 * `migrations` table records the filename. Fixing it safely needs a separate,
 * idempotent migration, which is its own change with its own review.
 *
 * So a new test builds the schema it needs. These definitions mirror the
 * package migrations' columns; where they differ from production, the
 * production schema is the authority and this trait is wrong.
 */
trait CreatesMessagingTables
{
    protected function createMessagingTables(): void
    {
        if (!Schema::hasTable('channel_providers')) {
            Schema::create('channel_providers', function (Blueprint $table) {
                $table->id();
                $table->string('uid')->unique();
                $table->string('name');
                $table->string('small_name');
                $table->string('nature')->nullable();
                $table->string('status')->default('active');
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('channels')) {
            Schema::create('channels', function (Blueprint $table) {
                $table->id();
                $table->string('uid')->unique();
                $table->unsignedBigInteger('user_id')->nullable();
                $table->unsignedBigInteger('channel_provider_id');
                $table->string('name')->nullable();
                $table->string('status')->default('active');
                $table->boolean('is_default')->default(false);
                $table->unsignedBigInteger('created_by')->default(0);
                $table->unsignedBigInteger('updated_by')->default(0);
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('channel_metas')) {
            Schema::create('channel_metas', function (Blueprint $table) {
                $table->id();
                $table->string('uid')->nullable();
                $table->unsignedBigInteger('ref_parent');
                $table->string('meta_key');
                $table->longText('meta_value')->nullable();
                $table->string('status')->default('active');
                $table->unsignedBigInteger('created_by')->default(0);
                $table->unsignedBigInteger('updated_by')->default(0);
                $table->timestamps();
                // Deliberately NOT unique on (ref_parent, meta_key): the live
                // schema has no such constraint, which is exactly why the
                // ownership marker is read with a count rather than ->first().
                $table->index(['ref_parent', 'meta_key']);
            });
        }

        if (!Schema::hasTable('messages')) {
            Schema::create('messages', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('channel_id');
                $table->unsignedBigInteger('integration_id')->nullable();
                $table->string('message_id')->unique();
                $table->string('from');
                $table->string('to');
                $table->string('sender_name')->nullable();
                $table->string('message_type');
                $table->text('content');
                $table->dateTime('timestamp');
                $table->string('status')->default('received');
                $table->json('raw_payload')->nullable();
                $table->json('raw_response')->nullable();
                $table->unsignedBigInteger('created_by')->default(0);
                $table->unsignedBigInteger('updated_by')->default(0);
                $table->timestamps();
                $table->index(['channel_id', 'from']);
            });
        }

        if (!Schema::hasTable('message_metas')) {
            Schema::create('message_metas', function (Blueprint $table) {
                $table->id();
                $table->string('uid')->nullable();
                $table->unsignedBigInteger('ref_parent');
                $table->string('meta_key');
                $table->longText('meta_value')->nullable();
                $table->string('status')->default('active');
                $table->unsignedBigInteger('created_by')->default(0);
                $table->unsignedBigInteger('updated_by')->default(0);
                $table->timestamps();
                $table->index(['ref_parent', 'meta_key']);
            });
        }

        if (!Schema::hasTable('completed_jobs')) {
            // `Iquesters\Foundation\Jobs\BaseJob` records every completed job
            // here, so ANY job dispatched in a test needs it. Owned by
            // iquesters/foundation; mirrored because this test does not load
            // that package's migrations.
            Schema::create('completed_jobs', function (Blueprint $table) {
                $table->id();
                $table->string('uuid')->unique();
                $table->text('connection');
                $table->text('queue');
                $table->longText('payload');
                $table->longText('response');
                $table->timestamp('queued_at')->nullable();
                $table->timestamp('available_at')->nullable();
                $table->timestamp('reserved_at')->nullable();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('completed_at')->nullable();
            });
        }

        if (!Schema::hasTable('contacts')) {
            Schema::create('contacts', function (Blueprint $table) {
                $table->id();
                $table->string('uid')->unique();
                $table->string('name');
                $table->string('identifier');
                $table->string('status')->default('active');
                $table->unsignedBigInteger('created_by')->default(0);
                $table->unsignedBigInteger('updated_by')->default(0);
                $table->timestamps();
            });
        }
    }
}
