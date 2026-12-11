<?php

use App\Http\Controllers\McpOAuthController;
use App\Http\Middleware\McpGate;
use App\Mcp\Servers\AllTrueServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;

// #6223 AI connector, loaded before the SPA catch-all. 404 while MCP_ENABLED is off. No session: stateless form + bearer token (McpGate).
Route::get('/.well-known/oauth-protected-resource', [McpOAuthController::class, 'protectedResource']);
Route::get('/.well-known/oauth-protected-resource/{path}', [McpOAuthController::class, 'protectedResource'])
    ->where('path', '.*')->name('mcp.oauth.protected-resource.nested');
Route::get('/.well-known/oauth-authorization-server', [McpOAuthController::class, 'authorizationServer']);
Route::get('/.well-known/oauth-authorization-server/{path}', [McpOAuthController::class, 'authorizationServer'])->where('path', '.*');
Route::post('/oauth/register', [McpOAuthController::class, 'register'])->middleware('throttle:10,1');
Route::match(['get', 'post'], '/oauth/authorize', [McpOAuthController::class, 'authorizePage'])->middleware('throttle:30,1');
Route::post('/oauth/token', [McpOAuthController::class, 'token'])->middleware('throttle:60,1');

Mcp::web('/mcp', AllTrueServer::class)->middleware([McpGate::class, 'throttle:120,1']);
// Registered after the package's own GET/DELETE routes on purpose: a later route with the same method and URI replaces the earlier one,
// so the flag also hides their 405 answers while MCP_ENABLED is off.
Route::match(['get', 'delete'], '/mcp', [McpOAuthController::class, 'mcpOtherMethods']);
