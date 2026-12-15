<?php

namespace Tests\Feature\HR;

use App\Filament\Clusters\HRAttendanceReport\Resources\ListEmployeeAdvanceReport;
use App\Models\AdvanceRequest;
use App\Models\EmployeeAdvanceInstallment;
use App\Models\EmployeeApplicationV2;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\TestCase;

class StaffAdvanceActionsTest extends TestCase
{
    protected User $financeUser;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('database.default', 'sqlite');
        Config::set('database.connections.sqlite.database', ':memory:');
        DB::purge('sqlite');

        $this->createMinimalSchema();
        $this->seedFinanceUser();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($this->financeUser);
    }

    protected function createMinimalSchema(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password')->nullable();
            $table->boolean('active')->default(true);
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('guard_name')->default('web');
            $table->timestamps();
        });

        Schema::create('permissions', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('guard_name')->default('web');
            $table->timestamps();
        });

        Schema::create('model_has_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('permission_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
        });

        Schema::create('role_has_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('role_id');
        });

        Schema::create('model_has_roles', function (Blueprint $table) {
            $table->unsignedBigInteger('role_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
        });

        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->boolean('active')->default(true);
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('hr_employee_payment_method', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('code');
            $table->boolean('active')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('hr_employees', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('employee_no')->nullable();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->decimal('salary', 12, 2)->default(5000);
            $table->string('currency')->nullable();
            $table->unsignedBigInteger('payment_method_id')->nullable();
            $table->json('payment_details')->nullable();
            $table->boolean('active')->default(true);
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('hr_employee_applications', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('application_type_id')->default(EmployeeApplicationV2::APPLICATION_TYPE_ADVANCE_REQUEST);
            $table->string('application_type_name')->nullable();
            $table->string('status')->default(EmployeeApplicationV2::STATUS_APPROVED);
            $table->date('application_date')->nullable();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('rejected_by')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->text('rejected_reason')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('hr_advance_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('application_id')->nullable();
            $table->unsignedBigInteger('application_type_id')->nullable();
            $table->string('application_type_name')->nullable();
            $table->unsignedBigInteger('employee_id');
            $table->decimal('advance_amount', 12, 2);
            $table->decimal('monthly_deduction_amount', 12, 2);
            $table->unsignedInteger('number_of_months_of_deduction')->default(1);
            $table->date('date')->nullable();
            $table->date('deduction_starts_from')->nullable();
            $table->date('deduction_ends_at')->nullable();
            $table->text('reason')->nullable();
            $table->string('code')->nullable();
            $table->string('status')->nullable();
            $table->decimal('remaining_total', 12, 2)->default(0);
            $table->unsignedInteger('paid_installments')->default(0);
            $table->unsignedBigInteger('finance_approved_by')->nullable();
            $table->timestamp('finance_approved_at')->nullable();
            $table->unsignedBigInteger('payment_method_id')->nullable();
            $table->json('payment_details')->nullable();
            $table->string('transaction_number')->nullable();
            $table->timestamps();
        });

        Schema::create('hr_employee_advance_installments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('application_id')->nullable();
            $table->unsignedBigInteger('advance_request_id')->nullable();
            $table->decimal('installment_amount', 12, 2);
            $table->decimal('original_amount', 12, 2)->nullable();
            $table->date('due_date');
            $table->unsignedSmallInteger('year')->nullable();
            $table->unsignedTinyInteger('month')->nullable();
            $table->boolean('is_paid')->default(false);
            $table->timestamp('paid_date')->nullable();
            $table->unsignedBigInteger('paid_by')->nullable();
            $table->string('payment_method')->nullable();
            $table->unsignedInteger('sequence')->default(1);
            $table->string('status')->default(EmployeeAdvanceInstallment::STATUS_SCHEDULED);
            $table->unsignedBigInteger('paid_payroll_id')->nullable();
            $table->text('notes')->nullable();
            $table->string('skipped_reason')->nullable();
            $table->string('cancelled_reason')->nullable();
            $table->unsignedBigInteger('cancelled_by')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
        });

        Schema::create('hr_salary_transactions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('payroll_id')->nullable();
            $table->unsignedBigInteger('payroll_run_id')->nullable();
            $table->unsignedBigInteger('employee_id')->nullable();
            $table->string('reference_type')->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('sub_type')->nullable();
            $table->decimal('amount', 12, 2)->default(0);
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('hr_penalty_deductions', function (Blueprint $table) {
            $table->id();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('hr_employee_rewards', function (Blueprint $table) {
            $table->id();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('hr_month_salaries', function (Blueprint $table) {
            $table->id();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('hr_advance_wages', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('employee_id')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('hr_payrolls', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('month');
            $table->string('status')->default('pending');
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('hr_payroll_runs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('month');
            $table->string('status')->default('draft');
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('financial_categories', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('code')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('media', function (Blueprint $table) {
            $table->id();
            $table->morphs('model');
            $table->uuid()->nullable();
            $table->string('collection_name');
            $table->string('name');
            $table->string('file_name');
            $table->string('mime_type')->nullable();
            $table->string('disk')->default('public');
            $table->string('conversions_disk')->nullable();
            $table->unsignedBigInteger('size')->default(0);
            $table->json('manipulations')->nullable();
            $table->json('custom_properties')->nullable();
            $table->json('generated_conversions')->nullable();
            $table->json('responsive_images')->nullable();
            $table->unsignedInteger('order_column')->nullable();
            $table->timestamps();
        });

        Schema::create('settings', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->text('value')->nullable();
            $table->timestamps();
        });

        Schema::create('audits', function (Blueprint $table) {
            $table->id();
            $table->string('user_type')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('event');
            $table->morphs('auditable');
            $table->text('old_values')->nullable();
            $table->text('new_values')->nullable();
            $table->text('url')->nullable();
            $table->ipAddress('ip_address')->nullable();
            $table->string('user_agent')->nullable();
            $table->string('tags')->nullable();
            $table->timestamps();
        });
    }

    protected function seedFinanceUser(): void
    {
        DB::table('roles')->insert([
            'id'         => 16,
            'name'       => 'Finance Manager',
            'guard_name' => 'web',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $userId = DB::table('users')->insertGetId([
            'name'       => 'Finance Tester',
            'email'      => 'finance@example.com',
            'password'   => bcrypt('password'),
            'active'     => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('model_has_roles')->insert([
            'role_id'    => 16,
            'model_type' => User::class,
            'model_id'   => $userId,
        ]);

        $this->financeUser = User::with('roles')->findOrFail($userId);

        DB::table('branches')->insert([
            'id'         => 1,
            'name'       => 'Main Branch',
            'active'     => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    protected function seedEmployee(int $id, string $name): void
    {
        DB::table('hr_employees')->insert([
            'id'          => $id,
            'name'        => $name,
            'employee_no' => 'EMP-' . $id,
            'branch_id'   => 1,
            'salary'      => 5000,
            'active'      => true,
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);
    }

    protected function seedAdvance(
        int $advanceId,
        int $employeeId,
        float $amount,
        int $months,
        string $startMonth,
        ?string $financeApprovedAt = null,
    ): AdvanceRequest {
        $applicationId = DB::table('hr_employee_applications')->insertGetId([
            'employee_id'           => $employeeId,
            'application_type_id'   => EmployeeApplicationV2::APPLICATION_TYPE_ADVANCE_REQUEST,
            'application_type_name' => 'Advance Request',
            'status'                => EmployeeApplicationV2::STATUS_APPROVED,
            'application_date'      => $startMonth,
            'created_at'            => now(),
            'updated_at'            => now(),
        ]);

        $monthly = round($amount / $months, 2);

        DB::table('hr_advance_requests')->insert([
            'id'                            => $advanceId,
            'application_id'                => $applicationId,
            'application_type_id'           => EmployeeApplicationV2::APPLICATION_TYPE_ADVANCE_REQUEST,
            'employee_id'                   => $employeeId,
            'advance_amount'                => $amount,
            'monthly_deduction_amount'      => $monthly,
            'number_of_months_of_deduction' => $months,
            'date'                          => $startMonth,
            'deduction_starts_from'         => $startMonth,
            'deduction_ends_at'             => $startMonth,
            'code'                          => 'ADV-TEST-' . $advanceId,
            'remaining_total'               => $amount,
            'paid_installments'             => 0,
            'finance_approved_by'           => $financeApprovedAt ? $this->financeUser->id : null,
            'finance_approved_at'           => $financeApprovedAt,
            'created_at'                    => now(),
            'updated_at'                    => now(),
        ]);

        return AdvanceRequest::findOrFail($advanceId);
    }

    public function test_table_record_key_uses_primary_key_id_and_resolves_exact_advance(): void
    {
        $this->seedEmployee(10, 'Employee Ten');
        $advanceA = $this->seedAdvance(10, 10, 1000, 2, '2026-01-01', now()->toDateTimeString());
        $advanceB = $this->seedAdvance(25, 10, 2500, 5, '2026-02-01', null);

        $component = Livewire::test(ListEmployeeAdvanceReport::class);
        $page = $component->instance();

        $this->assertSame('10', $page->getTableRecordKey($advanceA));
        $this->assertSame('25', $page->getTableRecordKey($advanceB));
        $this->assertSame($advanceB->id, $page->getTableRecord('25')?->id);
        $this->assertSame($advanceA->id, $page->getTableRecord('10')?->id);
    }

    public function test_approve_and_pay_from_staff_advances_approves_clicked_advance_even_when_employee_id_collides_with_another_advance_id(): void
    {
        // Advance #10 belongs to employee #99 and is ALREADY finance-approved.
        // Advance #25 belongs to employee #10 (so its employee_id == Advance #10's id!) and is PENDING finance approval.
        // Previously, getTableRecordKey returned "10-<appId>" which collided with Advance #10 or returned null.
        $this->seedEmployee(99, 'Employee Ninety Nine');
        $this->seedEmployee(10, 'Employee Ten');

        $alreadyApprovedAdvance = $this->seedAdvance(10, 99, 1000, 2, '2026-01-01', now()->toDateTimeString());
        $pendingAdvance = $this->seedAdvance(25, 10, 1200, 3, '2026-03-01', null);

        Livewire::test(ListEmployeeAdvanceReport::class)
            ->assertActionVisible(TestAction::make('financeApproveAdvanceRequest')->table($pendingAdvance))
            ->assertActionHidden(TestAction::make('financeApproveAdvanceRequest')->table($alreadyApprovedAdvance))
            ->callAction(
                TestAction::make('financeApproveAdvanceRequest')->table($pendingAdvance),
                data: [
                    'advance_amount'                => 1200,
                    'monthly_deduction_amount'      => 400,
                    'number_of_months_of_deduction' => 3,
                    'deduction_starts_from'         => '2026-03-01',
                    'deduction_ends_at'             => '2026-05-31',
                ],
            )
            ->assertHasNoFormErrors();

        $pendingAdvance->refresh();
        $alreadyApprovedAdvance->refresh();

        $this->assertNotNull($pendingAdvance->finance_approved_at);
        $this->assertSame($this->financeUser->id, $pendingAdvance->finance_approved_by);
        $this->assertSame(
            3,
            EmployeeAdvanceInstallment::where('advance_request_id', $pendingAdvance->id)->count()
        );
        $this->assertSame(
            0,
            EmployeeAdvanceInstallment::where('advance_request_id', $alreadyApprovedAdvance->id)->count()
        );
    }

    public function test_installments_modal_displays_exact_clicked_advance_installments_not_another_advance(): void
    {
        // Advance #10 (employee #99) has 2 installments of 500.00.
        // Advance #25 (employee #10 — collides with Advance #10's id!) has 3 installments of 300.00.
        $this->seedEmployee(99, 'Employee Ninety Nine');
        $this->seedEmployee(10, 'Employee Ten');

        $advanceA = $this->seedAdvance(10, 99, 1000, 2, '2026-01-01', now()->toDateTimeString());
        $advanceB = $this->seedAdvance(25, 10, 900, 3, '2026-04-01', now()->toDateTimeString());

        AdvanceRequest::createInstallments(99, 1000, 500, 2, '2026-01-01', $advanceA->application_id, $advanceA->id);
        AdvanceRequest::createInstallments(10, 900, 300, 3, '2026-04-01', $advanceB->application_id, $advanceB->id);

        Livewire::test(ListEmployeeAdvanceReport::class)
            ->mountAction(TestAction::make('installments')->table($advanceB))
            ->assertSchemaStateSet(function (array $state): void {
                $rows = array_values($state['installments'] ?? []);
                $this->assertCount(3, $rows);
                $this->assertSame('300.00', $rows[0]['installment_amount']);
                $this->assertSame('2026-04-30', $rows[0]['due_date']);
                $this->assertSame('2026-06-30', $rows[2]['due_date']);
            })
            ->unmountAction()
            ->mountAction(TestAction::make('installments')->table($advanceA))
            ->assertSchemaStateSet(function (array $state): void {
                $rows = array_values($state['installments'] ?? []);
                $this->assertCount(2, $rows);
                $this->assertSame('500.00', $rows[0]['installment_amount']);
                $this->assertSame('2026-01-31', $rows[0]['due_date']);
                $this->assertSame('2026-02-28', $rows[1]['due_date']);
            });
    }

    public function test_installments_modal_also_displays_legacy_installments_linked_only_by_application_id(): void
    {
        $this->seedEmployee(50, 'Legacy Employee');
        $advance = $this->seedAdvance(77, 50, 600, 2, '2026-05-01', now()->toDateTimeString());

        EmployeeAdvanceInstallment::create([
            'employee_id'        => 50,
            'application_id'     => $advance->application_id,
            'advance_request_id' => null,
            'sequence'           => 1,
            'installment_amount' => 300,
            'original_amount'    => 300,
            'due_date'           => '2026-05-31',
            'is_paid'            => false,
            'status'             => EmployeeAdvanceInstallment::STATUS_SCHEDULED,
        ]);

        Livewire::test(ListEmployeeAdvanceReport::class)
            ->mountAction(TestAction::make('installments')->table($advance))
            ->assertSchemaStateSet(function (array $state): void {
                $rows = array_values($state['installments'] ?? []);
                $this->assertCount(1, $rows);
                $this->assertSame('300.00', $rows[0]['installment_amount']);
            });
    }

    public function test_finance_reject_from_staff_advances_rejects_exact_clicked_advance(): void
    {
        $this->seedEmployee(99, 'Employee Ninety Nine');
        $this->seedEmployee(10, 'Employee Ten');

        $otherAdvance = $this->seedAdvance(10, 99, 1000, 2, '2026-01-01', null);
        $targetAdvance = $this->seedAdvance(25, 10, 1500, 3, '2026-03-01', null);

        Livewire::test(ListEmployeeAdvanceReport::class)
            ->callAction(
                TestAction::make('financeRejectAdvanceRequest')->table($targetAdvance),
                data: [
                    'rejected_reason' => 'Budget exceeded',
                ],
            )
            ->assertHasNoFormErrors();

        $this->assertSame(
            EmployeeApplicationV2::STATUS_REJECTED,
            EmployeeApplicationV2::findOrFail($targetAdvance->application_id)->status
        );
        $this->assertSame(
            EmployeeApplicationV2::STATUS_APPROVED,
            EmployeeApplicationV2::findOrFail($otherAdvance->application_id)->status
        );
    }
}
