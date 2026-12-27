<?php

namespace App\Tenancy;

use App\Billing\Entitlements\EntitlementService;
use App\Billing\Enums\Limit;
use App\Enums\Ask;
use App\Enums\Role as Roles;
use App\Http\Requests\PaginateRequest;
use App\Models\Restaurant;
use App\Models\RestaurantMembership;
use App\Models\User;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

class RestaurantPeople
{
    public const EXCLUDED_ROLES = [Roles::ADMIN, Roles::CUSTOMER, Roles::WAITER, Roles::CHEF];

    private const DELEGATED_ROLES = [Roles::CUSTOMER, Roles::WAITER, Roles::CHEF, Roles::POS_OPERATOR, Roles::STUFF];

    public function __construct(
        private RestaurantContext $context,
        private RestaurantAccess $access,
        private EntitlementService $entitlements,
    ) {}

    public function list(PaginateRequest $request, ?int $role = null)
    {
        $restaurantId = $this->context->id();
        $query = User::with([
            'media', 'selectedRestaurantMembership.role',
            'selectedRestaurantMembership.branches' => fn ($branches) => $branches->withoutGlobalScopes(),
        ])->withExists(['restaurantMemberships as has_other_restaurants' => fn ($memberships) => $memberships->where('restaurant_id', '!=', $restaurantId)])
            ->whereHas('selectedRestaurantMembership', function ($membership) use ($request, $role) {
                $this->visibleMemberships($membership, $role);
                if ($role === null && $request->filled('role_id')) {
                    $membership->where('role_id', $request->integer('role_id'));
                }
                if ($role !== Roles::CUSTOMER && $request->filled('branch_id')) {
                    $branchId = $request->integer('branch_id');
                    if ($branchId === 0) {
                        $membership->whereHas('branches', fn ($branches) => $branches->withoutGlobalScopes(), '>', 1);
                    } else {
                        $membership->whereHas('branches', fn ($branches) => $branches->whereKey($branchId));
                    }
                }
            });
        if (in_array($role, [Roles::CUSTOMER, Roles::WAITER, Roles::CHEF], true)) {
            $query->with('messages');
        }
        foreach (['name', 'email', 'username', 'status', 'phone'] as $filter) {
            if ($request->filled($filter)) {
                $query->where($filter, 'like', '%'.$request->input($filter).'%');
            }
        }

        $query->orderBy($request->input('order_column') ?? 'id', $request->input('order_type') ?? 'desc');

        return $request->integer('paginate') === 1 ? $query->paginate($request->integer('per_page', 10)) : $query->get();
    }

    private function visibleMemberships($query, ?int $role): void
    {
        $query->where('restaurant_id', $this->context->id());
        if ($role === null) {
            $query->whereNotIn('role_id', self::EXCLUDED_ROLES);
        } else {
            $query->where('role_id', $role);
        }
        if ($role !== Roles::CUSTOMER && !$this->context->membership->isOwner()) {
            $query->whereHas('branches', fn ($branches) => $branches->where('branches.id', $this->context->branchId));
        }
    }

    public function membership(int $userId, bool $write, ?int $role = null): RestaurantMembership
    {
        $query = RestaurantMembership::where('user_id', $userId);
        $this->visibleMemberships($query, $role);
        $membership = $query->firstOrFail();

        $actor = $this->context->membership;
        abort_if($write && ($membership->user_id == $this->context->restaurant->owner_id
            || ($role === Roles::CUSTOMER && $membership->user_id == $this->context->restaurant->guest_user_id)), 403);
        if ($write && !$actor->isOwner()) {
            abort_unless(in_array((int) $membership->role_id, self::DELEGATED_ROLES, true), 403);
            $branchIds = $this->access->branches($actor)->pluck('branches.id');
            abort_if($membership->branches()->withoutGlobalScopes()->whereNotIn('branches.id', $branchIds)->exists(), 403);
        }

        return $membership;
    }

    public function branchId(User $user): ?int
    {
        $membership = $user->selectedRestaurantMembership;
        if (!$membership) {
            return null;
        }
        if ((int) $membership->role_id === Roles::CUSTOMER) {
            return 0;
        }
        $ids = $membership->relationLoaded('branches') ? $membership->branches->modelKeys()
            : $membership->branches()->withoutGlobalScopes()->pluck('branches.id')->all();

        return count($ids) > 1 ? 0 : ($ids[0] ?? null);
    }

    public function canManageAccount(User $employee): bool
    {
        return $this->canManageMembership($employee)
            && (int) $employee->created_for_restaurant_id === $this->context->id()
            && !$employee->restaurant_email_verified_at
            && !($employee->has_other_restaurants ?? $employee->restaurantMemberships()->where('restaurant_id', '!=', $this->context->id())->exists());
    }

    public function canManageMembership(User $user): bool
    {
        $restaurant = $this->context->restaurant;

        return $user->id !== (int) $restaurant->owner_id && $user->id !== (int) $restaurant->guest_user_id
            && ($this->context->membership->isOwner() || (int) $user->selectedRestaurantMembership?->role_id !== Roles::ADMIN);
    }

