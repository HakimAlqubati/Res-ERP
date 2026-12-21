<?php

namespace App\Http\Controllers\Api\HR;

use App\Http\Controllers\Controller;
use App\DTOs\HR\Dashboard\DashboardFilterDTO;
use App\Services\HR\Dashboard\DashboardService;
use App\Services\HR\Dashboard\HrDashboard;
use App\Support\DashboardCache\DashboardCache;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function __construct(
        protected DashboardService $dashboardService
    ) {}

    /**
     * Get HR Dashboard Summary
     * - Pending requests counts
     * - Today's Staff Attendance by branch
     * - Last 7 days Attendance by branch
     */
    public function index(Request $request)
    {
        $dto = DashboardFilterDTO::fromRequest($request);

        // Today's view: heavy attendance parts from cache, request counts live.
        if (! $dto->dateTime || $dto->dateTime->isToday()) {
            $cached = DashboardCache::get(app(HrDashboard::class), ['branch_id' => $dto->branchId]);

            return response()->json([
                'success' => true,
                'data' => [
                    'pending_requests'       => array_merge($this->dashboardService->getRequestCounts($dto), $cached['attendance_alerts']),
                    'maintenance_alerts'     => $this->dashboardService->getMaintenanceAlerts($dto),
                    'today_attendance'       => $cached['today_attendance'],
                    'last_7_days_attendance' => $cached['last_7_days_attendance'],
                ],
            ]);
        }

        $pendingCounts = $this->dashboardService->getPendingCounts($dto);
        $attendanceData = $this->dashboardService->getAttendanceSummaries($dto);
        $maintenanceAlerts = $this->dashboardService->getMaintenanceAlerts($dto);

        return response()->json([
            'success' => true,
            'data' => [
                'pending_requests'       => $pendingCounts,
                'maintenance_alerts'     => $maintenanceAlerts,
                'today_attendance'       => $attendanceData['today_attendance'],
                'last_7_days_attendance' => $attendanceData['last_7_days_attendance'],
            ]
        ]);
    }
}
