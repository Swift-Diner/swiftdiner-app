<?php

namespace App\Tenancy;

use App\Models\Restaurant;
use App\Models\RestaurantMembership;
use Dipokhalder\Settings\Facades\Settings;

class RestaurantContext
{
    public ?Restaurant $restaurant = null;

    public ?RestaurantMembership $membership = null;

    public ?int $branchId = null;

    public ?int $tableId = null;

    public bool $legacyAdmin = false;

    private array $siteByRestaurant = [];

    public function id(): ?int
    {
        return $this->restaurant?->id;
    }

    public function site(string $name, mixed $fallback): mixed
    {
        if (!$id = $this->id()) {
            return $fallback;
        }

        $this->siteByRestaurant[$id] ??= Settings::group('site')->all();

        return $this->siteByRestaurant[$id][$name] ?? $fallback;
    }
}
