<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AuditMcpController;
use App\Http\Controllers\AuditMcpOAuthController;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;

Route::get('/', function () {
    return view('welcome');
});

Route::get('/shopify/app/{registration}', [\App\Shopify\Http\MerchantController::class, 'shell']);

Route::get('/.well-known/oauth-protected-resource', [AuditMcpOAuthController::class, 'protectedResource']);
Route::get('/.well-known/oauth-protected-resource/mcp', [AuditMcpOAuthController::class, 'protectedResource']);
Route::get('/.well-known/oauth-authorization-server', [AuditMcpOAuthController::class, 'metadata']);
Route::match(['get', 'post', 'delete'], '/mcp', AuditMcpController::class)->withoutMiddleware([ValidateCsrfToken::class])->middleware('throttle:60,1');
Route::get('/mcp/oauth/authorize', [AuditMcpOAuthController::class, 'authorizeRequest'])->middleware('throttle:20,1');
Route::get('/mcp/oauth/consent', [AuditMcpOAuthController::class, 'consent']);
Route::post('/mcp/oauth/consent', [AuditMcpOAuthController::class, 'approve'])->middleware('throttle:20,1');
Route::post('/mcp/oauth/token', [AuditMcpOAuthController::class, 'token'])->withoutMiddleware([ValidateCsrfToken::class])->middleware('throttle:30,1');
Route::post('/mcp/oauth/revoke', [AuditMcpOAuthController::class, 'revoke'])->withoutMiddleware([ValidateCsrfToken::class])->middleware('throttle:30,1');
