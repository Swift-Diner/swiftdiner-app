<?php

namespace App\Http\Middleware;

use App\Enums\Status;
use App\Models\Platform\PlatformStaff;
use App\Platform\PlatformActor;
use App\Platform\PlatformMfa;
use App\Platform\PlatformPermission;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards /api/platform. Without a parameter it only identifies staff, which is enough to set up or
 * answer a second-factor check. The check is optional, but staff who turned it on must pass it for
 * every route with a permission, and must have passed it recently for a "fresh" one.
 */
class PlatformAccess
{
    public function __construct(private PlatformActor $actor, private PlatformMfa $mfa) {}

    public function handle(Request $request, Closure $next, ?string $permission = null, ?string $fresh = null): Response
    {
        $user = $request->user();
        $token = $user?->currentAccessToken();
        $staff = $user ? PlatformStaff::active()->where('user_id', $user->id)->first() : null;
        abort_unless($staff && $token instanceof PersonalAccessToken && $user->status === Status::ACTIVE && $user->restaurant_email_verified_at,
            403, 'This area is for SwiftDinner staff.');
        $this->actor->become($user, $staff);

        if ($permission) {
            $protected = $staff->usesAuthenticator();
            if ($protected && !$this->mfa->verifiedAt($token)) {
                return $this->challenge('mfa_required', 'Enter a code from your authenticator app to continue.');
            }
            abort_unless($staff->allows(PlatformPermission::from($permission)), 403, 'Your role does not allow this action.');
            if ($fresh && $protected && !$this->mfa->isFresh($token)) {
                return $this->challenge('mfa_fresh_required', 'Confirm this change with a new code from your authenticator app.');
            }
        }

        $response = $next($request);
        $response->headers->set('X-Correlation-Id', $this->actor->correlationId());

        return $response;
    }

    private function challenge(string $code, string $message): JsonResponse
    {
        return response()->json(['status' => false, 'code' => $code, 'message' => $message], 403);
    }
}
