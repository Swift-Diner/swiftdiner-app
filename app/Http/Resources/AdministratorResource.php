<?php

namespace App\Http\Resources;


use App\Tenancy\RestaurantContext;
use App\Tenancy\RestaurantPeople;
use Illuminate\Http\Resources\Json\JsonResource;

class AdministratorResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @param \Illuminate\Http\Request $request
     * @return array
     */
    public function toArray($request): array
    {
        $scoped = app(RestaurantContext::class)->membership !== null;
        $people = app(RestaurantPeople::class);
        $role = $scoped ? $this->selectedRestaurantMembership?->role : $this->roles->first();

        return [
            "id"           => $this->id,
            "name"         => $this->name,
            "username"     => $this->username,
            "email"        => $this->email,
            "phone"        => $this->phone,
            "branch_id"    => $scoped ? $people->branchId($this->resource) : $this->branch_id,
            "status"       => $this->status,
            "role_id"      => $role?->id,
            "role"         => $role?->name,
            "image"        => $this->image,
            "country_code" => $this->country_code,
            "can_manage_account" => !$scoped || $people->canManageAccount($this->resource),
            "can_manage_membership" => $scoped ? $people->canManageMembership($this->resource) : null,
        ];
    }
}
