<?php

namespace App\Http\Controllers\Platform;

use App\Models\User;
use App\Platform\UserAdministration;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class UserController extends PlatformController
{
    public function __construct(private UserAdministration $users) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json($this->users->search($request->validate([
            'search' => ['nullable', 'string', 'max:100'], 'status' => ['nullable', Rule::in(['verified', 'unverified', 'suspended'])],
        ])));
    }

    public function show(User $user): JsonResponse
    {
        return response()->json($this->users->details($user));
    }

    public function suspend(Request $request, User $user): JsonResponse
    {
        $this->users->suspend($user, $this->reason($request));

        return response()->json(['message' => 'Account suspended and signed out.']);
    }

    public function restore(Request $request, User $user): JsonResponse
    {
        $this->users->restore($user, $this->reason($request));

        return response()->json(['message' => 'Account restored.']);
    }

    public function revokeSessions(Request $request, User $user): JsonResponse
    {
        $this->users->revokeSessions($user, $this->reason($request));

        return response()->json(['message' => 'Signed out on all devices.']);
    }

    public function resendVerification(Request $request, User $user): JsonResponse
    {
        $this->users->resendVerification($user, $request->validate(['reason' => ['nullable', 'string', 'max:480']])['reason'] ?? null);

        return response()->json(['message' => 'Verification email sent.']);
    }

    public function recover(Request $request, User $user): JsonResponse
    {
        $this->users->startRecovery($user, $this->reason($request));

        return response()->json(['message' => 'A recovery code was emailed to the account holder.']);
    }
}
