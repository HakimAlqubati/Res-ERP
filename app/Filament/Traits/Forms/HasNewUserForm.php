<?php

namespace App\Filament\Traits\Forms;

use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Set;
use App\Models\Branch;
use Spatie\Permission\Models\Role as Role;
use App\Models\User;
use App\Models\UserType;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Hash;
use App\Rules\UserBranchCannotBeChanged;
use Illuminate\Validation\Rules\Password;
use Ysfkaya\FilamentPhoneInput\Forms\PhoneInput;
use Ysfkaya\FilamentPhoneInput\PhoneInputNumberType;

trait HasNewUserForm
{

    private static function newUserForm()
    {
        return Fieldset::make()->columnSpanFull()
            ->visible(function (Get $get, $record) {
                if (! is_null($record)) {
                    return true;
                }
                if ($get('account_mode') === 'new_user') {
                    return true;
                }
                return false;
            })
            ->schema([

                Grid::make()->columns(3)->columnSpanFull()->schema([
                    Fieldset::make()->columnSpanFull()->label(__('lang.personal_data'))->schema([
                        TextInput::make('name')->label(__('lang.name'))->required()->unique(ignoreRecord: true),
                        TextInput::make('email')->label(__('lang.email'))->required()->unique(ignoreRecord: true)
                            ->email()->required(),
                        \App\Filament\Forms\Components\PhoneInput::make('phone_number')
                            ->label(__('lang.phone_number'))
                            ->unique(ignoreRecord: true)
                            ->columnSpan(1)
                            // ->required()
                            ->defaultCountry('my') // اليمن كدولة افتراضية
                            ->onlyCountries(['sa', 'ye', 'ae', 'my']) // حصر القائمة في السعودية، اليمن، والإمارات
                            ->countryValidations([
                                'sa' => [
                                    // السعودية: يجب أن يبدأ بـ 5
                                    'starts_with' => ['+9665'],
                                    'length' => 13,
                                ],
                                'my' => [
                                    // ماليزيا: أرقام الجوال تبدأ بـ 1
                                    'starts_with' => ['+601'],
                                    'length' => [12, 13],
                                ],
                                'ye' => [
                                    // اليمن: تحديد دقيق للشركات (77، 73، 71، 70) ومنع أرقام الهاتف الثابت
                                    'starts_with' => ['+96777', '+96773', '+96771', '+96770'],
                                    'length' => 13,
                                ],
                                [],
                            ]),
                        Select::make('gender')
                            ->label(__('lang.gender'))
                            ->options([
                                1 => __('lang.male'),
                                0 => __('lang.female'),
                            ])
                            // ->default(1)
                            ->required(),
                            
                        \Filament\Forms\Components\Checkbox::make('active')
                            ->label(__('lang.active'))
                            ->default(true)
                            ->inline(false),

                        \Filament\Forms\Components\Checkbox::make('can_add_branch_order')
                            ->label(__('lang.can_add_branch_order'))
                            ->default(false)
                            ->inline(false)
                            ->live()
                            ->afterStateUpdated(function ($state, Set $set): void {
                                if (! $state) {
                                    $set('can_send_order_directly_to_store', false);
                                }
                            }),

                        \Filament\Forms\Components\Checkbox::make('can_send_order_directly_to_store')
                            ->label(__('lang.can_send_order_directly_to_store'))
                            ->helperText(__('lang.can_send_order_directly_to_store_hint'))
                            ->default(false)
                            ->inline(false)
                            ->visible(fn (Get $get): bool => (bool) $get('can_add_branch_order'))
                            ->dehydrated(true),

                        Select::make('nationality')
                            ->label(__('lang.nationality'))
                            ->options(getNationalities()) // Loads nationalities from JSON file
                            ->searchable()
                            ->nullable(),
                        Select::make('branch_id')
                            ->label(__('lang.branch'))
                            // ->required()
                            // ->visible(function (Get $get) {
                            //     $roles = $get('roles') ?? [];
                            //     return ! in_array(5, $roles);
                            // })
                            ->live()
                            ->afterStateUpdated(function ($state, callable $set) {
                                // عند تغيير الفرع -> أفرغ قيمة owner_id
                                $set('owner_id', null);
                            })
                            ->searchable()
                            ->rules(fn(?User $record) => $record ? [new UserBranchCannotBeChanged($record)] : [])
                            ->options(function () {
                                // return Branch::selectable()
                                return Branch::query()
                                    ->whereIn('type', [Branch::TYPE_BRANCH, Branch::TYPE_CENTRAL_KITCHEN, Branch::TYPE_RESELLER, Branch::TYPE_POPUP, Branch::TYPE_HQ])
                                    ->select('id', 'name')
                                    ->active()
                                    ->forBranchManager('id')
                                    ->get()
                                    ->pluck('name', 'id');;
                            }),

                        Select::make('extra_branches')
                            ->label(__('lang.extra_branches'))
                            ->multiple()
                            ->searchable()
                            ->preload()
                            ->options(function (Get $get) {
                                $primaryBranchId = $get('branch_id');
                                return Branch::query()
                                    ->whereIn('type', [Branch::TYPE_BRANCH, Branch::TYPE_CENTRAL_KITCHEN, Branch::TYPE_RESELLER, Branch::TYPE_POPUP, Branch::TYPE_HQ])
                                    ->select('id', 'name')
                                    ->active()
                                    ->when($primaryBranchId, fn($q) => $q->where('id', '!=', $primaryBranchId))
                                    ->get()
                                    ->pluck('name', 'id');
                            })
                            ->afterStateHydrated(function (Select $component, ?User $record) {
                                if ($record) {
                                    $component->state(
                                        $record->branches()->pluck('branches.id')->toArray()
                                    );
                                }
                            }),

                    ]),

                ]),

                Checkbox::make('edit_role_and_permissions')
                    ->label(__('lang.edit_role_and_permissions'))
                    ->live()
                    ->visible(fn(string $context): bool => $context === 'edit'),

                Fieldset::make()->columnSpanFull()
                    ->visible(fn(Get $get, string $context): bool => $context === 'create' || $get('edit_role_and_permissions'))

                    ->label(__('lang.set_user_type_and_role'))->schema([
                        Select::make('user_type')
                            ->label(__('lang.user_type'))
                            ->options(function () {
                                return
                                    [0 => __('lang.all')] +
                                    UserType::select('name', 'id')->get()->pluck('name', 'id')->toArray();
                            })
                            ->default(0)
                            ->required()
                            ->live()
                            ->afterStateUpdated(function (Set $set, Get $get, ?string $state, ?\Illuminate\Database\Eloquent\Model $record) {
                                if ($state == 0 && $record) {
                                    $set('roles', $record->roles()->pluck('id')->toArray());
                                } else {
                                    // تفريغ الأدوار عند تغيير النوع لتجنب تعارض الأدوار القديمة مع النوع الجديد
                                    $set('roles', []);
                                }
                            }),
                        // ->afterStateUpdated(function (Set $set, Get $get, ?string $state, ?\Illuminate\Database\Eloquent\Model $record) {
                        //     // استعادة كل الأدوار الأصلية للمستخدم عند اختيار 0
                        //     if ($state == 0 && $record) {
                        //         $set('roles', $record->roles()->pluck('id')->toArray());
                        //     }
                        // }),
                        CheckboxList::make('roles')->required()
                            ->label(__('lang.roles'))
                            ->columns(3)
                            ->relationship(
                                name: 'roles',
                                titleAttribute: 'name',
                                modifyQueryUsing: function (Builder $query, Get $get) {
                                    $userType = $get('user_type');
                                    $query->where('guard_name', 'web'); // عدّل الحارس إذا لزم

                                    if ($userType != 0 && $userType !== null) {
                                        $allowed = getRolesByTypeId($userType) ?? [];
                                        $query->whereIn('id', $allowed);
                                    }
                                }
                            )
                            ->afterStateHydrated(function (CheckboxList $component, $state, Get $get) {
                                $userType = $get('user_type');
                                if ($userType != 0 && $userType !== null && is_array($state)) {
                                    $allowed = getRolesByTypeId($userType) ?? [];
                                    $validState = array_values(array_intersect($state, $allowed));
                                    $component->state($validState);
                                }
                            })
                            ->saveRelationshipsUsing(function ($record, $state) {
                                // إجبار الحفظ على مسح كل الرولز القديمة تماماً، وإبقاء الرولز المحددة فقط 
                                $record->syncRoles($state ?? []);
                            })
                            ->validationAttribute(__('lang.roles'))
                            ->validationMessages([
                                // Error triggered on each item: roles.*.in
                                '*.in'     => __('lang.role_not_valid_for_user_type'),
                                // Fallback if error comes on the whole array
                                'in'       => __('lang.one_role_not_valid'),
                                'array'    => __('lang.roles_list_invalid'),
                                'required' => __('lang.role_required'),
                            ])

                            ->live(),
                    ]),
                Grid::make()->columnSpanFull()->columns(2)->schema([

                    Select::make('owner_id')
                        ->visible(function (Get $get) {
                            if (in_array($get('user_type'), [3, 4])) {
                                return true;
                            }
                        })

                        ->label(__('lang.manager'))
                        ->searchable()
                        ->options(function ($get) {
                            $branchId = $get('branch_id');
                            if (! $branchId) {
                                return [];
                            }

                            return User::where('branch_id', $branchId)->whereIn('user_type', [1, 2, 3,0])
                                ->forBranchManager()
                                ->select('id', 'name')
                                ->pluck('name', 'id');
                        })
                        ->required(fn(Get $get) => in_array((int) $get('user_type'), [3, 4])),

                ]),
                Fieldset::make()->columnSpanFull()->label('')->schema([
                    Grid::make()->columns(2)->columnSpanFull()->schema([
                        setting('password_contains_for') == 'easy_password' ?
                            TextInput::make('password')
                            ->label(__('lang.password'))
                            ->password()
                            ->required(fn(string $context) => $context === 'create')
                            ->reactive()
                            ->dehydrateStateUsing(fn($state) => Hash::make($state))

                            : TextInput::make('password')
                            ->label(__('lang.password'))
                            ->password()
                            ->required(fn(string $context) => $context === 'create')
                            ->reactive()
                            ->dehydrateStateUsing(fn($state) => Hash::make($state))
                            ->rules([
                                'required',
                                'string',
                                Password::min(setting('password_min_length'))
                                    ->mixedCase()
                                    ->numbers()
                                    ->symbols()
                                    ->uncompromised(),
                            ])
                            ->helperText(__('lang.password_requirements', ['min' => setting('password_min_length')])),
                        TextInput::make('password_confirmation')
                            ->password()
                            ->required(fn(string $context) => $context === 'create')
                            ->same('password')
                            ->label(__('lang.confirm_password')),
                    ]),
                ]),
            ]);
    }
}