    public function create(FormRequest $request, ?int $fixedRole = null): User
    {
        try {
            return $this->entitlements->guardCapacity($this->context->id(), [Limit::StaffSeats], function () use ($request, $fixedRole) {
                $restaurant = $this->lockRestaurant();
                $role = $this->role($request, $fixedRole);
                $branchIds = $role === Roles::CUSTOMER ? [] : $this->branchIds($request);
                $employee = User::create([
                    'name' => $request->name,
                    'email' => Str::lower($request->email),
                    'username' => Str::slug($request->name).'-'.Str::lower(Str::random(8)),
                    'phone' => $request->phone,
                    'country_code' => $request->country_code,
                    'status' => $request->status,
                    'is_guest' => Ask::NO,
                    'password' => Hash::make($request->password),
                ]);
                $this->reserveEmail($employee);
                $membership = $restaurant->memberships()->create(['user_id' => $employee->id, 'role_id' => $role]);
                $membership->branches()->attach($branchIds);

                return $employee;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['email' => 'An account already uses this email address.']);
        }
    }

    public function update(FormRequest $request, User $employee, ?int $fixedRole = null): User
    {
        try {
            return $this->entitlements->guardCapacity($this->context->id(), [Limit::StaffSeats], function () use ($request, $employee, $fixedRole) {
                $this->lockRestaurant();
                $membership = $this->membership($employee->id, true, $fixedRole);
                $role = $this->role($request, $fixedRole);
                $assigned = $membership->branches()->withoutGlobalScopes()->pluck('branches.id');
                $branchIds = $role === Roles::CUSTOMER ? [] : $this->branchIds($request, $assigned);

                $employee = User::lockForUpdate()->findOrFail($employee->id);
                $canManageAccount = $this->canManageAccount($employee);
                $employee->fill($request->safe()->only(['name', 'email', 'phone', 'country_code', 'status']));
                if ($request->filled('password')) $employee->password = Hash::make($request->password);

                if ($employee->isDirty()) {
                    if (!$canManageAccount) {
                        throw ValidationException::withMessages(['email' => 'This user manages their own account details.']);
                    }
                    if ($employee->isDirty('email')) {
                        $employee->email = Str::lower($employee->email);
                        DB::table('workspace_email_addresses')->where('user_id', $employee->id)->delete();
                        $this->reserveEmail($employee);
                    }
                    $employee->save();
                }

                $membership->update(['role_id' => $role]);
                $membership->branches()->sync($branchIds);

                return $employee;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['email' => 'An account already uses this email address.']);
        }
    }

    public function remove(User $employee, ?int $role = null): void
    {
        DB::transaction(function () use ($employee, $role) {
            $this->lockRestaurant();
            $this->membership($employee->id, true, $role)->delete();
        });
    }

    public function changePassword(User $user, string $password, ?int $role = null): User
    {
        return $this->manageAccount($user, fn (User $account) => $account->forceFill([
            'password' => Hash::make($password),
        ])->save(), $role);
    }

    public function changeImage(User $user, ?int $role = null): User
    {
        return $this->manageAccount($user, function (User $account) {
            if (request()->hasFile('image')) {
                $account->clearMediaCollection('profile');
                $account->addMediaFromRequest('image')->toMediaCollection('profile');
            }
        }, $role);
    }

    private function manageAccount(User $employee, Closure $change, ?int $role): User
    {
        return DB::transaction(function () use ($employee, $change, $role) {
            $this->lockRestaurant();
            $this->membership($employee->id, true, $role);
            $account = User::lockForUpdate()->findOrFail($employee->id);
            abort_unless($this->canManageAccount($account), 403, 'This user manages their own account details.');
            $change($account);

            return $account;
        });
    }

    private function lockRestaurant(): Restaurant
    {
        $restaurant = Restaurant::lockForUpdate()->findOrFail($this->context->id());
        $actor = $restaurant->memberships()->find($this->context->membership->id);
        abort_unless($actor && $actor->role_id === $this->context->membership->role_id, 403);

        return $restaurant;
    }

    private function role(FormRequest $request, ?int $fixedRole): int
    {
        $id = $fixedRole ?? (int) $request->role_id;
        $eligible = $this->context->membership->isOwner()
            ? $fixedRole !== null || !in_array($id, self::EXCLUDED_ROLES, true)
            : in_array($id, self::DELEGATED_ROLES, true) && ($fixedRole !== null || !in_array($id, self::EXCLUDED_ROLES, true));
        if (!$eligible || !Role::where('guard_name', 'sanctum')->whereKey($id)->exists()) {
            throw ValidationException::withMessages(['role_id' => 'Choose an employee role you can assign.']);
        }

        return $id;
    }

    private function branchIds(FormRequest $request, ?Collection $assigned = null): array
    {
        $available = $this->access->branches($this->context->membership)->pluck('branches.id');
        $id = (int) ($request->branch_id ?? $this->context->branchId);
        if ($id === 0 && $available->isNotEmpty()) {
            return $assigned && $assigned->count() > 1 ? $assigned->all() : $available->all();
        }
        if (!$available->contains($id)) {
            throw ValidationException::withMessages(['branch_id' => 'Choose an active branch you can manage in this restaurant.']);
        }

        return [$id];
    }

    private function reserveEmail(User $employee): void
    {
        DB::table('workspace_email_addresses')->insert(['email' => $employee->email, 'user_id' => $employee->id]);
    }
}
