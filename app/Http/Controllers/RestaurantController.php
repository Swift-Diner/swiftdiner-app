<?php

namespace App\Http\Controllers;

use App\Billing\Entitlements\EntitlementService;
use App\Billing\Enums\Limit;
use App\Billing\Subscriptions\BillingAccounts;
use App\Enums\Ask;
use App\Enums\Role as Roles;
use App\Enums\Status;
use App\Models\Currency;
use App\Models\Platform\PlatformStaff;
use App\Models\Restaurant;
use App\Models\RestaurantInvitation;
use App\Models\RestaurantMembership;
use App\Tenancy\RestaurantAccess;
use App\Tenancy\RestaurantContext;
use App\Tenancy\RestaurantProvisioner;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Throwable;

class RestaurantController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [function (Request $request, \Closure $next) {
            abort_unless($request->user()?->status === Status::ACTIVE, 403);

            return $next($request);
        }];
    }

    public function index(Request $request, RestaurantAccess $access): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'restaurants' => $access->memberships($user),
            'restaurant_email_verified' => (bool) $user->restaurant_email_verified_at,
            'legacy_dashboard' => $access->allowsLegacy($user),
            'platform_staff' => PlatformStaff::active()->where('user_id', $user->id)->exists(),
            'currencies' => Currency::orderBy('code')->get(['id', 'name', 'symbol', 'code']),
            'invitations' => !$user->restaurant_email_verified_at ? [] : RestaurantInvitation::where('email', Str::lower($user->email ?? ''))
                ->whereNull('accepted_at')->where('expires_at', '>', now())->get(['id', 'restaurant_id', 'expires_at'])
                ->map(fn ($invite) => [
                    'restaurant' => Restaurant::findOrFail($invite->restaurant_id)->name,
                    'url' => $this->inviteUrl($invite),
                ]),
        ]);
    }

    public function store(Request $request, RestaurantProvisioner $provisioner): JsonResponse
    {
        $this->requireVerifiedUser($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:190'],
            'slug' => ['required', 'string', 'max:100', 'regex:/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/'],
            'timezone' => ['required', 'timezone'],
            'currency_id' => ['required', 'integer', 'exists:currencies,id'],
            'branch' => ['required', 'array:name,address,city,state,zip_code,opening_hours'],
            'branch.name' => ['required', 'string', 'max:190'],
            'branch.address' => ['required', 'string', 'max:500'],
            'branch.city' => ['required', 'string', 'max:190'],
            'branch.state' => ['nullable', 'string', 'max:190'],
            'branch.zip_code' => ['nullable', 'string', 'max:30'],
            'branch.opening_hours' => ['nullable', 'string', 'max:1000'],
        ]);
        $existing = Restaurant::where('slug', $data['slug'])->first();
        if ($existing && (int) $existing->owner_id === $request->user()->id) {
            return response()->json(['restaurant_id' => $existing->id]);
        }
        if ($existing) {
            throw ValidationException::withMessages(['slug' => 'This restaurant address is already in use.']);
        }

        $location = $data['branch'];
        unset($data['branch']);
        $location['state'] ??= '';
        $location['zip_code'] ??= '';

        try {
            $restaurant = $provisioner->create($request->user(), $data, $location);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['slug' => 'This restaurant address is already in use.']);
        }

        return response()->json(['restaurant_id' => $restaurant->id], 201);
    }

    public function context(Request $request, Restaurant $restaurant, RestaurantAccess $access, RestaurantContext $context): JsonResponse
    {
        $membership = $this->membership($request, $restaurant);
        $branches = $access->branches($membership)->orderBy('name')->get(['branches.id', 'branches.name']);
        $defaultBranch = $context->forRestaurant($restaurant, fn () => $context->site('site_default_branch'));
        $request->user()->forceFill(['last_restaurant_id' => $restaurant->id])->save();

        return response()->json([
            'restaurant_id' => $restaurant->id,
            'branch_id' => $branches->firstWhere('id', $defaultBranch)?->id ?? $branches->first()?->id,
            'branches' => $branches,
            'is_owner' => $membership->isOwner(),
            'restaurants' => $access->memberships($request->user()),
        ] + $access->dashboard($membership->role, $restaurant->id));
    }

    public function team(Request $request, Restaurant $restaurant): JsonResponse
    {
        $this->owner($request, $restaurant);

        return response()->json([
            'members' => $restaurant->memberships()->where('role_id', '!=', Roles::CUSTOMER)->with(['user:id,name,email', 'role:id,name'])->get()
                ->map(fn ($membership) => [
                    'id' => $membership->id, 'user' => $membership->user?->only(['id', 'name', 'email']),
                    'role' => $membership->role->name, 'owner' => $membership->isOwner(),
                    'role_id' => $membership->role_id,
                    'branch_ids' => $membership->branches()->withoutGlobalScope('restaurant')->pluck('branches.id'),
                ]),
            'invitations' => RestaurantInvitation::where('restaurant_id', $restaurant->id)->whereNull('accepted_at')
                ->where('expires_at', '>', now())->get(['id', 'email', 'expires_at']),
            'roles' => Role::whereIn('id', $this->staffRoles())->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function invite(Request $request, Restaurant $restaurant, EntitlementService $entitlements): JsonResponse
    {
        $this->owner($request, $restaurant);
        $email = Str::lower($request->validate(['email' => ['required', 'email', 'max:254']])['email']);
        $assignment = $this->assignment($request, $restaurant);
        $invite = $entitlements->guardCapacity($restaurant->id, [Limit::StaffSeats], function () use ($request, $restaurant, $email, $assignment) {
            $this->lockOwner($request, $restaurant);
            if ($restaurant->memberships()->where('role_id', '!=', Roles::CUSTOMER)
                ->whereHas('user', fn ($query) => $query->whereRaw('LOWER(email) = ?', [$email]))->exists()) {
                throw ValidationException::withMessages(['email' => 'This user already belongs to the restaurant.']);
            }

            return RestaurantInvitation::updateOrCreate(['restaurant_id' => $restaurant->id, 'email' => $email],
                $assignment + ['expires_at' => now()->addDays(7), 'accepted_at' => null]);
        });

        $url = $this->inviteUrl($invite);
        try {
            Mail::raw("Join {$restaurant->name} on SwiftDinner:\n\n".$url,
                fn ($message) => $message->to($email)->subject('SwiftDinner restaurant invitation'));
        } catch (Throwable $exception) {
            report($exception);

            return response()->json(['message' => 'Invitation saved. Share this link with your staff member.', 'url' => $url], 201);
        }

        return response()->json(['message' => 'Invitation sent.', 'url' => $url], 201);
    }

    public function accept(Request $request, RestaurantInvitation $invitation, EntitlementService $entitlements): JsonResponse
    {
        $this->requireVerifiedUser($request);
        abort_unless($invitation->email === Str::lower($request->user()->email), 403);
        // Accepting turns the reserved seat into a membership, so the number of seats stays the same.
        $entitlements->guardCapacity($invitation->restaurant_id, [Limit::StaffSeats], function (Restaurant $restaurant) use ($request, $invitation) {
            $invitation = RestaurantInvitation::lockForUpdate()->findOrFail($invitation->id);
            abort_if($invitation->expires_at->isPast(), 410);
            if ($invitation->accepted_at) {
                abort_unless($restaurant->memberships()->where('user_id', $request->user()->id)->exists(), 410);

                return;
            }
            $available = DB::table('branches')->where('restaurant_id', $restaurant->id)->whereNull('archived_at')
                ->where('status', Status::ACTIVE)->whereIn('id', $invitation->branch_ids)->pluck('id');
            abort_if($available->isEmpty(), 422, 'Ask the restaurant to assign an active branch.');
            $membership = $restaurant->memberships()->firstOrCreate(
                ['user_id' => $request->user()->id], ['role_id' => $invitation->role_id],
            );
            if ($membership->wasRecentlyCreated || (int) $membership->role_id === Roles::CUSTOMER) {
                $membership->update(['role_id' => $invitation->role_id]);
                $membership->branches()->sync($available);
            }
            $invitation->update(['accepted_at' => now()]);
        });

        return response()->json(['restaurant_id' => $invitation->restaurant_id]);
    }

    public function revokeInvitation(Request $request, Restaurant $restaurant, int $invitation): JsonResponse
    {
        DB::transaction(function () use ($request, $restaurant, $invitation) {
            $this->lockOwner($request, $restaurant);
            RestaurantInvitation::where('restaurant_id', $restaurant->id)->whereNull('accepted_at')->findOrFail($invitation)->delete();
        });

        return response()->json(['message' => 'Invitation revoked.']);
    }

    public function updateMember(Request $request, Restaurant $restaurant, int $member): JsonResponse
    {
        $this->owner($request, $restaurant);
        $assignment = $this->assignment($request, $restaurant);
        DB::transaction(function () use ($request, $restaurant, $member, $assignment) {
            $this->lockOwner($request, $restaurant);
            $membership = $restaurant->memberships()->where('role_id', '!=', Roles::CUSTOMER)->findOrFail($member);
            abort_if($membership->isOwner(), 403);
            $membership->update(['role_id' => $assignment['role_id']]);
            $membership->branches()->sync($assignment['branch_ids']);
        });

        return response()->json(['message' => 'Staff access updated.']);
    }

    public function removeMember(Request $request, Restaurant $restaurant, int $member): JsonResponse
    {
        DB::transaction(function () use ($request, $restaurant, $member) {
            $this->lockOwner($request, $restaurant);
            $membership = $restaurant->memberships()->where('role_id', '!=', Roles::CUSTOMER)->findOrFail($member);
            abort_if($membership->isOwner(), 403);
            $membership->delete();
        });

        return response()->json(['message' => 'Staff access removed.']);
    }

    public function transfer(Request $request, Restaurant $restaurant, int $member, BillingAccounts $billing): JsonResponse
    {
        $this->owner($request, $restaurant);
        $request->validate(['password' => ['required', 'current_password:sanctum']]);
        DB::transaction(function () use ($request, $restaurant, $member, $billing) {
            $restaurant = $this->lockOwner($request, $restaurant);
            $target = $restaurant->memberships()->where('role_id', '!=', Roles::CUSTOMER)->with('user')->findOrFail($member);
            abort_if($target->isOwner() || !$target->user?->restaurant_email_verified_at || $target->user->status !== Status::ACTIVE, 422);

            $previous = $restaurant->memberships()->where('user_id', $restaurant->owner_id)->firstOrFail();
            DB::table('restaurant_ownership_transfers')->insert([
                'restaurant_id' => $restaurant->id, 'previous_owner_id' => $previous->user_id,
                'new_owner_id' => $target->user_id, 'created_at' => now(),
            ]);
            $target->update(['role_id' => Roles::ADMIN]);
            $previous->update(['role_id' => Roles::BRANCH_MANAGER]);
            $previous->branches()->sync(DB::table('branches')->where('restaurant_id', $restaurant->id)->pluck('id'));
            $restaurant->update(['owner_id' => $target->user_id]);
            $billing->reviewAfterTransfer($restaurant->id, $target->user);
        });

        return response()->json(['message' => 'Restaurant ownership transferred.']);
    }

    private function membership(Request $request, Restaurant $restaurant): RestaurantMembership
    {
        return $restaurant->memberships()->with(['restaurant', 'role'])
            ->where('user_id', $request->user()->id)->where('role_id', '!=', Roles::CUSTOMER)->firstOrFail();
    }

    private function owner(Request $request, Restaurant $restaurant): void
    {
        abort_unless((int) $restaurant->owner_id === $request->user()->id, 403);
    }

    private function lockOwner(Request $request, Restaurant $restaurant): Restaurant
    {
        $restaurant = Restaurant::lockForUpdate()->findOrFail($restaurant->id);
        $this->owner($request, $restaurant);

        return $restaurant;
    }

    private function requireVerifiedUser(Request $request): void
    {
        $user = $request->user();
        abort_unless($user->restaurant_email_verified_at && $user->is_guest !== Ask::YES, 403, 'Verify your email to continue.');
    }

    private function assignment(Request $request, Restaurant $restaurant): array
    {
        return $request->validate([
            'role_id' => ['required', 'integer', Rule::in($this->staffRoles())],
            'branch_ids' => ['required', 'array', 'min:1'],
            'branch_ids.*' => ['integer', 'distinct', function ($attribute, $value, $fail) use ($restaurant) {
                if (!DB::table('branches')->where('id', $value)->where('restaurant_id', $restaurant->id)
                    ->where('status', Status::ACTIVE)->whereNull('archived_at')->exists()) {
                    $fail('Choose an active branch in this restaurant.');
                }
            }],
        ]);
    }

    private function staffRoles(): array
    {
        return [Roles::WAITER, Roles::CHEF, Roles::BRANCH_MANAGER, Roles::POS_OPERATOR, Roles::STUFF];
    }

    private function inviteUrl(RestaurantInvitation $invite): string
    {
        $acceptance = URL::temporarySignedRoute('restaurants.invitation.accept', $invite->expires_at, ['invitation' => $invite->id]);

        return route('home', ['invitation' => $acceptance]);
    }
}
