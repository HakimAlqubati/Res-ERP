<?php

namespace App\Console\Commands;

use App\Enums\Role as RoleEnum;
use App\Models\CustomTenantModel;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Spatie\Multitenancy\Models\Tenant;
use Spatie\Permission\Models\Role;

class CreateSuperAdminUsersCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'user:create-super-admins';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Create 30 super_admin users (test1..test30) for a specific tenant.';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $tenantName = trim((string) $this->ask('Enter the tenant name'));

        if ($tenantName === '') {
            $this->error('Tenant name is required.');
            return self::FAILURE;
        }

        $tenant = CustomTenantModel::where('name', $tenantName)->first();

        if (! $tenant) {
            $this->error("Tenant [{$tenantName}] not found.");
            return self::FAILURE;
        }

        if (! $this->confirm("Are you sure you want to create 30 super_admin users for tenant [{$tenant->name}]?", false)) {
            $this->info('Operation cancelled.');
            return self::SUCCESS;
        }

        $tenant->makeCurrent();

        try {
            $role = Role::firstOrCreate([
                'name' => RoleEnum::SUPER_ADMIN->label(),
                'guard_name' => 'web',
            ]);

            $hashedPassword = Hash::make('test@123');
            $createdCount = 0;

            for ($i = 1; $i <= 30; $i++) {
                $name = "test{$i}";
                $email = "test{$i}@admin.com";

                $user = User::updateOrCreate(
                    ['email' => $email],
                    [
                        'name' => $name,
                        'password' => $hashedPassword,
                        'active' => 1,
                        'role_id' => RoleEnum::SUPER_ADMIN->value,
                    ]
                );

                if (! $user->hasRole($role)) {
                    $user->assignRole($role);
                }

                $createdCount++;
            }

            $this->info("✔ Successfully created/updated {$createdCount} super_admin users for tenant [{$tenant->name}].");
            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error("Failed to create super_admin users: {$e->getMessage()}");
            return self::FAILURE;
        } finally {
            Tenant::forgetCurrent();
        }
    }
}
