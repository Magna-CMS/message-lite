<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Message kinds, metadata, sender-less (system) messages, and a context id
     * wide enough for a host's own keys.
     *
     * `kind` and `metadata` are the host's: this plugin stores and relays them.
     * A null kind is a plain text message. `sender_user_id` becomes nullable so
     * a host can post as the system; the foreign key stays for real senders.
     * `context_id` was a 26-character ULID column, which silently truncated (or
     * refused, in strict mode) any host key longer than that.
     */
    public function up(): void
    {
        Schema::table('message_lite_messages', function (Blueprint $table): void {
            $table->string('kind', 32)->nullable();
            $table->json('metadata')->nullable();
            $table->foreignUlid('sender_user_id')->nullable()->change();
        });

        Schema::table('message_lite_conversations', function (Blueprint $table): void {
            $table->string('context_id', 64)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('message_lite_messages', function (Blueprint $table): void {
            $table->dropColumn(['kind', 'metadata']);
        });
    }
};
