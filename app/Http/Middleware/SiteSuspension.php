<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SiteSuspension
{
    public function handle(Request $request, Closure $next): Response
    {
        if (!$this->isEnabled() || $request->is('healthz') || $request->is('up')) {
            return $next($request);
        }

        $message = 'This site has been suspended. Try again later.';

        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json(['message' => $message], Response::HTTP_SERVICE_UNAVAILABLE)
                ->header('Retry-After', '3600')
                ->header('Cache-Control', 'no-store');
        }

        return response()->view('site-suspended', [], Response::HTTP_SERVICE_UNAVAILABLE)
            ->header('Retry-After', '3600')
            ->header('Cache-Control', 'no-store');
    }

    private function isEnabled(): bool
    {
        $value = getenv('SITE_SUSPENDED');

        if ($value === false) {
            $value = $_SERVER['SITE_SUSPENDED'] ?? $_ENV['SITE_SUSPENDED'] ?? false;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }
}
