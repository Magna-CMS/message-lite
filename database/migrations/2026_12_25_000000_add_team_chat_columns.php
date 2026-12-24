<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Channel-style metadata, thread replies, mentions and idempotent posting.
     *
     * Every column is nullable or defaulted, so existing rows and existing
     * clients are untouched. `kind` is the host's free word ("channel",
     * "direct"); this plugin only stores it. `thread_root_id` is a *thread*
     * (replies grouped under one message), distinct from `reply_to_id`, which
     * is a quote. `client_id` is a client-chosen key that makes a retried post
     * return the original instead of a duplicate.
     */
    public function up(): void
    {
        Schema::table('message_lite_conversations', function (Blueprint $table): void {
            $table->string('kind', 32)->nullable();
            $table->string('name', 100)->nullable();
            $table->string('topic', 255)->nullable();

            $table->index(['context_type', 'context_id', 'name'], 'message_lite_conv_context_name');
        });

        Schema::table('message_lite_messages', function (Blueprint $table): void {
            $table->ulid('thread_root_id')->nullable();
            $table->unsignedInteger('reply_count')->default(0);
            $table->timestamp('last_reply_at')->nullable();
            $table->string('client_id', 64)->nullable();

            $table->index(['conversation_id', 'thread_root_id']);
            $table->unique(['conversation_id', 'sender_user_id', 'client_id'], 'message_lite_messages_client_unique');
        });

        Schema::create('message_lite_mentions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('message_id')->constrained('message_lite_messages')->cascadeOnDelete();
            $table->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['message_id', 'user_id']);
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('message_lite_mentions');

        Schema::table('message_lite_messages', function (Blueprint $table): void {
            $table->dropUnique('message_lite_messages_client_unique');
            $table->dropIndex(['conversation_id', 'thread_root_id']);
            $table->dropColumn(['thread_root_id', 'reply_count', 'last_reply_at', 'client_id']);
        });

        Schema::table('message_lite_conversations', function (Blueprint $table): void {
            $table->dropIndex('message_lite_conv_context_name');
            $table->dropColumn(['kind', 'name', 'topic']);
        });
    }
};
