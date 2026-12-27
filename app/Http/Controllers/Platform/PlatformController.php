<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

abstract class PlatformController extends Controller
{
    /** Every sensitive action needs an explanation for the audit log. */
    protected function reason(Request $request): string
    {
        return $request->validate(['reason' => ['required', 'string', 'min:5', 'max:480']])['reason'];
    }
}
