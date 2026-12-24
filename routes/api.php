<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Magna\MessageLite\Http\Controllers\BlockController;
use Magna\MessageLite\Http\Controllers\ConversationController;
use Magna\MessageLite\Http\Controllers\DeviceTokenController;
use Magna\MessageLite\Http\Controllers\MessageController;
use Magna\MessageLite\Http\Controllers\PresenceController;
use Magna\MessageLite\Http\Controllers\RealtimeController;
use Magna\MessageLite\Http\Controllers\ReportController;
use Magna\MessageLite\Http\Middleware\AllowConfiguredOrigins;

/*
|--------------------------------------------------------------------------
| Message Lite
|--------------------------------------------------------------------------
| Core mounts this at /api/v1/message-lite with the 'api' middleware group, so
| the paths here are relative and the plugin must not mount it again.
|
| There is deliberately no route that opens a conversation. Threads are opened
| by the host in response to something happening — see ConversationService.
| An endpoint taking two user ids and returning a thread would be a way for
| anybody to write to anybody.
*/

// CORS wraps everything, preflight included. Inert unless
// `message-lite.cors_origins` lists the caller's origin.
Route::middleware(AllowConfiguredOrigins::class)->group(function (): void {
    Route::options('/{path}', fn () => response()->noContent())->where('path', '.*');
});

Route::middleware([AllowConfiguredOrigins::class, 'magna.api:management'])->name('message-lite.')->group(function (): void {
    Route::get('/conversations', [ConversationController::class, 'index'])->name('conversations.index');

    // Before the wildcard, or "unread" is read as a conversation id.
    Route::get('/conversations/unread', [ConversationController::class, 'unread'])->name('unread');

    Route::get('/conversations/{conversation}', [ConversationController::class, 'show'])
        ->name('conversations.show');
    Route::patch('/conversations/{conversation}', [ConversationController::class, 'update'])
        ->name('conversations.update');
    Route::post('/presence', [PresenceController::class, 'heartbeat'])->name('presence.heartbeat');
    Route::get('/conversations/{conversation}/presence', [PresenceController::class, 'show'])
        ->name('presence.show');
    Route::post('/conversations/{conversation}/read', [ConversationController::class, 'markRead'])
        ->name('conversations.read');
    Route::post('/conversations/{conversation}/muted', [ConversationController::class, 'setMuted'])
        ->name('conversations.muted');

    Route::get('/conversations/{conversation}/messages', [MessageController::class, 'index'])
        ->name('messages.index');

    // Rate-limited on its own: this is the one endpoint here that creates rows,
    // and a runaway client should not be able to fill a thread.
    Route::post('/conversations/{conversation}/messages', [MessageController::class, 'store'])
        ->middleware('throttle:30,1')
        ->name('messages.store');

    // The only path to an attachment's bytes. Authorised on the thread, and
    // streamed — the disk has no public URL, so there is nothing to link to.
    Route::get(
        '/conversations/{conversation}/messages/{message}/attachments/{attachment}',
        [MessageController::class, 'download'],
    )->name('attachments.download');

    Route::patch('/conversations/{conversation}/messages/{message}', [MessageController::class, 'update'])
        ->name('messages.update');
    Route::delete('/conversations/{conversation}/messages/{message}', [MessageController::class, 'destroy'])
        ->name('messages.destroy');

    Route::post('/conversations/{conversation}/typing', [RealtimeController::class, 'typing'])
        ->middleware('throttle:60,1')
        ->name('typing');
    Route::post('/conversations/{conversation}/messages/{message}/report', [ReportController::class, 'store'])
        ->middleware('throttle:20,1')
        ->name('messages.report');

    // Echo's authEndpoint — see the README for the client configuration.
    Route::post('/broadcasting/auth', [RealtimeController::class, 'authorizeChannel'])->name('broadcasting.auth');

    Route::get('/blocks', [BlockController::class, 'index'])->name('blocks.index');
    Route::post('/blocks', [BlockController::class, 'store'])->name('blocks.store');
    Route::delete('/blocks/{blockedUserId}', [BlockController::class, 'destroy'])->name('blocks.destroy');

    Route::post('/device-tokens', [DeviceTokenController::class, 'store'])->name('device-tokens.store');
    Route::delete('/device-tokens', [DeviceTokenController::class, 'destroy'])->name('device-tokens.destroy');

    // The moderation queue; gated on message-lite.threads.oversee.
    Route::get('/reports', [ReportController::class, 'index'])->name('reports.index');
});
