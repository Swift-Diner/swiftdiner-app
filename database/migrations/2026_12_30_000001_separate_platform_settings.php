<?php

use App\Models\Restaurant;
use App\Models\SmsGateway;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('restaurant_role_permissions', function (Blueprint $table) {
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('role_id')->constrained()->cascadeOnDelete();
            $table->json('permission_ids');
            $table->primary(['restaurant_id', 'role_id']);
        });

        $legacy = DB::table('restaurants')->where('migrated_legacy', true)->value('id');
        if (!$legacy) {
            return;
        }

        // Earlier cutovers moved these settings and media to the legacy workspace.
        $keys = DB::table('settings')->whereNull('settingable_type')->whereNull('settingable_id')
            ->get(['group', 'key'])->mapWithKeys(fn ($row) => [$row->group.'.'.$row->key => true]);
        foreach (DB::table('settings')->where('settingable_type', (new Restaurant())->getMorphClass())
            ->where('settingable_id', $legacy)->whereIn('group', ['theme', 'site', 'otp', 'notification', 'license'])->get() as $row) {
            if (isset($keys[$row->group.'.'.$row->key])) {
                continue;
            }
            if ($row->group === 'site' && in_array($row->key, ['site_default_branch', 'site_food_preparation_time'], true)) {
                DB::table('settings')->insert(array_replace(\Illuminate\Support\Arr::except((array) $row, 'id'), [
                    'settingable_type' => null, 'settingable_id' => null,
                ]));
            } else {
                // Keep the record ID for attached logo and notification media.
                DB::table('settings')->where('id', $row->id)->update(['settingable_id' => null, 'settingable_type' => null]);
            }
        }

        $slugs = DB::table('sms_gateways')->whereNull('restaurant_id')->pluck('slug');
        $smsIds = DB::table('sms_gateways')->where('restaurant_id', $legacy)->whereNotIn('slug', $slugs)->pluck('id');
        DB::table('sms_gateways')->whereIn('id', $smsIds)->update(['restaurant_id' => null]);
        DB::table('gateway_options')->where('model_type', (new SmsGateway())->getMorphClass())->whereIn('model_id', $smsIds)
            ->where('restaurant_id', $legacy)->update(['restaurant_id' => null]);
    }

    public function down(): void
    {
        Schema::dropIfExists('restaurant_role_permissions');
    }
};
