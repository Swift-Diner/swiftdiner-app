<?php

namespace App\Http\Controllers\Auth;

use App\Enums\Ask;
use App\Enums\Status;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AccountEmailService;
use App\Services\WorkspaceAccountService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Throwable;

class WorkspaceRegistrationController extends Controller
{
    public function register(Request $request, WorkspaceAccountService $accounts): JsonResponse
    {
        $rules = WorkspaceAccountService::RULES;
        $data = $request->validate(['password' => [...$rules['password'], 'confirmed']] + $rules);
        $accounts->create($data['name'], $data['email'], $data['password']);

        return response()->json(['message' => 'Account created. Sign in to verify your email.'], 201);
    }

    public function verificationStatus(Request $request): JsonResponse
    {
        $user = $this->verificationUser($request);

        return response()->json([
            'email' => $user->email,
            'verified' => (bool) $user->restaurant_email_verified_at,
        ]);
    }

    public function sendVerification(Request $request, AccountEmailService $emails): JsonResponse
    {
        $user = $this->verificationUser($request);
        if ($user->restaurant_email_verified_at) {
            return response()->json(['message' => 'Your email is already verified.', 'verified' => true]);
        }

        try {
            $emails->sendVerification($user);
        } catch (Throwable $exception) {
            report($exception);

            return response()->json(['message' => 'The verification email could not be sent. Please try again.'], 503);
        }

        return response()->json(['message' => 'Verification email sent.', 'verified' => false]);
    }

    public function verify(Request $request, int $user, string $email): RedirectResponse
    {
        if (!$request->hasValidSignature()) {
            return redirect('/onboarding/verify-email?link=invalid');
        }

        $account = User::find($user);
        if (!$account || $account->status !== Status::ACTIVE || $account->is_guest === Ask::YES || !$account->email
            || !hash_equals(sha1($account->email), $email)) {
            return redirect('/onboarding/verify-email?link=invalid');
        }

        $account->forceFill([
            'restaurant_email_verified_at' => $account->restaurant_email_verified_at ?? now(),
            'email_verified_at' => $account->email_verified_at ?? now(),
        ])->save();

        return redirect('/onboarding/verify-email?verified=1');
    }

    private function verificationUser(Request $request): User
    {
        $user = $request->user();
        abort_unless($user->status === Status::ACTIVE && $user->is_guest !== Ask::YES && $user->email, 403);

        return $user;
    }
}
