<?php

namespace App\Shopify\Http;

use App\Shopify\Identity;
use App\Shopify\InstallationService;
use App\Shopify\Models\AppRegistration;
use App\Shopify\Models\Installation;
use App\Shopify\ShopifyException;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

final class EmbeddedAuth
{
    public function handle(Request $request, Closure $next)
    {
        abort_unless(config('shopify.enabled'), 404);
        $app = AppRegistration::where('slug', $request->header('X-Shopify-Registration'))->where('active', true)->firstOrFail();
        try {
            $jwt = $request->bearerToken() ?? '';
            $identity = app(Identity::class)->verify($jwt, $app);
            if ($request->isMethod('POST') && $request->is('api/shopify/embedded/session')) {
                $install = app(InstallationService::class)->establish($app, $identity['domain'], $jwt);
            } else {
                $install = Installation::where('app_id', $app->id)->where('status', 'active')->whereHas('store', fn ($q) => $q->where('domain', $identity['domain']))->first();
                if (! $install) {
                    throw new ShopifyException('reconnect_required');
                }
            }
        } catch (ShopifyException $e) {
            $requestId = (string) Str::uuid();
            Log::notice('Shopify embedded authentication rejected', [
                'request_id' => $requestId, 'registration_id' => $app->id,
                'reason' => $e->diagnostic ?? $e->errorCode, 'method' => $request->method(),
                'path' => $request->path(),
            ]);
            $response = response()->json(['message' => $e->errorCode], $e->retryable ? 503 : 401)
                ->header('X-Request-ID', $requestId)->header('Cache-Control', 'no-store');
            if ($e->diagnostic === 'expired') {
                $response->header('X-Shopify-Token-Expired', '1');
            }

            return $response;
        }
        $request->attributes->set('shop_install', $install);

        return $next($request);
    }
}
