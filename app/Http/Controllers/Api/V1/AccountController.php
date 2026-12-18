<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\V1\AccountMetricsResource;
use App\Services\RefreshMetrics;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class AccountController extends Controller
{
    public function index(RefreshMetrics $metrics): AnonymousResourceCollection
    {
        return AccountMetricsResource::collection($metrics->forAccounts(now()->subMinutes(RefreshMetrics::WINDOW_MINUTES)))
            ->additional(['meta' => ['window_minutes' => RefreshMetrics::WINDOW_MINUTES]]);
    }
}
