<?php

namespace App\Http\Controllers\Auth;


use App\Enums\Status;
use App\Enums\Ask;
use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\Platform\PlatformStaff;
use App\Models\User;
use App\Tenancy\RestaurantAccess;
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
    public function login(Request $request, RestaurantAccess $access): JsonResponse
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

        $legacy = $access->allowsLegacy($user);
        $restaurants = $access->memberships($user);
        $selectedId = collect($restaurants)->contains('id', $user->last_restaurant_id)
            ? $user->last_restaurant_id
            : (count($restaurants) === 1 ? $restaurants[0]['id'] : null);
        $membership = $selectedId ? $user->restaurantMemberships()->with('role')->where('restaurant_id', $selectedId)->first() : null;

        return new JsonResponse([
            'message'           => trans('all.message.login_success'),
            'token'             => $user->createToken('auth_token')->plainTextToken,
            'branch_id'         => (int)$user->branch_id,
            'user'              => new UserResource($user),
            'restaurants'       => $restaurants,
            'restaurant_id'     => $selectedId,
            'legacy_dashboard'  => $legacy,
            'platform_staff'    => PlatformStaff::active()->where('user_id', $user->id)->exists(),
            'restaurant_email_verified' => (bool) $user->restaurant_email_verified_at,
        ] + $access->dashboard($membership?->role ?? ($legacy ? $user->roles->first() : null), $membership?->restaurant_id), 201);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();
        return new JsonResponse([
            'message' => trans('all.message.logout_success')
        ], 200);
    }
}
