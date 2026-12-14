<?php

namespace Tests\Feature\HR;

use App\Enums\HR\Payroll\SalaryTransactionSubType;
use App\Models\AdvanceRequest;
use App\Models\EmployeeAdvanceInstallment;
use App\Models\Payroll;
use App\Models\SalaryTransaction;
use App\Rules\ValidAdvanceRequestDateRule;
use App\Services\HR\Applications\AdvanceRequest\AdvanceInstallmentCancellationService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AdvanceInstallmentCancellationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Config::set('database.default', 'sqlite');
        Config::set('database.connections.sqlite.database', ':memory:');
        DB::purge('sqlite');

        $this->createMinimalSchema();
    }

    protected function createMinimalSchema(): void
    {
        Schema::create('hr_employee_applications', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('employee_id')->nullable();
            $table->string('status')->default('approved');
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('hr_advance_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('application_id')->nullable();
            $table->unsignedBigInteger('employee_id');
            $table->decimal('advance_amount', 12, 2);
            $table->decimal('monthly_deduction_amount', 12, 2);
            $table->unsignedInteger('number_of_months_of_deduction')->default(1);
            $table->date('date')->nullable();
            $table->date('deduction_starts_from')->nullable();
            $table->date('deduction_ends_at')->nullable();
            $table->string('code')->nullable();
            $table->decimal('remaining_total', 12, 2)->default(0);
            $table->unsignedInteger('paid_installments')->default(0);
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

        Schema::create('hr_payrolls', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('month');
            $table->string('status')->default(Payroll::STATUS_PENDING);
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('hr_salary_transactions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('payroll_id')->nullable();
            $table->unsignedBigInteger('payroll_run_id')->nullable();
            $table->unsignedBigInteger('employee_id');
            $table->string('reference_type')->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('sub_type')->nullable();
            $table->decimal('amount', 12, 2)->default(0);
            $table->softDeletes();
            $table->timestamps();
        });
    }

    protected function seedAdvanceWithInstallments(float $amount = 1000.00, int $months = 4, string $startMonth = '2026-01-01'): AdvanceRequest
    {
        $applicationId = DB::table('hr_employee_applications')->insertGetId([
            'employee_id' => 10,
            'status'      => 'approved',
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);

        $advanceId = DB::table('hr_advance_requests')->insertGetId([
            'application_id'                => $applicationId,
            'employee_id'                   => 10,
            'advance_amount'                => $amount,
            'monthly_deduction_amount'      => round($amount / $months, 2),
            'number_of_months_of_deduction' => $months,
            'date'                          => $startMonth,
            'deduction_starts_from'         => $startMonth,
            'deduction_ends_at'             => '2026-04-30',
            'code'                          => 'ADV-TEST-0001',
            'remaining_total'               => $amount,
            'paid_installments'             => 0,
            'created_at'                    => now(),
            'updated_at'                    => now(),
        ]);

        $advance = AdvanceRequest::findOrFail($advanceId);

        AdvanceRequest::createInstallments(
            employeeId: 10,
            totalAmount: $amount,
            monthlyDeductionAmount: round($amount / $months, 2),
            numberOfMonths: $months,
            startMonth: $startMonth,
            applicationId: $applicationId,
            advanceRequestId: $advance->id,
        );

        return $advance->fresh();
    }

    public function test_cancelling_installment_without_payroll_recalculates_remaining_installments_with_rounding(): void
    {
        $advance = $this->seedAdvanceWithInstallments(1000.00, 4, '2026-01-01');
        $first = $advance->installments()->orderBy('sequence')->first();

        $cancelled = $first->cancelAndRecalculate('No salary generated', 99);

        $this->assertSame(EmployeeAdvanceInstallment::STATUS_CANCELLED, $cancelled->status);
        $this->assertSame('No salary generated', $cancelled->cancelled_reason);
        $this->assertSame(99, $cancelled->cancelled_by);
        $this->assertNotNull($cancelled->cancelled_at);

        $remaining = $advance->installments()
            ->where('status', EmployeeAdvanceInstallment::STATUS_SCHEDULED)
            ->orderBy('sequence')
            ->get();

        $this->assertCount(3, $remaining);
        $this->assertEquals(333.33, (float) $remaining[0]->installment_amount);
        $this->assertEquals(333.33, (float) $remaining[1]->installment_amount);
        $this->assertEquals(333.34, (float) $remaining[2]->installment_amount);

        // original_amount must remain preserved
        $this->assertEquals(250.00, (float) $remaining[0]->original_amount);
        $this->assertEquals(250.00, (float) $remaining[1]->original_amount);
        $this->assertEquals(250.00, (float) $remaining[2]->original_amount);

        $advance->refresh();
        $this->assertEquals(1000.00, (float) $advance->remaining_total);
        $this->assertSame(0, (int) $advance->paid_installments);
    }

    public function test_cancelling_installment_after_partial_payment_redistributes_only_unpaid_balance(): void
    {
        $advance = $this->seedAdvanceWithInstallments(1000.00, 4, '2026-01-01');
        $installments = $advance->installments()->orderBy('sequence')->get();

        // Mark 1st installment as paid (250)
        $installments[0]->markPaid(payrollId: 1, paidById: 1);

        // Cancel 2nd installment
        $installments[1]->cancelAndRecalculate('Unpaid leave month', 5);

        $remaining = $advance->installments()
            ->where('status', EmployeeAdvanceInstallment::STATUS_SCHEDULED)
            ->orderBy('sequence')
            ->get();

        $this->assertCount(2, $remaining);
        $this->assertEquals(375.00, (float) $remaining[0]->installment_amount);
        $this->assertEquals(375.00, (float) $remaining[1]->installment_amount);

        $advance->refresh();
        $this->assertEquals(750.00, (float) $advance->remaining_total);
        $this->assertSame(1, (int) $advance->paid_installments);
        $this->assertSame('2026-04-30', (string) $advance->deduction_ends_at);
    }

    public function test_cannot_cancel_installment_when_payroll_exists_for_that_month(): void
    {
        $advance = $this->seedAdvanceWithInstallments(1000.00, 4, '2026-01-01');
        $first = $advance->installments()->orderBy('sequence')->first();

        DB::table('hr_payrolls')->insert([
            'employee_id' => 10,
            'branch_id'   => 1,
            'year'        => 2026,
            'month'       => 1,
            'status'      => Payroll::STATUS_PENDING,
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);

        $service = app(AdvanceInstallmentCancellationService::class);
        $this->assertFalse($service->canCancel($first));

        $this->expectException(ValidationException::class);
        $service->cancel($first, 'Should fail', 1);
    }

    public function test_can_cancel_installment_when_existing_payroll_is_cancelled(): void
    {
        $advance = $this->seedAdvanceWithInstallments(1000.00, 4, '2026-01-01');
        $first = $advance->installments()->orderBy('sequence')->first();

        DB::table('hr_payrolls')->insert([
            'employee_id' => 10,
            'branch_id'   => 1,
            'year'        => 2026,
            'month'       => 1,
            'status'      => Payroll::STATUS_CANCELLED,
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);

        $service = app(AdvanceInstallmentCancellationService::class);
        $this->assertTrue($service->canCancel($first));

        $cancelled = $service->cancel($first, 'Payroll was cancelled', 1);
        $this->assertSame(EmployeeAdvanceInstallment::STATUS_CANCELLED, $cancelled->status);
    }

    public function test_cannot_cancel_installment_linked_to_salary_transaction(): void
    {
        $advance = $this->seedAdvanceWithInstallments(1000.00, 4, '2026-01-01');
        $second = $advance->installments()->orderBy('sequence')->skip(1)->first();

        DB::table('hr_salary_transactions')->insert([
            'payroll_id'     => 1,
            'payroll_run_id' => 1,
            'employee_id'    => 10,
            'reference_type' => EmployeeAdvanceInstallment::class,
            'reference_id'   => $second->id,
            'sub_type'       => SalaryTransactionSubType::EARLY_ADVANCE_INSTALLMENT->value,
            'amount'         => 250.00,
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);

        $service = app(AdvanceInstallmentCancellationService::class);
        $this->assertFalse($service->canCancel($second));

        $this->expectException(ValidationException::class);
        $service->cancel($second, 'Should fail due to early payment link', 1);
    }

    public function test_cannot_cancel_paid_or_already_cancelled_installment(): void
    {
        $advance = $this->seedAdvanceWithInstallments(1000.00, 2, '2026-01-01');
        $first = $advance->installments()->orderBy('sequence')->first();
        $first->markPaid(payrollId: 1, paidById: 1);

        $this->expectException(ValidationException::class);
        $first->cancelAndRecalculate('Already paid', 1);
    }

    public function test_cancelling_last_remaining_installment_updates_remaining_total_to_zero_without_error(): void
    {
        $advance = $this->seedAdvanceWithInstallments(500.00, 1, '2026-01-01');
        $only = $advance->installments()->first();

        $only->cancelAndRecalculate('Cancelled completely', 1);

        $advance->refresh();
        $this->assertEquals(0.00, (float) $advance->remaining_total);
        $this->assertSame(0, (int) $advance->paid_installments);
    }

    public function test_cancelled_installments_are_excluded_from_overdue_and_new_advance_validation(): void
    {
        $advance = $this->seedAdvanceWithInstallments(500.00, 1, '2025-01-01');
        $only = $advance->installments()->first();

        // Before cancellation: past due date => overdue
        $this->assertTrue($only->isOverdue());
        $this->assertSame(1, EmployeeAdvanceInstallment::overdue()->count());

        $only->cancelAndRecalculate('Old cancelled installment', 1);
        $only->refresh();
        $advance->refresh();

        // After cancellation: must NOT be overdue
        $this->assertFalse($only->isOverdue());
        $this->assertSame(0, EmployeeAdvanceInstallment::overdue()->count());
        $this->assertSame(0, AdvanceRequest::overdue()->count());

        // ValidAdvanceRequestDateRule should NOT block a new advance in a different month
        $validator = Validator::make(
            ['date' => '2026-05-01'],
            ['date' => [new ValidAdvanceRequestDateRule(10)]]
        );

        $this->assertFalse($validator->fails());
    }
}
