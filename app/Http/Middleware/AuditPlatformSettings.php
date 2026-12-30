<?php

namespace App\Http\Middleware;

use App\Models\Restaurant;
use App\Platform\PlatformAudit;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuditPlatformSettings
{
    public function __construct(private PlatformAudit $audit) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if (!$request->isMethodSafe() && $response->isSuccessful() && !$request->routeIs('platform.settings.language.file-text')) {
            $restaurant = $request->route('restaurant');
            $restaurant = $restaurant instanceof Restaurant ? $restaurant : null;
            $this->audit->record($request->route()->getName(), 'succeeded', $restaurant, $restaurant?->id,
                after: ['operation' => $request->route()->getActionMethod()]);
        }

        return $response;
    }
}
