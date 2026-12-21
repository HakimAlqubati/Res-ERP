<?php

namespace App\Services\HR\Dashboard;

use App\DTOs\HR\Dashboard\DashboardFilterDTO;
use App\Models\Branch;
use App\Models\CustomTenantModel;
use App\Support\DashboardCache\WarmableDashboard;

class HrDashboard implements WarmableDashboard
{
    public function __construct(protected DashboardService $service) {}

    public function name(): string
    {
        return 'hr';
    }

    public function module(): ?string
    {
        return CustomTenantModel::MODULE_HR;
    }

    /** Heavy attendance parts only, request counts stay live in the controller. */
    public function build(array $params): array
    {
        $dto = new DashboardFilterDTO(
            branchId: $params['branch_id'] ?? null,
            dateTime: null,
        );

        $attendance = $this->service->getAttendanceSummaries($dto);

        return [
            'attendance_alerts'      => $this->service->getAttendanceAlertCounts($dto),
            'today_attendance'       => $attendance['today_attendance'],
            'last_7_days_attendance' => $attendance['last_7_days_attendance'],
        ];
    }

    /** All branches together, then each branch on its own. */
    public function warmParams(): array
    {
        $branchIds = Branch::where('active', 1)
            ->where('is_hidden', 0)
            ->whereIn('type', [Branch::TYPE_BRANCH, Branch::TYPE_HQ])
            ->pluck('id');

        return collect([['branch_id' => null]])
            ->merge($branchIds->map(fn ($id) => ['branch_id' => (int) $id]))
            ->all();
    }
}
