<?php

namespace Tests\Feature;

use App\Http\Resources\UserResource;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\Order;
use App\Models\User;
use App\Repositories\Orders\OrderRepository;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use ReflectionMethod;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DirectOrderToStoreTest extends TestCase
{
    use DatabaseTransactions;

    public function test_can_send_order_directly_requires_can_add_branch_order(): void
    {
        $user = new User([
            'can_add_branch_order'             => false,
            'can_send_order_directly_to_store' => true,
        ]);

        $this->assertFalse($user->canSendOrderDirectlyToStore());

        $user->can_add_branch_order = true;

        $this->assertTrue($user->canSendOrderDirectlyToStore());
    }

    public function test_bidirectional_sync_and_normalization_between_user_and_employee(): void
    {
        $suffix = uniqid('direct_order_', true);

        $user = User::create([
            'name'                             => "Worker {$suffix}",
            'email'                            => "worker_{$suffix}@example.com",
            'password'                         => bcrypt('secret123'),
            'active'                           => 1,
            'gender'                           => 1,
            'can_add_branch_order'             => false,
            'can_send_order_directly_to_store' => true,
        ]);

        // Saving with can_add_branch_order=false must normalize direct flag to false
        $this->assertFalse((bool) $user->fresh()->can_send_order_directly_to_store);

        $employee = Employee::withoutEvents(function () use ($user, $suffix) {
            return Employee::create([
                'name'                             => $user->name,
                'email'                            => $user->email,
                'user_id'                          => $user->id,
                'employee_no'                      => 'EMP-' . substr(md5($suffix), 0, 8),
                'active'                           => 1,
                'gender'                           => 1,
                'join_date'                        => now()->toDateString(),
                'can_add_branch_order'             => false,
                'can_send_order_directly_to_store' => false,
            ]);
        });

        // Enabling both on Employee syncs to User
        $employee->update([
            'can_add_branch_order'             => true,
            'can_send_order_directly_to_store' => true,
        ]);

        $user->refresh();
        $this->assertTrue((bool) $user->can_add_branch_order);
        $this->assertTrue((bool) $user->can_send_order_directly_to_store);
        $this->assertTrue($user->canSendOrderDirectlyToStore());

        // Disabling direct flag on User syncs to Employee
        $user->update([
            'can_send_order_directly_to_store' => false,
        ]);

        $employee->refresh();
        $this->assertTrue((bool) $employee->can_add_branch_order);
        $this->assertFalse((bool) $employee->can_send_order_directly_to_store);

        // Enabling on User syncs to Employee
        $user->update([
            'can_send_order_directly_to_store' => true,
        ]);
        $this->assertTrue((bool) $employee->fresh()->can_send_order_directly_to_store);

        // Turning off can_add_branch_order on Employee resets direct flag on both Employee and User
        $employee->update([
            'can_add_branch_order' => false,
        ]);

        $employee->refresh();
        $user->refresh();
        $this->assertFalse((bool) $employee->can_add_branch_order);
        $this->assertFalse((bool) $employee->can_send_order_directly_to_store);
        $this->assertFalse((bool) $user->can_add_branch_order);
        $this->assertFalse((bool) $user->can_send_order_directly_to_store);
    }

    public function test_order_repository_resolves_initial_status_for_direct_and_regular_workers(): void
    {
        $repository = new OrderRepository(new Order());
        $method = new ReflectionMethod(OrderRepository::class, 'resolveInitialOrderStatus');
        $method->setAccessible(true);

        $regularWorker = new User([
            'can_add_branch_order'             => true,
            'can_send_order_directly_to_store' => false,
        ]);

        $directWorker = new User([
            'can_add_branch_order'             => true,
            'can_send_order_directly_to_store' => true,
        ]);

        $disabledBranchOrderWorker = new User([
            'can_add_branch_order'             => false,
            'can_send_order_directly_to_store' => true,
        ]);

        $this->assertSame(Order::PENDING_APPROVAL, $method->invoke($repository, $regularWorker, false));
        $this->assertSame(Order::ORDERED, $method->invoke($repository, $directWorker, false));
        $this->assertSame(Order::PENDING_APPROVAL, $method->invoke($repository, $disabledBranchOrderWorker, false));
        $this->assertSame(Order::ORDERED, $method->invoke($repository, $regularWorker, true));
    }

    public function test_user_resource_exposes_can_send_order_directly_to_store(): void
    {
        $user = new User([
            'name'                             => 'Resource Test User',
            'email'                            => 'resource_test@example.com',
            'can_add_branch_order'             => true,
            'can_send_order_directly_to_store' => true,
        ]);

        $role = new Role();
        $role->id = 8;
        $role->name = 'Branch User';
        $user->setRelation('roles', collect([$role]));
        $user->setRelation('branch', null);
        $user->setRelation('employee', null);

        $payload = (new UserResource($user))->toArray(Request::create('/'));

        $this->assertArrayHasKey('can_send_order_directly_to_store', $payload);
        $this->assertTrue($payload['can_send_order_directly_to_store']);
    }
}
