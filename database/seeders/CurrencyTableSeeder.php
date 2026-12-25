<?php

namespace Database\Seeders;

use App\Enums\Ask;
use App\Models\Currency;
use Dipokhalder\EnvEditor\EnvEditor;
use Illuminate\Database\Seeder;

class CurrencyTableSeeder extends Seeder
{
    public function run(): void
    {
        $currencies = [
            'USD' => ['US Dollar', '$'],
            'NGN' => ['Nigerian Naira', '₦'],
            'GHS' => ['Ghanaian Cedi', 'GH₵'],
            'KES' => ['Kenyan Shilling', 'KSh'],
            'UGX' => ['Ugandan Shilling', 'USh'],
            'TZS' => ['Tanzanian Shilling', 'TSh'],
        ];

        if ((new EnvEditor)->getValue('DEMO')) {
            $currencies += ['INR' => ['Rupee', '₹'], 'BDT' => ['Taka', '৳'], 'ARS' => ['Peso', '₱']];
        }

        foreach ($currencies as $code => [$name, $symbol]) {
            $currency = Currency::firstOrCreate(['code' => $code], [
                'name' => $name, 'symbol' => $symbol, 'is_cryptocurrency' => Ask::NO, 'exchange_rate' => 1,
            ]);
            if ($currency->symbol !== $symbol) {
                $currency->update(['symbol' => $symbol]);
            }
        }
    }
}
