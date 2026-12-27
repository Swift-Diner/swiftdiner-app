<?php

namespace App\Billing\Enums;

enum Enforcement: string
{
    /** Decisions are logged and nothing is blocked. */
    case Report = 'report';
    case Enforce = 'enforce';
}
