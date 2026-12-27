<?php

namespace App\Http\Controllers\Platform;

use App\Platform\PlatformOverview;
use Illuminate\Http\JsonResponse;

class OverviewController extends PlatformController
{
    public function __invoke(PlatformOverview $overview): JsonResponse
    {
        return response()->json($overview->build());
    }
}
