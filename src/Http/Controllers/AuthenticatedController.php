<?php

declare(strict_types=1);

namespace Magna\MessageLite\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Magna\Users\User;
use Symfony\Component\HttpFoundation\Response;

/** The signed-in user, or a 401. */
abstract class AuthenticatedController extends Controller
{
    protected function user(Request $request): User
    {
        $user = $request->user();

        abort_unless($user instanceof User, Response::HTTP_UNAUTHORIZED);

        return $user;
    }
}
