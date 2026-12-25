<?php

namespace App\Http\Controllers\Auth;

use App\Enums\Ask;
use App\Enums\Status;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class WorkspaceRegistrationController extends Controller
{
    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:190'],
            'email' => ['required', 'email', 'max:254'],
            'password' => ['required', 'string', 'min:8', 'max:72', 'confirmed'],
        ]);
        $email = Str::lower($data['email']);
        $duplicate = fn () => ValidationException::withMessages(['email' => 'An account already uses this email address. Sign in to continue.']);

        try {
            DB::transaction(function () use ($email, $data, $duplicate) {
                if (User::withTrashed()->whereRaw('LOWER(email) = ?', [$email])->exists()) {
                    throw $duplicate();
                }

                $user = new User([
                    'name' => $data['name'],
                    'username' => Str::slug($data['name']).'-'.Str::lower(Str::random(8)),
                    'email' => $email,
                    'password' => Hash::make($data['password']),
                    'is_guest' => Ask::NO,
                    'status' => Status::ACTIVE,
                ]);
                $user->workspace_registered = true;
                $user->save();
                DB::table('workspace_email_addresses')->insert(['email' => $email, 'user_id' => $user->id]);
            });
        } catch (UniqueConstraintViolationException) {
            throw $duplicate();
        }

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

    public function sendVerification(Request $request): JsonResponse
    {
        $user = $this->verificationUser($request);
        if ($user->restaurant_email_verified_at) {
            return response()->json(['message' => 'Your email is already verified.', 'verified' => true]);
        }

        $url = URL::temporarySignedRoute('workspace.email.verify', now()->addHour(), [
            'user' => $user->id,
            'email' => sha1($user->email),
        ]);

        try {
            Mail::raw("Verify your SwiftDinner email address:\n\n".$url, fn ($message) => $message->to($user->email)->subject('Verify your SwiftDinner email'));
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
