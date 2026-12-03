<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\AnalyticsRequest;
use App\Http\Responses\ApiResponse;
use App\Services\AnalyticsService;
use App\Support\OwnerFilter;
use Illuminate\Http\JsonResponse;

class AnalyticsController extends Controller
{
    public function index(AnalyticsRequest $request, AnalyticsService $analytics): JsonResponse
    {
        return ApiResponse::success(
            $analytics->report(
                (string) $request->validated('range', 'month'),
                $request->validated('from'),
                $request->validated('to'),
                $request->validated('intervention_type_id') !== null ? (int) $request->validated('intervention_type_id') : null,
                OwnerFilter::resolve($request),
            ),
            'Analytics retrieved successfully.',
        );
    }
}
