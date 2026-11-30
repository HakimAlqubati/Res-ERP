<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class EmployeeBranchTransferReportController extends Controller
{
    /**
     * Display the latest employee branch transfers with pagination.
     */
    public function index(): View
    {
        $logsWithPrevious = DB::table('hr_employee_branch_logs')
            ->selectRaw('
                id,
                employee_id,
                branch_id AS to_branch_id,
                LAG(branch_id) OVER (PARTITION BY employee_id ORDER BY start_at ASC, id ASC) AS from_branch_id,
                start_at AS transfer_date
            ');

        $transfers = DB::query()
            ->fromSub($logsWithPrevious, 't')
            ->join('hr_employees as e', function ($join) {
                $join->on('e.id', '=', 't.employee_id')
                    ->whereNull('e.deleted_at');
            })
            ->join('branches as fb', 'fb.id', '=', 't.from_branch_id')
            ->join('branches as tb', 'tb.id', '=', 't.to_branch_id')
            ->whereNotNull('t.from_branch_id')
            ->whereColumn('t.from_branch_id', '!=', 't.to_branch_id')
            ->select([
                't.id',
                'e.employee_no',
                'e.name as employee_name',
                'fb.name as from_branch_name',
                'tb.name as to_branch_name',
                't.transfer_date',
            ])
            ->orderByDesc('t.transfer_date')
            ->orderByDesc('t.id')
            ->paginate(25);

        return view('reports.employee-branch-transfers', compact('transfers'));
    }
}
