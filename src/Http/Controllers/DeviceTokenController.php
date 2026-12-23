<?php

declare(strict_types=1);

namespace Magna\MessageLite\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Magna\MessageLite\Models\DeviceToken;
use Magna\MessageLite\Push\DeviceTokenRegistry;
use Symfony\Component\HttpFoundation\Response;

/**
 * A handset telling the server where to reach it, and later saying not to.
 */
final class DeviceTokenController extends AuthenticatedController
{
    public function __construct(private readonly DeviceTokenRegistry $registry) {}

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:255'],
            'platform' => ['required', Rule::in(DeviceToken::PLATFORMS)],
        ]);

        $row = $this->registry->register($this->user($request), $data['platform'], $data['token']);

        return response()->json(
            ['data' => ['platform' => $row->platform, 'last_seen_at' => $row->last_seen_at?->toIso8601String()]],
            Response::HTTP_CREATED,
        );
    }

    /** Idempotent, and only ever your own: another person's token is simply not found. */
    public function destroy(Request $request): JsonResponse
    {
        $data = $request->validate(['token' => ['required', 'string', 'max:255']]);

        $this->registry->revoke($this->user($request), $data['token']);

        return response()->json(['message' => 'Device removed.']);
    }
}
