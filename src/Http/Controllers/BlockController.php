<?php

declare(strict_types=1);

namespace Magna\MessageLite\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Magna\MessageLite\Models\Block;
use Magna\MessageLite\Services\BlockService;
use Symfony\Component\HttpFoundation\Response;

/**
 * Your own block list, and nobody else's.
 */
final class BlockController extends AuthenticatedController
{
    public function __construct(private readonly BlockService $blocks) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $this->blocks->listFor($this->user($request))
                ->map(fn (Block $block): array => $this->present($block))
                ->all(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['user_id' => ['required', 'string']]);

        $block = $this->blocks->block($this->user($request), $data['user_id']);

        return response()->json(['data' => $this->present($block->load('blocked:id,name'))], Response::HTTP_CREATED);
    }

    /** Idempotent: unblocking somebody you had not blocked is not an error. */
    public function destroy(Request $request, string $blockedUserId): JsonResponse
    {
        $this->blocks->unblock($this->user($request), $blockedUserId);

        return response()->json(['message' => 'Unblocked.']);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(Block $block): array
    {
        return [
            'user_id' => $block->blocked_user_id,
            'name' => $block->blocked?->name,
            'blocked_at' => $block->created_at?->toIso8601String(),
        ];
    }
}
