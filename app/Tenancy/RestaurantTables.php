<?php

namespace App\Tenancy;

class RestaurantTables
{
    public const OWNED = [
        'addons', 'addresses', 'analytic_sections', 'analytics', 'branches',
        'capture_payment_notifications', 'default_access', 'dining_tables', 'gateway_options',
        'item_addons', 'item_attributes', 'item_categories', 'item_extras', 'item_variations',
        'items', 'menu_templates', 'message_histories', 'notification_alerts', 'offer_items', 'offers',
        'order_addresses', 'order_items', 'orders', 'pages', 'payment_gateways',
        'sms_gateways', 'taxes', 'transactions',
    ];

    public const REFERENCES = [
        'analytic_sections' => ['analytic_id' => 'analytics'],
        'capture_payment_notifications' => ['order_id' => 'orders'],
        'dining_tables' => ['branch_id' => 'branches'],
        'items' => ['item_category_id' => 'item_categories', 'tax_id' => 'taxes'],
        'item_addons' => ['item_id' => 'items', 'addon_item_id' => 'items'],
        'item_variations' => ['item_id' => 'items', 'item_attribute_id' => 'item_attributes'],
        'item_extras' => ['item_id' => 'items'],
        'offer_items' => ['offer_id' => 'offers', 'item_id' => 'items'],
        'orders' => ['branch_id' => 'branches', 'dining_table_id' => 'dining_tables'],
        'order_items' => ['order_id' => 'orders', 'branch_id' => 'branches', 'item_id' => 'items'],
        'order_addresses' => ['order_id' => 'orders'],
        'pages' => ['template_id' => 'menu_templates'],
        'transactions' => ['order_id' => 'orders'],
    ];
}
