<?php

use App\Enums\Role;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $modelType = (new User())->getMorphClass();
        $timestamp = now();
        DB::table('users')->select(['id', 'created_for_restaurant_id'])->whereNotNull('created_for_restaurant_id')
            ->whereNull('deleted_at')->whereExists(function ($query) use ($modelType) {
                $query->selectRaw('1')->from('model_has_roles')->whereColumn('model_has_roles.model_id', 'users.id')
                    ->where('model_type', $modelType)->where('role_id', Role::CUSTOMER);
            })->chunkById(500, function ($users) use ($timestamp) {
                DB::table('restaurant_memberships')->insertOrIgnore($users->map(fn ($user) => [
                    'restaurant_id' => $user->created_for_restaurant_id,
                    'user_id' => $user->id,
                    'role_id' => Role::CUSTOMER,
                    'created_at' => $timestamp,
                    'updated_at' => $timestamp,
                ])->all());
            });
    }

    public function down(): void
    {
        // Customer memberships created by this backfill also serve live restaurant records.
    }
};
