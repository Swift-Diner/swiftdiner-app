<?php

namespace App\Billing\Enums;

enum Limit: string
{
    case Branches = 'branches';
    case StaffSeats = 'staff_seats';
    case DiningTables = 'dining_tables';
    case MenuItems = 'menu_items';
    case MonthlyOrders = 'monthly_orders';

    public function label(): string
    {
        return match ($this) {
            self::Branches => 'Active branches',
            self::StaffSeats => 'Staff seats',
            self::DiningTables => 'Active dining tables',
            self::MenuItems => 'Active menu items',
            self::MonthlyOrders => 'New orders this month',
        };
    }
}
