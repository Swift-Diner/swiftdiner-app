<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class ApiKeyMiddleware
{

    /**
     * Handle an incoming request.
     *
     * @param \Illuminate\Http\Request $request
     * @param \Closure $next
     * @return mixed
     */
    public function handle(Request $request, Closure $next)
    {
        $key = (string) config('app.client_api_key');
        if ($key === '' || $request->header('x-api-key') === $key) {
            return $next($request);
        }
        return response()->json(trans('all.message.invalid_api_key'), 400);
    }
}
