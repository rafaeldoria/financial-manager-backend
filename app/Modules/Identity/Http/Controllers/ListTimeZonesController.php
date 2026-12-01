<?php

namespace App\Modules\Identity\Http\Controllers;

use DateTimeZone;
use Illuminate\Http\JsonResponse;

final class ListTimeZonesController
{
    public function __invoke(): JsonResponse
    {
        return response()->json(['data' => DateTimeZone::listIdentifiers()]);
    }
}
