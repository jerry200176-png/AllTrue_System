<?php

namespace App\Http\Middleware;

use App\Services\Mcp\McpOAuth;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RequireMcpEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        return McpOAuth::enabled()
            ? $next($request)
            : response()->json(['message' => 'Not found'], 404);
    }
}
