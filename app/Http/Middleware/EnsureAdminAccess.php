<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\MoonshineUser;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureAdminAccess
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        abort_unless($user instanceof MoonshineUser && $user->canAccessAdmin(), 403);

        return $next($request);
    }
}
