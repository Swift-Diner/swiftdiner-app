<?php

namespace App\Billing\Enums;

enum Feature: string
{
    case Pos = 'pos';
    case KitchenDisplay = 'kitchen_display';
    case OrderStatusScreen = 'order_status_screen';
    case DetailedReports = 'detailed_reports';
    case ReportExports = 'report_exports';
    case ConsolidatedReports = 'consolidated_reports';
    case OnlineDinerPayments = 'online_diner_payments';

    public function label(): string
    {
        return match ($this) {
            self::Pos => 'POS and printable receipts',
            self::KitchenDisplay => 'Kitchen display',
            self::OrderStatusScreen => 'Order status screen',
            self::DetailedReports => 'Detailed sales and item reports',
            self::ReportExports => 'Excel and PDF reports',
            self::ConsolidatedReports => 'Consolidated reporting across branches',
            self::OnlineDinerPayments => 'Online diner payments',
        };
    }
}
