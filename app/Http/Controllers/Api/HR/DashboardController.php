<?php

namespace App\Http\Controllers\Api\HR;

use App\DTOs\HR\Dashboard\DashboardFilterDTO;
use App\Http\Controllers\Controller;
use App\Services\HR\Dashboard\DashboardCacheService;
use App\Services\HR\Dashboard\DashboardService;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function __construct(
        protected DashboardService $dashboardService,
        protected DashboardCacheService $dashboardCacheService,
    ) {}

    /**
     * Get HR Dashboard Summary
     * - Pending requests counts
     * - Maintenance alerts
     * - Today's Staff Attendance by branch
     * - Last 7 days Attendance by branch
     */
    public function index(Request $request)
    {
        $dto = DashboardFilterDTO::fromRequest($request);

        $data = $this->dashboardCacheService->rememberDashboard(
            $dto,
            fn (): array => $this->dashboardService->getDashboardData($dto)
        );

        return response()->json([
            'success' => true,
            'data' => $data,
        ]);
    }
}
