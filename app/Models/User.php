<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;

use App\Models\Traits\HasUserDevices;
use App\Observers\UserObserver;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use App\Traits\Scopes\BranchScope;
use BezhanSalleh\FilamentShield\Traits\HasPanelShield;
use Filament\Models\Contracts\FilamentUser;
use Filament\Notifications\Notification;
use Filament\Panel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Passport\HasApiTokens;
use OwenIt\Auditing\Contracts\Auditable;
use Spatie\Permission\Traits\HasRoles;

#[ObservedBy(UserObserver::class)]
class User extends Authenticatable implements FilamentUser, Auditable
// implements FilamentUser

{
    use HasApiTokens,
        HasFactory,
        Notifiable,
        HasRoles,
        SoftDeletes,
        HasPanelShield,
        // DynamicConnection,
        \OwenIt\Auditing\Auditable,
        BranchScope,
        HasUserDevices;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'id',
        'name',
        'email',
        'password',
        'owner_id',
        'role_id',
        'branch_id',
        'phone_number',
        'avatar',
        'is_employee',
        'user_type',
        'active',
        'gender',
        'nationality',
        'branch_area_id',
        'is_attendance_user',
        'fcm_token',
        'last_seen_at',
        'can_add_branch_order',
        'can_send_order_directly_to_store',
    ];
    protected $auditInclude = [
        'name',
        'email',
        'password',
        'owner_id',
        'role_id',
        'branch_id',
        'phone_number',
        'avatar',
        'is_employee',
        'user_type',
        'active',
        'gender',
        'nationality',
        'branch_area_id',
        'is_attendance_user',
        'fcm_token',
        'can_add_branch_order',
        'can_send_order_directly_to_store',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'email_verified_at'                => 'datetime',
        'can_add_branch_order'             => 'boolean',
        'can_send_order_directly_to_store' => 'boolean',
    ];

    protected $appends                = [
        'managed_stores_ids',
        'is_attendance',
        'avatar_image',
        'can_create_advance',
        'can_create_missed_check_requests'
    ];
    public static $filamentUserColumn = 'is_filament_user'; // The name of a boolean column in your database.

    public static $filamentAdminColumn = 'is_filament_admin'; // The name of a boolean column in your database.

    public static $filamentRolesColumn = 'filament_roles';

    public function canAccessPanel(Panel $panel): bool
    {
        if (! $this->active) {
            return false;
        }

        if ($this->employee && $this->employee->pendingTerminationRequest()->exists()) {
            return false;
        }

        return match ($panel->getId()) {
            'central' => $this->canAccessCentralPanel(),
            'dev' => $this->isDeveloper()
                || $this->canAccessCentralPanel()
                || (app()->isLocal() && $this->isSuperAdmin()),
            default => true,
        };
    }

    public function canAccessCentralPanel(): bool
    {
        if (app(\Spatie\Multitenancy\Contracts\IsTenant::class)::checkCurrent()) {
            return false;
        }

        if (! CustomTenantModel::isCentralHost()) {
            return false;
        }

        if (! $this->active) {
            return false;
        }

        if ($this->employee && $this->employee->pendingTerminationRequest()->exists()) {
            return false;
        }

        return $this->isSuperAdmin();
    }

    public function isDeveloper(): bool
    {
        return in_array($this->email, [
            'hakimahmed123321@gmail.com',
            'adelalqubati12@gmail.com',
        ], true);
    }

    public function manageBranches()
    {
        return $this->hasMany(Branch::class, 'manager_id');
    }
    public function branch()
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }

    /**
     * الفروع الإضافية المرتبطة بالمستخدم عبر جدول branch_user
     */
    public function branches()
    {
        return $this->belongsToMany(Branch::class, 'branch_user')
                    ->withTimestamps();
    }

    /**
     * الفروع المرتبطة بالمستخدم كمساعد طباخ / شيف عبر جدول chef_assistants
     */
    public function chefAssistantBranches()
    {
        return $this->belongsToMany(Branch::class, 'chef_assistants')
                    ->withTimestamps();
    }

    /**
     * كل الفروع (الأساسي + الإضافية) كـ query builder
     */
    public function allBranches()
    {
        return Branch::withoutGlobalScopes()->whereIn('branches.id', $this->all_branch_ids);
    }

    /**
     * مصفوفة بكل IDs الفروع (الأساسي + الإضافية + مساعدي الشيف)
     */
    public function getAllBranchIdsAttribute(): array
    {
        $extraIds = $this->branches()->withoutGlobalScopes()->pluck('branches.id')->toArray();
        $chefIds  = $this->chefAssistantBranches()->withoutGlobalScopes()->pluck('branches.id')->toArray();
        return array_values(array_unique(array_merge(
            array_filter([$this->branch_id]),
            $extraIds,
            $chefIds
        )));
    }

    /**
     * التحقق مما إذا كان المستخدم ينتمي لفرع معين (الفرع الأساسي أو الفروع الإضافية)
     */
    public function belongsToBranch($branchId): bool
    {
        if (empty($branchId)) {
            return false;
        }

        return in_array((int) $branchId, array_map('intval', $this->all_branch_ids), true);
    }

    /**
     * التحقق مما إذا كان الفرع الأساسي أو أي من الفروع الإضافية مطبخاً مركزياً
     */
    public function hasCentralKitchen(): bool
    {
        if ($this->branch?->is_kitchen) {
            return true;
        }

        if ($this->relationLoaded('branches')) {
            return $this->branches->contains(fn ($branch) => (bool) $branch->is_kitchen);
        }

        return $this->branches()
            ->withoutGlobalScopes()
            ->where('branches.type', Branch::TYPE_CENTRAL_KITCHEN)
            ->exists();
    }

    /**
     * جلب أول فرع تصنيعي (مطبخ مركزي) للمستخدم — الأساسي أولاً ثم الإضافية
     */
    public function getCentralKitchenBranch(): ?Branch
    {
        if ($this->branch?->is_kitchen) {
            return $this->branch;
        }

        return $this->branches()
            ->withoutGlobalScopes()
            ->where('branches.type', Branch::TYPE_CENTRAL_KITCHEN)
            ->first();
    }

    /**
     * جلب معرفات جميع الفروع التصنيعية (المطابخ المركزية) المرتبطة بالمستخدم — الأساسي والإضافية
     *
     * @return array<int>
     */
    public function getCentralKitchenBranchIds(): array
    {
        $ids = [];

        if ($this->branch?->is_kitchen) {
            $ids[] = (int) $this->branch->id;
        }

        $extraKitchenIds = $this->branches()
            ->withoutGlobalScopes()
            ->whereNull('branches.deleted_at')
            ->where('branches.type', Branch::TYPE_CENTRAL_KITCHEN)
            ->pluck('branches.id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return array_values(array_unique(array_merge($ids, $extraKitchenIds)));
    }

    /**
     * جلب الفئات التصنيعية المخصصة للفروع التصنيعية للمستخدم عبر مصدر الحقيقة الموحّد
     */
    public function getCentralKitchenCategories(): array
    {
        return app(\App\Services\DefaultManufacturingStoreService::class)
            ->getAssignedManufacturingCategoryIdsForBranches($this->getCentralKitchenBranchIds());
    }

    /**
     * Get the first additional branch managed by this user.
     * (Checks additional branches where manager_id = this user)
     */
    public function getManagedAdditionalBranch(): ?Branch
    {
        return $this->branches()
            ->withoutGlobalScopes()
            ->where('branches.manager_id', $this->id)
            ->first();
    }

    /**
     * هل المستخدم مدير لفرع إضافي (بغض النظر عن الـ role)
     */
    public function isAdditionalBranchManager(): bool
    {
        return $this->branches()
            ->withoutGlobalScopes()
            ->where('branches.manager_id', $this->id)
            ->exists();
    }

    /**
     * جلب الفرع التصنيعي المرتبط بالمستخدم كمساعد شيف (سواء كفرع إضافي أو في جدول مساعدي الشيف)
     */
    public function getChefAssistantManufacturingBranch(): ?Branch
    {
        // 1) البحث في الفروع الإضافية (branch_user) التي تكون معامل تصنيعية والمستخدم مسجل فيها كمساعد شيف
        $branch = $this->branches()
            ->withoutGlobalScopes()
            ->where('branches.type', Branch::TYPE_CENTRAL_KITCHEN)
            ->whereHas('chefAssistants', fn($q) => $q->where('users.id', $this->id))
            ->first();

        if ($branch) {
            return $branch;
        }

        // 2) البحث المباشر في جدول chef_assistants عن أي فرع تصنيعي
        return $this->chefAssistantBranches()
            ->withoutGlobalScopes()
            ->where('branches.type', Branch::TYPE_CENTRAL_KITCHEN)
            ->first();
    }

    /**
     * هل المستخدم مساعد طباخ في فرع تصنيعي؟
     */
    public function isChefAssistantInManufacturingBranch(): bool
    {
        return $this->getChefAssistantManufacturingBranch() !== null;
    }

    public function isChefAssistant(): bool
    {
        return $this->isChefAssistantInManufacturingBranch();
    }

    public function owner()
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function getFirstRoleAttribute()
    {
        return $this->roles->first();
    }

    public function getAvatarImageAttribute()
    {
        // Check if avatar is set and exists on S3
        // if ($this->avatar && Storage::disk('s3')->exists($this->avatar)) {
        //     return Storage::disk('s3')->url($this->avatar);
        // }
        if ($this->avatar && Storage::disk('public')->exists($this->avatar)) {
            if (env('APP_ENV') == 'local') {
                return Storage::disk('public')->url($this->avatar);
            }
            return url('/') .  Storage::disk('public')->url($this->avatar);
        }

        // Ensure the default image exists on the local storage
        $defaultAvatarPath = 'imgs/avatar.png';

        if (Storage::disk('public')->exists($defaultAvatarPath)) {
            return url('/') . Storage::disk('public')->url($defaultAvatarPath);
            return Storage::disk('public')->url($defaultAvatarPath);
        }
        // If file is not found, return a fallback URL
        return asset('imgs/avatar.png');
    }
    public function getAvatarImageAttribute_old()
    {
        $default = 'users/default/avatar.png';
        if (is_null($this->avatar)) {
            return url('/storage') . '/' . $default;
        }
        return url('/storage') . '/' . $this->avatar;
        return storage_path($this->avatar);
    }

    public function employee()
    {
        return $this->hasOne(Employee::class, 'user_id', 'id');
    }

    public function isSuperVisor()
    {
        return in_array(15, $this->roles->pluck('id')->toArray());
    }
    public function isAccountant()
    {
        return in_array(9, $this->roles->pluck('id')->toArray());
    }
    public function isBranchManager()
    {
        // dd(
        //     $this->id,
        //     auth()->user()->roles,
        //     auth()->user()->roles->pluck('id')->toArray()
        // );
        return in_array(7, $this->roles->pluck('id')->toArray());

        if (getCurrentRole() == 7) {
            return true;
        }
        return false;
    }

    public function isBranchManagerOnly(): bool
    {
        return $this->isBranchManager()
            && ! $this->isSuperAdmin()
            && ! $this->isSystemManager()
            && ! $this->isFinanceManager()
            && ! $this->isHR()
            && ! $this->isAccountant()
            && ! $this->isOwner();
    }
    public function isFinanceManager()
    {
        return in_array(16, $this->roles->pluck('id')->toArray());
    }
    public function isOwner()
    {
        return in_array(18, $this->roles->pluck('id')->toArray());
    }
    public function isHR()
    {
        return in_array(19, $this->roles->pluck('id')->toArray());
    }
    public function isSuperAdmin()
    {
        $roleIds = $this->roles->pluck('id')->toArray();
        return in_array(1, $roleIds);
        if (getCurrentRole() == 1) {
            return true;
        }
        return false;
    }
    public function isAttendance()
    {
        $roleIds = $this->roles->pluck('id')->toArray();
        return in_array(17, $roleIds);
        return false;
    }
    public function isSystemManager()
    {
        if (getCurrentRole() == 3) {
            return true;
        }
        return false;
    }
    public function isStoreManager()
    {
        return in_array(5, $this->roles->pluck('id')->toArray()) || isFinanceManager();

        if (getCurrentRole() == 5) {
            return true;
        }
        return false;
    }
    public function isDefaultStoreManager(): bool
    {
        if (!$this->isStoreManager()) {
            return false;
        }

        return $this->allManagedStores()->where('default_store', true)->exists();
    }
    public function isBranchUser()
    {
        return in_array(8, $this->roles->pluck('id')->toArray());
    }
    public function isDriver()
    {
        return in_array(6, $this->roles->pluck('id')->toArray());
    }
    public function isMaintenanceManager()
    {
        if (getCurrentRole() == 14) {
            return true;
        }
        return false;
    }
    public function isStuff()
    {
      return in_array(8, $this->roles->pluck('id')->toArray());

        
        if (in_array(getCurrentRole(), [8, 9, 10, 6])) {
            return true;
        }
        return false;
    }

    public function getIsBranchManagerAttribute() {}

    /**
     * التحقق مما إذا كان المستخدم مخولاً بتحويل الطلب إلى delivered
     * (مدير الفرع مالك الطلبية أو يوزر يتبع للفرع بشكل مباشر أو عبر الفروع الإضافية extra branches)
     */
    public function canDeliverOrder(Order $order): bool
    {
        if ($this->isSuperAdmin() || $this->isSystemManager()) {
            return true;
        }

        // يتبع الفرع بشكل مباشر أو عبر الفروع الإضافية (extra branches) ويكون الطلب تابعاً للفرع
        if (!empty($order->branch_id) && $this->belongsToBranch($order->branch_id)) {
            return true;
        }

        // مدير الفرع مالك الطلبية
        if ($this->isBranchManager()) {
            // مالك الطلبية كـ customer_id
            if ((int) $order->customer_id === (int) $this->id) {
                return true;
            }

            // مدير الفرع المسجل في جدول branches
            if ($order->branch && (int) $order->branch->manager_id === (int) $this->id) {
                return true;
            }

            // أو لديه إدارة لهذا الفرع عبر علاقة manageBranches
            if ($this->manageBranches()->where('branches.id', $order->branch_id)->exists()) {
                return true;
            }
        }

        return false;
    }

    /**
     * التحقق مما إذا كان المستخدم مخولاً بتحويل الطلب إلى ready_for_delivery
     * - إذا كان الطلب تصنيعياً: يجب أن يكون مخزن الطلب تابعاً لفرع تصنيعي، واليوزر إما مدير الفرع أو مساعد شيف فيه.
     * - إذا كان الطلب عادياً: يجب أن يكون المخزن هو المخزن الافتراضي، واليوزر هو أمين المخزن الأساسي أو الإضافي.
     */
    public function canReadyForDelivery(Order $order): bool
    {
        if ($this->isSuperAdmin() || $this->isSystemManager()) { 
            return true;
        }

        // 1. في حال كان الطلب تصنيعياً
        if ($order->type === Order::TYPE_MANUFACTURING) {
            if (empty($order->store_id)) {
                return false;
            }

            $manufacturingBranch = Branch::withoutGlobalScopes()
                ->where(function ($q) {
                    $q->where('type', Branch::TYPE_CENTRAL_KITCHEN);
                })
                ->where('store_id', $order->store_id)
                ->first();

            if (!$manufacturingBranch) {
                return false;
            }

            // مدير الفرع التصنيعي
            if ((int) $manufacturingBranch->manager_id === (int) $this->id) {
                return true;
            }

            // مساعد شيف عبر العلاقة chefAssistants
            if ($manufacturingBranch->chefAssistants()->where('users.id', $this->id)->exists()) {
                return true;
            }

            return false;
        }

        // 2. في حال كان الطلب عادياً (غير تصنيعي)
        $store = $order->store_id ? Store::find($order->store_id) : Store::defaultStore();

        if (!$store || !$store->default_store) {
            return false;
        }

        // أمين المخزن الأساسي أو الإضافي
        return in_array((int) $this->id, array_map('intval', $store->all_storekeeper_ids), true);
    }

    /**
     * التحقق مما إذا كان المستخدم مخولاً بتحويل الطلب إلى in_transit
     * (السائق أو المشرف العام / مدير النظام)
     */
    public function canInTransitOrder(Order $order): bool
    {
        if ($this->isSuperAdmin() || $this->isSystemManager()) {
            return true;
        }

        return $this->isDriver();
    }

    public function canTransitOrder(Order $order): bool
    {
        return $this->canInTransitOrder($order);
    }

    /**
     * التحقق مما إذا كان المستخدم مخولاً باعتماد الطلب (تحويله من pending_approval إلى ordered)
     * (مدير الفرع المعني أو المشرف العام / مدير النظام)
     */
    public function canApproveOrder(Order $order): bool
    {
        if ($this->isSuperAdmin() || $this->isSystemManager()) {
            return true;
        }

        // مدير الفرع المسجل كـ manager_id في جدول branches
        if (!empty($order->branch_id)) {
            $isBranchManagerDirect = Branch::withoutGlobalScopes()
                ->where('id', $order->branch_id)
                ->where('manager_id', $this->id)
                ->exists();

            if ($isBranchManagerDirect) {
                return true;
            }
        }

        // مدير فرع مرتبط بالفرع مباشرة عبر users.branch_id
        if ($this->isBranchManager() && !empty($this->branch_id) && (int) $this->branch_id === (int) $order->branch_id) {
            return true;
        }

        // يدير الفرع عبر علاقة manageBranches
        if (!empty($order->branch_id) && $this->manageBranches()->where('branches.id', $order->branch_id)->exists()) {
            return true;
        }

        // مدير الفرع مالك الطلب كـ customer_id
        if ($this->isBranchManager() && (int) $order->customer_id === (int) $this->id) {
            return true;
        }

        return false;
    }

    /**
     * التحقق مما إذا كان المستخدم مخولاً بإرسال الطلب مباشرةً إلى المخزن (تجاوز اعتماد مدير الفرع).
     * يشترط أن يكون مسموحاً له بإضافة طلبات الفرع أيضاً.
     */
    public function canSendOrderDirectlyToStore(): bool
    {
        return (bool) $this->can_add_branch_order
            && (bool) $this->can_send_order_directly_to_store;
    }



    public function getHasEmployeeAttribute()
    {
        if ($this->employee()->exists()) {
            return true;
        }
        return false;
    }

    public function attendanceDevice()
    {
        return $this->hasOne(AttendanceDevice::class);
    }

    public function scopeActive($query)
    {
        return $query->where('active', 1);
    }

    public function scopeStores($query)
    {
        return $query->whereHas('roles', function ($q) {
            $q->where('id', 5); // Filter users by the selected role
        });
    }

    public function managedStores()
    {
        return $this->hasMany(Store::class, 'storekeeper_id');
    }

    /**
     * المخازن الإضافية التي يديرها المستخدم كأمين مخزن عبر جدول store_user
     */
    public function extraManagedStores()
    {
        return $this->belongsToMany(Store::class, 'store_user')->withTimestamps();
    }

    /**
     * كل المخازن (الأساسي + الإضافية) كـ query builder
     */
    public function allManagedStores()
    {
        return Store::whereIn('id', $this->managed_stores_ids);
    }

    /**
     * مصفوفة بكل IDs المخازن التي يديرها المستخدم (الأساسي + الإضافية)
     */
    public function getManagedStoresIdsAttribute(): array
    {
        $primaryIds = $this->managedStores()->pluck('id')->toArray();
        $extraIds = $this->extraManagedStores()->pluck('stores.id')->toArray();

        return array_values(array_unique(array_merge(
            $primaryIds,
            $extraIds
        )));
    }

    public function routeNotificationForFcm($notification)
    {
        return $this->fcm_token; // Replace with the actual field that stores the user's FCM token
    }

    public function getIsBlockedAttribute()
    {
        $isBlocked = false;
        if (setting('type_reactive_blocked_users') == 'manual') {
            $failedAttempts = LoginAttempt::where('email', $this->email)
                ->where('successful', false)
                ->count();
            if ($failedAttempts >= setting('threshold')) {
                $isBlocked = true;
            }
        }
        return $isBlocked;
    }

    public function getRolesTitleAttribute()
    {
        return $this->roles->pluck('name')->implode(', ');
    }

    public function ownedUsers()
    {
        return $this->hasMany(User::class, 'owner_id');
    }
    public function loginHistories()
    {
        return $this->hasMany(UserLoginHistory::class);
    }
    public function getLastLoginAtAttribute()
    {
        return $this->loginHistories()->latest()->first()?->created_at;
    }

    public function getLastSeenAttribute()
    {
        return $this->last_seen_at?->diffForHumans();
    }

    public function getIsAttendanceAttribute()
    {

        return $this->isAttendance() ?? false;
    }


    public function createLinkedEmployee(array $data = []): ?Employee
    {
        return DB::transaction(function () use ($data) {
            try {
                $managerEmployeeId = $this->owner_id ? \App\Models\User::find($this->owner_id)?->employee?->id : null;

                // إنشاء الموظف الجديد مرتبط باليوزر
                $employee = Employee::create([
                    'name'          => $this->name,             // من اليوزر
                    'email'         => $this->email,            // من اليوزر
                    'phone_number'  => $this->phone_number,     // من اليوزر
                    'branch_id'     => $this->branch_id,        // من اليوزر
                    'user_id'       => $this->id,               // الربط
                    'active'        => 1,
                    'employee_no'   => (Employee::withTrashed()->max('id') ?? 0) + 1,
                    'join_date'     => now(),
                    'job_title'     => $data['job_title'] ?? 'New Employee',
                    'nationality'          => $this->nationality,      // من اليوزر
                    'manager_id'           => $managerEmployeeId,      // من اليوزر
                    'employee_type'        => $this->user_type,        // من اليوزر
                    'can_add_branch_order'             => (bool) ($this->can_add_branch_order ?? false),
                    'can_send_order_directly_to_store' => $this->canSendOrderDirectlyToStore(),
                ]);

                Notification::make()
                    ->title('Employee Created')
                    ->body("Employee {$employee->name} has been created and linked successfully.")
                    ->success()
                    ->send();

                return $employee;
            } catch (\Throwable $e) {
                DB::rollBack();

                Notification::make()
                    ->title('Error')
                    ->body('Failed to create employee: ' . $e->getMessage())
                    ->danger()
                    ->send();

                throw $e;
            }
        });
    }

    /**
     * Get all activities (logs) created by this user.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function activities()
    {
        return $this->hasMany(\Spatie\Activitylog\Models\Activity::class, 'causer_id')
            ->where('causer_type', static::class);
    }

    /**
     * Get the count of activities for this user.
     *
     * @return int
     */
    public function getActivitiesCountAttribute()
    {
        return $this->activities()->count();
    }

    /**
     * Get the last activity date/time for this user.
     *
     * @return \Carbon\Carbon|null
     */
    public function getLastActivityAttribute()
    {
        return $this->activities()->latest('created_at')->first()?->created_at;
    }

    public function getCanCreateAdvanceAttribute()
    {
        if (isStuff()) {
            return setting('can_create_advance', false);
        }
        return true;
    }

    public function getCanCreateMissedCheckRequestsAttribute()
    {
        if (isStuff()) {
            return setting('can_create_missed_check_requests', false);
        }
        return true;
    }

    public function getShortNameAttribute()
    {
        $parts = explode(' ', trim($this->name));
        
        if (count($parts) > 1) {
            return $parts[0] . ' ' . end($parts);
        }

        return $this->name;
    }
}
