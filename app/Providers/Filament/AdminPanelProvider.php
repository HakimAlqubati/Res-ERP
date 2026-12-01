<?php

namespace App\Providers\Filament;

use App\Filament\Clusters\AccountantCluster;
use App\Filament\Clusters\AreaManagementCluster;
use App\Filament\Clusters\FinancialReportsCluster;
use App\Filament\Clusters\HRApplicationsCluster;
use App\Filament\Clusters\HRApplicationsCluster\Resources\EmployeeApplicationResource;
use App\Filament\Clusters\HRAttenanceCluster;
use App\Filament\Clusters\HRAttendanceReport;
use App\Filament\Clusters\HRCircularCluster;
use App\Filament\Clusters\HRCluster;
use App\Filament\Clusters\HrClusteReport;
use App\Filament\Clusters\HRLeaveManagementCluster;
use App\Filament\Clusters\HRSalaryCluster;
use App\Filament\Clusters\HRSalarySettingCluster;
use App\Filament\Clusters\HRServiceRequestCluster;
use App\Filament\Clusters\HRTaskReport;
use App\Filament\Clusters\HRTasksSystem;
use App\Filament\Clusters\HRUserTypeCluster;
use App\Filament\Clusters\InventoryCluster;
use App\Filament\Clusters\InventoryManagementCluster;
use App\Filament\Clusters\InventoryReportCluster;
use App\Filament\Clusters\InventoryReportsCluster;
use App\Filament\Clusters\InventorySettingsCluster;
use App\Filament\Clusters\MainOrdersCluster;
use App\Filament\Clusters\ManufacturingBranchesCluster;
use App\Filament\Clusters\OrderCluster;
use App\Filament\Clusters\OrderCluster\Resources\OrderResource;
use App\Filament\Clusters\OrderReportsCluster;
use App\Filament\Clusters\POSIntegration\POSIntegrationCluster;
use App\Filament\Clusters\ProductUnitCluster;
use App\Filament\Clusters\ReportOrdersCluster;
use App\Filament\Clusters\ResellersCluster;
use App\Filament\Clusters\SettingsCluster;
use App\Filament\Clusters\SettingsCluster\Resources\NotificationSettingResource;
use App\Filament\Clusters\SupplierCluster;
use App\Filament\Clusters\SupplierStoresReportsCluster;
use App\Filament\Pages\Auth\CustomLogin;
use App\Filament\Pages\Dashboard as PagesDashboard;
use App\Filament\Pages\EmployeeRecords;
use App\Filament\Pages\InventoryReportLinks;
use App\Filament\Resources\AppLogs\AppLogResource;
use App\Filament\Resources\AppVersions\AppVersionResource;
use App\Filament\Resources\ApprovalResource;
use App\Filament\Resources\BranchResource;
use App\Filament\Resources\BranchSalesReports\BranchSalesReportResource;
use App\Filament\Resources\FinancialCategories\FinancialCategoryResource;
use App\Filament\Resources\FinancialTransactions\FinancialTransactionResource;
use App\Filament\Resources\HalalLabelReportResource;
use App\Filament\Resources\MonthClosureResource;
use App\Filament\Resources\ProductResource;
use App\Filament\Resources\SettingResource;
// use App\Filament\Resources\Shield\RoleResource;
use App\Filament\Resources\SystemSettingResource;
use App\Filament\Resources\UserResource;
use App\Filament\Resources\UserTypeResource;
use App\Filament\Resources\VisitLogResource;
use App\Http\Middleware\CheckUserActive;
use App\Models\CustomTenantModel;
use App\Models\TenantInvoice;
// use BezhanSalleh\FilamentShield\FilamentShieldPlugin;
use Coolsam\Modules\ModulesPlugin;
use Filament\Enums\ThemeMode;
use Filament\FontProviders\GoogleFontProvider;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationBuilder;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Filament\Pages;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Assets\Css;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Filament\Widgets;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Spatie\Multitenancy\Contracts\IsTenant;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel

            ->brandName('Workbench')
            ->favicon(asset('storage/logo/default.png'))
            ->brandLogo(asset('storage/logo/default.png'))
            ->darkModeBrandLogo(asset('storage/logo/default-wb.png'))
            ->brandLogoHeight('3.0rem')
            ->navigation(function (NavigationBuilder $builder): NavigationBuilder {
                // app(IsTenant::class)::checkCurrent() && app(IsTenant::class)::current()->id
                $currentTenant = app(IsTenant::class)::current();
                if ($currentTenant && ! $currentTenant instanceof CustomTenantModel) {
                    $currentTenant = CustomTenantModel::find($currentTenant->id);
                }

                $group = [];

                if (
                    ($currentTenant && is_array($currentTenant->modules) && in_array(CustomTenantModel::MODULE_HR, $currentTenant->modules))
                    ||
                    is_null($currentTenant)

                ) {
                    $group[] =  NavigationGroup::make(__('menu.hr_ms'))
                        ->items(array_merge(
                            (isSuperAdmin() || isSystemManager() || isBranchManager() || isFinanceManager() || isHR()) ?  HRCluster::getNavigationItems() : [],
                            (isSuperAdmin() || isSystemManager() || isBranchManager() || isFinanceManager() || isMaintenanceManager() || isHR()) ?  HRTasksSystem::getNavigationItems() : [],
                            (isSuperAdmin() || isSystemManager() || isBranchManager() || isFinanceManager() || isMaintenanceManager() || isHR()) ? HRServiceRequestCluster::getNavigationItems() : [],
                            (isSuperAdmin() || isBranchManager() || isSystemManager() || isStuff() || isHR()) ? HRAttenanceCluster::getNavigationItems() : [],
                            (isSuperAdmin() || isSystemManager() || isBranchManager() || isFinanceManager() || isHR()) ? HRAttendanceReport::getNavigationItems() : [],
                            (isSuperAdmin() || isSystemManager() || isBranchManager() || isFinanceManager() || isHR()) ? HRTaskReport::getNavigationItems() : [],
                            (isSuperAdmin() || isSystemManager() || isBranchManager() || isFinanceManager() || isMaintenanceManager() || isHR()) ? HRCircularCluster::getNavigationItems() : [],
                            (isSuperAdmin() || isSystemManager() || isBranchManager() || isFinanceManager()) ? HRSalaryCluster::getNavigationItems() : [],
                            (isSuperAdmin() || isSystemManager() || isBranchManager() || isStuff() || isFinanceManager() || isHR()) ? HRApplicationsCluster::getNavigationItems() : [],
                            // (isSuperAdmin() || isSystemManager()) ? MonthClosureResource::getNavigationItems() : [],
                        ));
                }

                if (
                    ($currentTenant && is_array($currentTenant->modules) && in_array(CustomTenantModel::MODULE_STOCK, $currentTenant->modules))
                    ||
                    is_null($currentTenant)

                ) {

                    $group[] =  NavigationGroup::make(__('menu.supply_and_inventory'))
                        ->items(array_merge(
                            (isSuperAdmin() || isSystemManager() || isBranchManager() || isStoreManager() || isSuperVisor()) ?  MainOrdersCluster::getNavigationItems() : [],
                            (isSuperAdmin() || isSystemManager() || isBranchManager() || isStoreManager() || isSuperVisor()) ?  OrderReportsCluster::getNavigationItems() : [],
                            (isSuperAdmin() || isSystemManager() || isBranchManager() || isStoreManager() || isSuperVisor()) ?  POSIntegrationCluster::getNavigationItems() : [],
                            (isSuperAdmin() || isSystemManager() || isStoreManager() || isSuperVisor() || isFinanceManager()) ?  ResellersCluster::getNavigationItems() : [],
                            (isSuperAdmin() || isSystemManager() || isBranchManager() || isStoreManager() || isSuperVisor()) ?  ManufacturingBranchesCluster::getNavigationItems() : [],
                            (isSuperAdmin() || isSystemManager() || isBranchManager() || isStoreManager()) ?  ProductUnitCluster::getNavigationItems() : [],
                            (isSuperAdmin() || isSystemManager() || isBranchManager() || isStoreManager()) ?  HalalLabelReportResource::getNavigationItems() : [],
                            //  (isSuperAdmin() || isSystemManager() || isBranchManager() || isStoreManager()) ?  ReportOrdersCluster::getNavigationItems(): [], 
                            (isSuperAdmin() || isSystemManager() || isStoreManager() || isSuperVisor() || isAccountant() || isFinanceManager() || isHR()) ?  SupplierCluster::getNavigationItems() : [],
                            (isSuperAdmin() || isSystemManager() || isBranchManager() || isStoreManager()) ?  SupplierStoresReportsCluster::getNavigationItems() : [],
                            (isSuperAdmin() || isSystemManager()) ?  InventoryManagementCluster::getNavigationItems() : [],
                            InventoryReportLinks::canAccess() ?  InventoryReportLinks::getNavigationItems() : [],
                            // InventoryReportLinks::getNavigationItems(),

                        ));
                }

                $financialSystem =  array_merge(
                    $group,
                    [
                        NavigationGroup::make(__('menu.financial_system'))
                            ->items(array_merge(
                                (isSuperAdmin() || isFinanceManager()) ? BranchSalesReportResource::getNavigationItems() : [],
                                (isSuperAdmin() || isFinanceManager()) ? FinancialCategoryResource::getNavigationItems() : [],
                                (isSuperAdmin() || isFinanceManager()) ? FinancialTransactionResource::getNavigationItems() : [],
                                (isSuperAdmin() || isFinanceManager()) ? FinancialReportsCluster::getNavigationItems() : [],
                            )),
                        NavigationGroup::make(__('lang.user_and_roles'))->collapsed(1)
                            ->items(array_merge(
                                (isSuperAdmin() || isSystemManager() || isBranchManager()) ?   UserResource::getNavigationItems() : [],
                                (isSuperAdmin()) ?   HRUserTypeCluster::getNavigationItems() : [],
                                // isSuperAdmin() || isSystemManager() ? RoleResource::getNavigationItems() : []
                            )),
                        NavigationGroup::make(__('lang.branches'))->collapsed(1)
                            ->items(array_merge(
                                (isSuperAdmin() || isSystemManager() || isBranchManager()) ? BranchResource::getNavigationItems() : [],
                                //  ProductResource::getNavigationItems(),
                            )),

                    ]
                );
                $group = $financialSystem;
                if (
                    ($currentTenant && is_array($currentTenant->modules) && in_array(CustomTenantModel::MODULE_HR, $currentTenant->modules))
                    ||
                    is_null($currentTenant) && 1 < 0

                ) {
                    $group =  array_merge(
                        $group,
                        [
                            NavigationGroup::make('Requests of Visits')
                                ->items(array_merge(
                                    (isSuperAdmin() || isSystemManager()) ? ApprovalResource::getNavigationItems() : [],
                                    //  (isSuperAdmin() || isSystemManager() || isBranchManager()) ? VisitLogResource::getNavigationItems(): [] ,
                                )),


                        ]
                    );
                }
                $group =  array_merge(
                    $group,
                    [
                        NavigationGroup::make(__('menu.system_settings'))->collapsed(1)
                            ->items(array_merge(
                                (isSuperAdmin() || isSystemManager() || isFinanceManager() || isHR()) ? SettingResource::getNavigationItems() : [],
                                (isSuperAdmin() || isSystemManager() || isHakimOrAdel()) ? AppVersionResource::getNavigationItems() : [],
                                ((isSuperAdmin() || isSystemManager() || isBranchManager() || isFinanceManager() || isHR()) &&

                                    ($currentTenant && is_array($currentTenant->modules) && in_array(CustomTenantModel::MODULE_HR, $currentTenant->modules))
                                    ||
                                    is_null($currentTenant) && (isSuperAdmin() || isSystemManager() || isBranchManager() || isFinanceManager() || isHR())

                                ) ? HRSalarySettingCluster::getNavigationItems() : [],
                                ((isSuperAdmin() || isSystemManager() || isBranchManager() || isHR())) && (($currentTenant && is_array($currentTenant->modules) && in_array(CustomTenantModel::MODULE_HR, $currentTenant->modules))
                                    ||
                                    is_null($currentTenant)) ? HRLeaveManagementCluster::getNavigationItems() : [],
                                ((isSuperAdmin() || isSystemManager() || isFinanceManager()))
                                    ? NotificationSettingResource::getNavigationItems() : [],
                                isSuperAdmin() ? InventorySettingsCluster::getNavigationItems() : [],

                                (isSuperAdmin() || isSystemManager()) ? AreaManagementCluster::getNavigationItems() : [],
                            )),
                        // NavigationGroup::make(__('menu.area_management'))
                        //     ->items(array_merge(
                        //         (isSuperAdmin() || isSystemManager()) ? AreaManagementCluster::getNavigationItems() : [],
                        //     )),
                        NavigationGroup::make('AppLogs')
                            ->items(array_merge(
                                (isHakimOrAdel()) ? AppLogResource::getNavigationItems() : [],
                            ))
                    ]
                );
                $menu =  $builder->items([
                    NavigationItem::make(__('lang.dashboard'))->hidden(function () {
                        if (getCurrentRole() == 17) {
                            return true;
                        }
                        return false;
                    })
                        ->icon('heroicon-o-home')
                        ->isActiveWhen(fn(): bool => request()->routeIs('filament.admin.pages.dashboard'))
                        ->url(fn(): string => Dashboard::getUrl()),

                ])
                    ->groups(
                        $group
                    );
                return $menu;
            })
            ->id('admin')
            ->default()
            ->path('admin')
            // ->login()
            ->login(CustomLogin::class) 
            ->defaultThemeMode(ThemeMode::System)
            ->colors([
                // 'primary' => Color::Green,
                'danger' => Color::Rose,
                'gray' => Color::Gray,
                'info' => Color::Blue,
                'success' => Color::Emerald,
                'warning' => Color::Orange,
                'primary' => '#03381c',
                // 'primary' => 'rgb(99, 102, 241)'
            ])
            // ->font('Inter', provider: GoogleFontProvider::class)
            ->font('Poppins')
            // ->viteTheme('resources/css/filament/admin/theme.css')
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\\Filament\\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\\Filament\\Pages')
            ->pages([
                // Pages\Dashboard::class,
                PagesDashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\\Filament\\Widgets')
            ->widgets([
                // Widgets\AccountWidget::class,
                // Widgets\FilamentInfoWidget::class, 
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            // ->middleware([
            //     'tenant',
            //     \Spatie\Multitenancy\Http\Middleware\NeedsTenant::class,
            //     \Spatie\Multitenancy\Http\Middleware\EnsureValidTenantSession::class,
            // ])
            // ->middleware(function (Middleware $middleware) {
            //     $middleware
            //         ->group('tenant', [
            //             \Spatie\Multitenancy\Http\Middleware\NeedsTenant::class,
            //             \Spatie\Multitenancy\Http\Middleware\EnsureValidTenantSession::class,
            //         ]);
            // })
            ->authMiddleware([
                Authenticate::class,
                CheckUserActive::class,
            ])
            ->sidebarCollapsibleOnDesktop()
            ->discoverClusters(in: app_path('Filament/Clusters'), for: 'App\\Filament\\Clusters')
            ->plugins([
                // FilamentShieldPlugin::make()
                //     ->gridColumns([
                //         'default' => 1,
                //         'sm' => 2,
                //         'lg' => 3
                //     ])
                //     ->sectionColumnSpan(1)
                //     ->checkboxListColumns([
                //         'default' => 1,
                //         'sm' => 2,
                //         'lg' => 4,
                //     ])
                //     ->resourceCheckboxListColumns([
                //         'default' => 1,
                //         'sm' => 2,
                //     ]),
            ])

            ->assets([
                Css::make('main', public_path('css/app/main.css')),
            ])
            ->spa()
            ->databaseNotifications()
            ->globalSearch()
            // ->databaseNotificationsPolling()
            ->databaseTransactions()
            ->renderHook(
                PanelsRenderHook::TOPBAR_LOGO_AFTER,
                fn(): string =>
                view('filament.partials.current-time')->render()
                //     view('filament.partials.topbar-quick-links')->render(),
                // view('filament.partials.topbar-quick-hints')->render(),
            )
            ->renderHook(
                PanelsRenderHook::TOPBAR_LOGO_AFTER,
                fn(): string =>
                view('filament.partials.quote-ticker')->render()
            )
            ->renderHook(
                PanelsRenderHook::TOPBAR_LOGO_AFTER,
                fn(): string =>
                view('filament.partials.warning-notify')->render()
            )
            ->renderHook(
                PanelsRenderHook::TOPBAR_LOGO_AFTER,
                function (): string {
                    if (! auth()->check() || ! app(IsTenant::class)::checkCurrent()) {
                        return '';
                    }

                    $tenant = app(IsTenant::class)::current();
                    if (! $tenant) {
                        return '';
                    }

                    $invoice = TenantInvoice::getMostUrgentWarningForTenant((int) $tenant->getKey());
                    if (! $invoice) {
                        return '';
                    }

                    return view('filament.partials.tenant-invoice-reminder', [
                        'invoice' => $invoice,
                    ])->render();
                }
            )
            ->renderHook(
                PanelsRenderHook::GLOBAL_SEARCH_AFTER,
                fn(): string =>
                view('filament.partials.fullscreen-toggle')->render()
                //     view('filament.partials.topbar-quick-links')->render(),
                // view('filament.partials.topbar-quick-hints')->render(),
            )
            ->renderHook(
                PanelsRenderHook::GLOBAL_SEARCH_AFTER,
                fn(): string =>
                view('filament.partials.topbar-quick-links')->render(),
                // view('filament.partials.topbar-quick-hints')->render(),
            )
            ->renderHook(
                PanelsRenderHook::GLOBAL_SEARCH_AFTER,
                fn(): string =>
                // view('filament.partials.topbar-quick-links')->render(),
                view('filament.partials.topbar-quick-hints')->render(),
            )
            ->renderHook(
                PanelsRenderHook::SIDEBAR_START, // بداية الشريط الجانبي
                fn(): string => view('filament.partials.sidebar-search')->render()
            )
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn(): \Illuminate\Support\HtmlString => new \Illuminate\Support\HtmlString('<style>
                    /* ========================================================= */
                    /* Readonly & Disabled Fields (Light & Night Mode)           */
                    /* ========================================================= */
                    .fi-input-wrp:has(input[readonly]),
                    .fi-input-wrp:has(input[disabled]),
                    .fi-input-wrp:has(select[disabled]),
                    .fi-input-wrp:has(textarea[readonly]),
                    .fi-input-wrp:has(textarea[disabled]),
                    .fi-input-wrp.fi-disabled,
                    .fi-input-wrp.bg-readonly-gray {
                        background-color: #f1f5f9 !important;
                        border-color: #cbd5e1 !important;
                        cursor: not-allowed !important;
                    }
                    .fi-input-wrp:has(input[readonly]) input,
                    .fi-input-wrp:has(input[disabled]) input,
                    .fi-input-wrp:has(select[disabled]) select,
                    .fi-input-wrp:has(textarea[readonly]) textarea,
                    .fi-input-wrp:has(textarea[disabled]) textarea,
                    .fi-input-wrp.fi-disabled input,
                    .fi-input-wrp.bg-readonly-gray input {
                        background-color: transparent !important;
                        cursor: not-allowed !important;
                        color: #475569 !important;
                    }
                    .fi-input-wrp:has(input[readonly]) .fi-input-wrp-prefix,
                    .fi-input-wrp:has(input[disabled]) .fi-input-wrp-prefix,
                    .fi-input-wrp.fi-disabled .fi-input-wrp-prefix,
                    .fi-input-wrp.bg-readonly-gray .fi-input-wrp-prefix,
                    .fi-input-wrp:has(input[readonly]) .fi-input-wrp-suffix,
                    .fi-input-wrp:has(input[disabled]) .fi-input-wrp-suffix,
                    .fi-input-wrp.fi-disabled .fi-input-wrp-suffix,
                    .fi-input-wrp.bg-readonly-gray .fi-input-wrp-suffix {
                        background-color: transparent !important;
                        color: #64748b !important;
                    }

                    /* Night Mode / Dark Mode */
                    .dark .fi-input-wrp:has(input[readonly]),
                    .dark .fi-input-wrp:has(input[disabled]),
                    .dark .fi-input-wrp:has(select[disabled]),
                    .dark .fi-input-wrp:has(textarea[readonly]),
                    .dark .fi-input-wrp:has(textarea[disabled]),
                    .dark .fi-input-wrp.fi-disabled,
                    .dark .fi-input-wrp.bg-readonly-gray {
                        background-color: #334155 !important;
                        border-color: #475569 !important;
                        box-shadow: none !important;
                        cursor: not-allowed !important;
                    }
                    .dark .fi-input-wrp:has(input[readonly]) input,
                    .dark .fi-input-wrp:has(input[disabled]) input,
                    .dark .fi-input-wrp:has(select[disabled]) select,
                    .dark .fi-input-wrp:has(textarea[readonly]) textarea,
                    .dark .fi-input-wrp:has(textarea[disabled]) textarea,
                    .dark .fi-input-wrp.fi-disabled input,
                    .dark .fi-input-wrp.bg-readonly-gray input {
                        background-color: transparent !important;
                        cursor: not-allowed !important;
                        color: #f8fafc !important;
                        font-weight: 500 !important;
                    }
                    .dark .fi-input-wrp:has(input[readonly]) .fi-input-wrp-prefix,
                    .dark .fi-input-wrp:has(input[disabled]) .fi-input-wrp-prefix,
                    .dark .fi-input-wrp.fi-disabled .fi-input-wrp-prefix,
                    .dark .fi-input-wrp.bg-readonly-gray .fi-input-wrp-prefix,
                    .dark .fi-input-wrp:has(input[readonly]) .fi-input-wrp-suffix,
                    .dark .fi-input-wrp:has(input[disabled]) .fi-input-wrp-suffix,
                    .dark .fi-input-wrp.fi-disabled .fi-input-wrp-suffix,
                    .dark .fi-input-wrp.bg-readonly-gray .fi-input-wrp-suffix {
                        background-color: transparent !important;
                        color: #cbd5e1 !important;
                    }

                    /* ========================================================= */
                    /* Employee Profile Active Tab Indicator (Arrow under word)  */
                    /* ========================================================= */
                    .fi-tab-active-arrow {
                        display: none;
                    }

                    .fi-resource-employees .fi-tabs:not(.fi-page-sub-navigation-tabs) .fi-tabs-item {
                        transition: all 0.2s cubic-bezier(0.4, 0, 0.2, 1);
                    }

                    .fi-resource-employees .fi-tabs:not(.fi-page-sub-navigation-tabs) .fi-tabs-item-label {
                        display: inline-flex !important;
                        flex-direction: column !important;
                        align-items: center !important;
                        justify-content: center !important;
                        line-height: 1.25 !important;
                    }

                    .fi-resource-employees .fi-tabs:not(.fi-page-sub-navigation-tabs) .fi-tabs-item.fi-active .fi-tab-active-arrow,
                    .fi-resource-employees .fi-tabs:not(.fi-page-sub-navigation-tabs) .fi-tabs-item[aria-selected="true"] .fi-tab-active-arrow,
                    .fi-resource-employees .fi-tabs:not(.fi-page-sub-navigation-tabs) .fi-tabs-item[aria-selected="aria-selected"] .fi-tab-active-arrow {
                        display: block !important;
                        width: 10px !important;
                        height: 6px !important;
                        margin-top: 3px !important;
                        color: rgb(var(--primary-600, 3 56 28)) !important;
                        animation: tabArrowBounce 0.2s ease-out !important;
                    }

                    .fi-resource-employees .fi-tabs:not(.fi-page-sub-navigation-tabs) .fi-tabs-item.fi-active .fi-tab-text,
                    .fi-resource-employees .fi-tabs:not(.fi-page-sub-navigation-tabs) .fi-tabs-item[aria-selected="true"] .fi-tab-text,
                    .fi-resource-employees .fi-tabs:not(.fi-page-sub-navigation-tabs) .fi-tabs-item[aria-selected="aria-selected"] .fi-tab-text {
                        color: rgb(var(--primary-600, 3 56 28)) !important;
                        font-weight: 700 !important;
                    }

                    .fi-resource-employees .fi-tabs:not(.fi-page-sub-navigation-tabs) .fi-tabs-item.fi-active,
                    .fi-resource-employees .fi-tabs:not(.fi-page-sub-navigation-tabs) .fi-tabs-item[aria-selected="true"],
                    .fi-resource-employees .fi-tabs:not(.fi-page-sub-navigation-tabs) .fi-tabs-item[aria-selected="aria-selected"] {
                        background-color: rgba(var(--primary-500, 3 56 28), 0.08) !important;
                        border-radius: 0.5rem !important;
                    }

                    .dark .fi-resource-employees .fi-tabs:not(.fi-page-sub-navigation-tabs) .fi-tabs-item.fi-active .fi-tab-active-arrow,
                    .dark .fi-resource-employees .fi-tabs:not(.fi-page-sub-navigation-tabs) .fi-tabs-item[aria-selected="true"] .fi-tab-active-arrow,
                    .dark .fi-resource-employees .fi-tabs:not(.fi-page-sub-navigation-tabs) .fi-tabs-item[aria-selected="aria-selected"] .fi-tab-active-arrow {
                        color: rgb(var(--primary-400, 74 222 128)) !important;
                    }

                    .dark .fi-resource-employees .fi-tabs:not(.fi-page-sub-navigation-tabs) .fi-tabs-item.fi-active .fi-tab-text,
                    .dark .fi-resource-employees .fi-tabs:not(.fi-page-sub-navigation-tabs) .fi-tabs-item[aria-selected="true"] .fi-tab-text,
                    .dark .fi-resource-employees .fi-tabs:not(.fi-page-sub-navigation-tabs) .fi-tabs-item[aria-selected="aria-selected"] .fi-tab-text {
                        color: rgb(var(--primary-400, 74 222 128)) !important;
                    }

                    .dark .fi-resource-employees .fi-tabs:not(.fi-page-sub-navigation-tabs) .fi-tabs-item.fi-active,
                    .dark .fi-resource-employees .fi-tabs:not(.fi-page-sub-navigation-tabs) .fi-tabs-item[aria-selected="true"],
                    .dark .fi-resource-employees .fi-tabs:not(.fi-page-sub-navigation-tabs) .fi-tabs-item[aria-selected="aria-selected"] {
                        background-color: rgba(var(--primary-400, 74 222 128), 0.12) !important;
                    }

                    @keyframes tabArrowBounce {
                        0% {
                            opacity: 0;
                            transform: translateY(-3px);
                        }
                        100% {
                            opacity: 1;
                            transform: translateY(0);
                        }
                    }
                </style>')
            )


            // ->renderHook(
            //     PanelsRenderHook::USER_MENU_BEFORE,
            //     fn() => view('filament.partials.change-password-menu')
            // )

            // ->renderHook(
            //     PanelsRenderHook::GLOBAL_SEARCH_AFTER,
            //     fn(): string =>
            //     // view('filament.partials.topbar-quick-links')->render(),
            //     view('filament.partials.topbar-notification-bell')->render(),
            // )
            // ->renderHook(
            //     PanelsRenderHook::TOPBAR_LOGO_AFTER,
            //     fn(): string =>
            //     // view('filament.partials.topbar-quick-links')->render(),
            //     view('filament.partials.topbar-inventory-reports-link')->render(),
            // )
            // ->renderHook( name: 'panels::topbar.start', hook: fn (): View => view('livewire.credits'), )
        ;
    }
}
