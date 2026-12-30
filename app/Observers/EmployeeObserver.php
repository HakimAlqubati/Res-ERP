<?php

namespace App\Observers;

use App\Jobs\InitNewEmployeeLeaveBalancesJob;
use App\Models\Employee;
use App\Models\EmployeeBranchLog;
use App\Models\User;
use App\Modules\HR\Leaves\InitEmployeeLeaves\Init;
use App\Modules\HR\Employee\Services\PassportValidationService;
use Exception;
use Illuminate\Support\Facades\Storage;

class EmployeeObserver
{
    public function __construct(
        private readonly PassportValidationService $passportValidationService
    ) {}

    /**
     * Handle the Employee "saving" event.
     */
    public function saving(Employee $employee): void
    {
        $this->normalizeOrderPermissions($employee);
        $this->passportValidationService->validateUniquePassportPerNationality($employee);

        if ($employee->is_ceo) {
            Employee::where('is_ceo', true)
                ->where('id', '!=', $employee->id)
                ->update(['is_ceo' => false]);
        }

        if ($employee->exists && $employee->isDirty('branch_id') && $employee->branch_id) {
            $branch = \App\Models\Branch::find($employee->branch_id);
            if ($branch && $branch->manager_id) {
                $managerEmployee = Employee::where('user_id', $branch->manager_id)->first();
                if ($managerEmployee) {
                    $employee->manager_id = $managerEmployee->id;
                }
            }
        }
    }

    /**
     * Handle the Employee "created" event.
     */
    public function created(Employee $employee): void
    {
        // فقط إذا لم يكن هناك user مرتبط وكان لديه بريد إلكتروني
        // تخطي إنشاء المستخدم إذا كان البريد الإلكتروني فارغاً (مثل حالة الاستيراد من Excel)
        if (!$employee->user_id && !empty($employee->email)) {

            $existingUser = User::where('email', $employee->email)
            ->withTrashed()
            ->first();
            if ($existingUser) { 
                throw new Exception("The email {$employee->email} is already used by another user.");
            }

            // الحصول على user_id الخاص بالمدير
            $managerUserId = Employee::find($employee->manager_id)?->user_id;

            // إعداد البيانات الأساسية
            $userData = [
                'name'          => $employee->name,
                'email'         => $employee->email,
                'branch_id'     => $employee->branch_id,
                'phone_number'  => $employee->phone_number,
                'user_type'     => $employee?->employee_type,
                'nationality'   => $employee?->nationality,
                'gender'               => $employee->gender,
                'password'             => bcrypt('123456'),
                'owner_id'                         => $managerUserId,
                'can_add_branch_order'             => (bool) $employee->can_add_branch_order,
                'can_send_order_directly_to_store' => $employee->canSendOrderDirectlyToStore(),
            ];

            // إذا كان لديه avatar نضيفه
            if ($employee->avatar && Storage::disk('public')->exists($employee->avatar)) {
                $userData['avatar'] = $employee->avatar;
            }

            // إنشاء اليوزر
            $user = User::create($userData);

            if ($user->user_type == 4) {
                $user->assignRole(8);
            }
            // ربط user_id بالموظف
            $employee->user_id = $user->id;
            $employee->save();
        }

        // تهيئة أرصدة الإجازة في الخلفية دون إيقاف المستخدم
        // Initialize leave balances in the background without blocking the user
        // نمرر الـ tenantId صراحةً لضمان عمل الجوب على قاعدة البيانات الصحيحة
        // Explicitly pass tenantId so the job runs on the correct tenant database
         (new Init())->handleForNewEmployee($employee);

        // إنشاء سجل الفرع الأول بناءً على تاريخ الانضمام
        if ($employee->branch_id) {
            $employee->branchLogs()->create([
                'branch_id'  => $employee->branch_id,
                'start_at'   => $employee->join_date ?? now(),
                'end_at'     => null,
                'created_by' => auth()->id(),
            ]);
        }
    }

    /**
     * Handle the Employee "updated" event.
     */
    public function updated(Employee $employee)
    {
        // Access a fresh instance of the related user model to avoid stale relation attributes
        $user = $employee->user()->first();
        if ($user) {
            $managerUserId = Employee::find($employee->manager_id)?->user_id;
            $user->owner_id = $managerUserId;
            // Check if 'email' or 'phone_number' changed
            // if ($employee->isDirty('email')) {
            if ($employee->email) {
                $user->email = $employee->email;
            }
            // }
            // if ($employee->isDirty('phone_number')) {
            $user->phone_number = $employee?->phone_number;


            $user->name = $employee->name;
            $user->branch_id = $employee?->branch_id;


            $user->gender = $employee?->gender;
            $user->active = $employee?->active;

            if (!is_null($employee?->nationality)) {
                $user->nationality = $employee->nationality;
            }
            $user->user_type = $employee?->employee_type;

            if ($employee->avatar && Storage::disk('public')->exists($employee->avatar)) {
                $user->avatar = $employee->avatar;
            }
            // if ($employee->avatar && Storage::disk('s3')->exists($employee->avatar)) {
            //     $user->avatar = $employee->avatar;
            // }

            $user->active = $employee->active ?? 1;
            $user->can_add_branch_order = (bool) $employee->can_add_branch_order;
            $user->can_send_order_directly_to_store = $employee->canSendOrderDirectlyToStore();
            // Save changes to the user model
            $user->save();
        }
    }

    /**
     * Handle the Employee "saved" event.
     */
    public function saved(Employee $employee): void
    {
        // فهرسة الصورة في AWS Rekognition عند الإنشاء أو عند تغيير الصورة
        if ($employee->avatar && ($employee->wasRecentlyCreated || $employee->wasChanged('avatar'))) {
            \App\Services\S3ImageService::indexEmployeeImage($employee->id);
        }

        // تسجيل سجل الفرع عند تغيير branch_id
        // if ($employee->wasChanged('branch_id')) {
        //     // إغلاق السجل السابق للفرع (إن وجد)
        //     $previousBranchLog = $employee->branchLogs()
        //         ->whereNull('end_at')
        //         ->latest()
        //         ->first();

        //     if ($previousBranchLog) {
        //         $previousBranchLog->update(['end_at' => now()]);
        //     }

        //     // إنشاء سجل جديد للفرع الحالي
        //     $employee->branchLogs()->create([
        //         'branch_id'  => $employee->branch_id,
        //         'start_at'   => now(),
        //         'end_at'     => null,
        //         'created_by' => auth()->id(),
        //     ]);
        // }
    }
    /**
     * Handle the Employee "deleted" event.
     */
    public function deleted(Employee $employee): void
    {
        if ($employee->has('user')) {
            $employee->user()->delete();
        }
    }

    /**
     * Handle the Employee "restored" event.
     */
    public function restored(Employee $employee): void
    {
        //
    }

    /**
     * Handle the Employee "force deleted" event.
     */
    public function forceDeleted(Employee $employee): void
    {
        //
    }

    /**
     * Ensure direct-to-store permission cannot remain enabled when branch order creation is disabled.
     */
    private function normalizeOrderPermissions(Employee $employee): void
    {
        if (! $employee->can_add_branch_order) {
            $employee->can_send_order_directly_to_store = false;
        }
    }
}
