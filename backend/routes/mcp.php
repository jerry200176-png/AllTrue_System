<?php

use App\Http\Controllers\McpOAuthController;
use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\McpGate;
use App\Http\Middleware\RequireMcpEnabled;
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

// Apply the runtime flag to every method the package registers, including its 405 responses.
Route::middleware(RequireMcpEnabled::class)->group(static function () {
    Mcp::web('/mcp', AllTrueServer::class)->middleware([AssignRequestId::class.':server', McpGate::class, 'throttle:120,1']);
});
