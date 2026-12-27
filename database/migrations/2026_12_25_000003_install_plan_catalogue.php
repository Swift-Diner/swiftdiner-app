<?php

use Database\Seeders\PlanCatalogueSeeder;
use Illuminate\Database\Migrations\Migration;

/** Trials depend on the launch tiers, so they are installed together with the schema. */
return new class extends Migration
{
    public function up(): void
    {
        app()->call([app(PlanCatalogueSeeder::class), 'run']);
    }

    public function down(): void {}
};
