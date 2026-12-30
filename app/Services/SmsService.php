<?php

namespace App\Services;


use App\Models\SmsGateway;
use Dipokhalder\Settings\Facades\Settings;

class SmsService
{
    public string $gateway;

    public function gateway(): string
    {
        $this->gateway = 'twilio';
        $gatewayId     = Settings::group('site')->get('site_default_sms_gateway');
        if ($gatewayId) {
            $this->gateway = SmsGateway::find($gatewayId)?->slug ?? $this->gateway;
        }
        return $this->gateway;
    }
}
