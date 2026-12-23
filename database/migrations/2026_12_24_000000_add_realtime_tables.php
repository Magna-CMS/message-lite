<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Blocks, device tokens and message reports.
     *
     * A block is one direction: `blocker` refuses `blocked`. The pair is unique
     * so blocking twice is a no-op rather than two rows to unwind.
     *
     * A device token is unique on its own — a handset that signs into a second
     * account is the same token moving to a new owner, never two rows.
     * `failure_count` and `stale_at` are what let delivery stop wasting calls on
     * a token the push service no longer recognises.
     */
    public function up(): void
    {
        Schema::create('message_lite_blocks', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('blocker_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUlid('blocked_user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['blocker_user_id', 'blocked_user_id'], 'message_lite_blocks_pair_unique');
            $table->index('blocked_user_id');
        });

        Schema::create('message_lite_device_tokens', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('platform', 16);
            $table->string('token', 255)->unique();
            $table->timestamp('last_seen_at')->nullable();
            $table->unsignedSmallInteger('failure_count')->default(0);
            $table->timestamp('stale_at')->nullable();
            $table->timestamps();

            $table->index('user_id');
        });

        Schema::table('message_lite_messages', function (Blueprint $table): void {
            $table->timestamp('reported_at')->nullable();
            $table->ulid('reported_by_user_id')->nullable();
            $table->string('report_reason', 500)->nullable();

            $table->index('reported_at');
        });
    }

    public function down(): void
    {
        Schema::table('message_lite_messages', function (Blueprint $table): void {
            $table->dropIndex(['reported_at']);
            $table->dropColumn(['reported_at', 'reported_by_user_id', 'report_reason']);
        });

        Schema::dropIfExists('message_lite_device_tokens');
        Schema::dropIfExists('message_lite_blocks');
    }
};
