<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\V1\AccountMetricsResource;
use App\Services\RefreshMetrics;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class AccountController extends Controller
{
    private const int METRICS_WINDOW_MINUTES = 15;

    public function index(RefreshMetrics $metrics): AnonymousResourceCollection
    {
        return AccountMetricsResource::collection($metrics->forAccounts(now()->subMinutes(self::METRICS_WINDOW_MINUTES)))
            ->additional(['meta' => ['window_minutes' => self::METRICS_WINDOW_MINUTES]]);
    }
}
