<?php

namespace App\Http\Controllers\Auth;


use App\Enums\Status;
use App\Enums\Ask;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\SignInService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Validator;

class LoginController extends Controller
{
    /**
     * @throws \Exception
     */
    public function login(Request $request, SignInService $signIn): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'email'    => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'min:6'],
        ]);

        if ($validator->fails()) {
            return new JsonResponse([
                'errors' => $validator->errors()
            ], 422);
        }

        $matches = User::whereRaw('LOWER(email) = ?', [Str::lower($request->input('email'))])
            ->where('status', Status::ACTIVE)->where('is_guest', Ask::NO)->limit(2)->get();
        $user = $matches->count() === 1 ? $matches->first() : null;
        if (!$user || !Hash::check($request->input('password'), $user->password)) {
            return new JsonResponse([
                'errors' => ['validation' => trans('all.message.credentials_invalid')]
            ], 400);
        }

        return new JsonResponse($signIn->open($user), 201);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();
        return new JsonResponse([
            'message' => trans('all.message.logout_success')
        ], 200);
    }
}
