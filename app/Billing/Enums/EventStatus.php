<?php

namespace App\Billing\Enums;

enum EventStatus: string
{
    case Received = 'received';
    case Processing = 'processing';
    case Processed = 'processed';
    case Unmatched = 'unmatched';
    case Failed = 'failed';
}
