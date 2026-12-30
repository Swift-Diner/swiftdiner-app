<?php

namespace App\Http\Controllers\Platform;

use App\Models\Platform\PlatformStaff;
use App\Models\User;
use App\Platform\PlatformPermission;
use App\Platform\PlatformRole;
use App\Platform\StaffDirectory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class StaffController extends PlatformController
{
    public function __construct(private StaffDirectory $directory) {}

    public function index(): JsonResponse
    {
        $option = fn (PlatformPermission $permission) => ['key' => $permission->value, 'label' => $permission->label()];

        return response()->json([
            'roles' => array_map(fn (PlatformRole $role) => [
                'key' => $role->value, 'label' => $role->label(), 'permissions' => array_map(fn ($permission) => $permission->label(), $role->permissions()),
            ], PlatformRole::cases()),
            'grantable' => array_map($option, PlatformRole::grantable()),
            'staff' => PlatformStaff::active()->with('user')->orderBy('id')->get()->map(fn (PlatformStaff $staff) => [
                'id' => $staff->id, 'user_id' => $staff->user_id, 'name' => $staff->user?->name, 'email' => $staff->user?->email,
                'role' => $staff->role->value, 'role_label' => $staff->role->label(), 'extra_permissions' => $staff->extra_permissions ?? [],
                'mfa_enrolled' => $staff->usesAuthenticator(),
            ]),
        ]);
    }

    public function assign(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:254'], 'role' => ['required', Rule::enum(PlatformRole::class)],
            'extra_permissions' => ['array', 'list'], 'extra_permissions.*' => [Rule::in(array_column(PlatformRole::grantable(), 'value'))],
        ]);
        $users = User::whereRaw('LOWER(email) = ?', [Str::lower($data['email'])])->limit(2)->get();
        if ($users->count() !== 1) {
            throw ValidationException::withMessages(['email' => 'Choose an active account with a verified email address.']);
        }
        $this->directory->assign($users->first(), PlatformRole::from($data['role']), $data['extra_permissions'] ?? [], $this->reason($request));

        return response()->json(['message' => 'Platform access saved.']);
    }

    public function revoke(Request $request, PlatformStaff $staff): JsonResponse
    {
        $this->directory->revoke($staff, $this->reason($request));

        return response()->json(['message' => 'Platform access removed.']);
    }

    public function resetMfa(Request $request, PlatformStaff $staff): JsonResponse
    {
        $this->directory->resetMfa($staff, $this->reason($request));

        return response()->json(['message' => 'Two-step sign-in is off for them, and they were signed out everywhere.']);
    }
}
