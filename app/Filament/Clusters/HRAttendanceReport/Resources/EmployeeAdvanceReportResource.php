<?php

namespace App\Filament\Clusters\HRAttendanceReport\Resources;

use App\Filament\Clusters\HRApplicationsCluster\Resources\EmployeeApplicationResource;
use App\Filament\Clusters\HRAttendanceReport;
use App\Filament\Clusters\HRSalaryCluster;
use Filament\Pages\Enums\SubNavigationPosition;
use Filament\Actions\Action;
use App\Filament\Clusters\HRTaskReport;
use App\Models\AdvanceRequest;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\EmployeeAdvanceInstallment;
use App\Models\EmployeeApplicationV2;
use App\Services\HR\Applications\AdvanceRequest\AdvanceInstallmentCancellationService;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\Summarizers\Summarizer;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class EmployeeAdvanceReportResource extends Resource
{
    protected static ?string $model = AdvanceRequest::class;
    // protected static ?string $slug = 'employee-advance-report';
    protected static string | \BackedEnum | null $navigationIcon = 'heroicon-o-banknotes';

    protected static ?string $cluster = HRSalaryCluster::class;
    protected static ?string $label = 'Staff Advances';
    protected static ?string $pluralLabel = 'Staff Advances';

    protected static ?\Filament\Pages\Enums\SubNavigationPosition $subNavigationPosition = SubNavigationPosition::Top;
    protected static ?int $navigationSort = 3;

    protected static ?string $recordTitleAttribute = 'code';

    protected static bool $isGloballySearchable = true;

    public static function getGloballySearchableAttributes(): array
    {
        return [
            'code',
            'employee.name',
            'employee.employee_no',
        ];
    }

    public static function getGlobalSearchResultTitle(Model $record): string
    {
        /** @var AdvanceRequest $record */
        $code = $record->code ?? ('#' . $record->id);
        $name = $record->employee?->name ?? '';

        return $name ? "{$code} — {$name}" : $code;
    }

    public static function getGlobalSearchResultDetails(Model $record): array
    {
        /** @var AdvanceRequest $record */
        return array_filter([
            __('lang.employee')       => $record->employee?->name,
            __('lang.advance_amount') => $record->advance_amount ? formatMoneyWithCurrency($record->advance_amount) : null,
            __('lang.remaining')      => formatMoneyWithCurrency($record->remaining_total),
        ]);
    }

    public static function getGlobalSearchResultUrl(Model $record): ?string
    {
        return static::getUrl('index', [
            'tableSearch' => $record->code ?? $record->employee?->name,
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->selectable()
            ->paginated([10, 25, 50, 100])
            ->defaultPaginationPageOption(50)
            ->emptyStateHeading(__('lang.no_data'))
            ->striped()
            ->columns([
                TextColumn::make('application_id')
                    ->label('Request ID')
                    ->searchable()->toggleable(isToggledHiddenByDefault: true)
                    ->sortable()
                    ->copyable(),
                TextColumn::make('code')
                    ->label(__('lang.code'))
                    ->searchable()->toggleable(isToggledHiddenByDefault: true)
                    ->sortable()
                    ->copyable(),

                TextColumn::make('employee.branch.name')
                    ->label('Branch')
                    ->searchable()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('employee.employee_no')
                    ->label(__('lang.employee_no'))
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->sortable()
                    ->alignCenter(),

                TextColumn::make('employee.name')
                    ->label(__('lang.employee'))
                    ->searchable()
                    ->sortable()
                    ->wrap()
                    ->limit(20),

                TextColumn::make('date')
                    ->label('Advance Date')
                    ->date('Y-m-d')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                IconColumn::make('is_paid')
                    ->label(__('lang.is_paid'))
                    ->boolean()
                    ->getStateUsing(function ($record) {
                        return $record->is_paid;
                    })
                    ->trueColor('success')
                    ->falseColor('warning')
                    ->alignCenter()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('advance_amount')
                    ->label(__('lang.advance_amount'))
                    ->formatStateUsing(fn($state) => formatMoneyWithCurrency($state))
                    ->sortable()
                    ->summarize([
                        Sum::make()->label('')
                            ->formatStateUsing(fn($state) => formatMoneyWithCurrency($state)),
                    ])
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('number_of_months_of_deduction')
                    ->label(__('lang.months'))
                    ->alignCenter()
                    ->sortable(),

                TextColumn::make('monthly_deduction_amount')
                    ->label(__('lang.monthly_deduction'))
                    ->formatStateUsing(fn($state) => formatMoneyWithCurrency($state))
                    ->summarize([
                        Sum::make()->label('')
                            ->formatStateUsing(fn($state) => formatMoneyWithCurrency($state)),
                    ]),

                TextColumn::make('paid_installments')
                    ->label(__('lang.paid_installments'))
                    ->alignCenter()
                    ->badge()
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->color('success'),

                TextColumn::make('paid_amount')
                    ->label('Paid Amount')
                    ->getStateUsing(fn(AdvanceRequest $record) => $record->paid_amount)
                    ->formatStateUsing(fn($state) => formatMoneyWithCurrency($state))
                    ->alignEnd()
                    ->sortable(query: function (Builder $query, string $direction): Builder {
                        $dir = strtolower($direction) === 'desc' ? 'desc' : 'asc';
                        return $query->orderByRaw("(advance_amount - remaining_total) {$dir}");
                    })
                    ->summarize([
                        Summarizer::make()
                            ->label('')
                            ->using(fn (\Illuminate\Database\Query\Builder $query) => formatMoneyWithCurrency(
                                (float) $query->sum(\Illuminate\Support\Facades\DB::raw('COALESCE(advance_amount, 0) - COALESCE(remaining_total, 0)'))
                            )),
                    ])
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('remaining_total')
                    ->label(__('lang.remaining'))
                    ->formatStateUsing(fn($state) => formatMoneyWithCurrency($state))
                    ->alignEnd()
                    ->color(fn($state) => $state > 0 ? 'danger' : 'success')
                    ->summarize([
                        Sum::make()->label('')
                            ->formatStateUsing(fn($state) => formatMoneyWithCurrency($state)),
                    ]),

                TextColumn::make('deduction_starts_from')
                    ->label(__('lang.deduction_starts'))
                    ->date('M-Y')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: false),

                TextColumn::make('deduction_ends_at')
                    ->label(__('lang.deduction_ends'))
                    ->date('M-Y')
                    ->sortable()
                    ->toggleable(),

                TextColumn::make('reason')
                    ->label('Reason')
                    ->getStateUsing(fn(AdvanceRequest $record) => $record->reason ?? $record->application?->notes)
                    ->searchable()
                    ->limit(30)
                    ->tooltip(fn(AdvanceRequest $record) => $record->reason ?? $record->application?->notes)
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('application.status')
                    ->label('Manager Approval')
                    ->badge()
                    ->formatStateUsing(fn(string $state): string => EmployeeApplicationV2::getStatusLabel($state))
                    ->color(fn(string $state): string => match ($state) {
                        'approved' => 'success',
                        'pending' => 'warning',
                        'rejected' => 'danger',
                        default => 'gray',
                    })
                    ->toggleable(isToggledHiddenByDefault: false),

                TextColumn::make('financeApprovedBy.name')
                    ->label('Finance Approval')
                    ->placeholder(__('lang.pending'))
                    ->badge()
                    ->color(function($record) {
                        if ($record->application?->status === EmployeeApplicationV2::STATUS_REJECTED) {
                            return 'danger';
                        }
                        return $record->finance_approved_at ? 'success' : 'warning';
                    })
                    ->getStateUsing(function($record) {
                        if ($record->application?->status === EmployeeApplicationV2::STATUS_REJECTED) {
                            return __('lang.rejected');
                        }
                        return $record->finance_approved_at
                            ? ($record->financeApprovedBy?->name ?? __('lang.approved'))
                            : __('lang.pending');
                    })
                    ->tooltip(fn($record) => $record->finance_approved_at
                        ? $record->finance_approved_at->format('Y-m-d H:i')
                        : null
                    )
                    ->words(1)
                    ,

             
            ])
            ->deferFilters(true)
            ->filters([
                SelectFilter::make('branch_id')
                    ->label(__('lang.branch'))
                    ->options(fn() => Branch::where('active', 1)->pluck('name', 'id'))
                    ->query(function (Builder $query, array $data): Builder {
                        return $query->when(
                            $data['value'],
                            fn(Builder $query, $value): Builder => $query->whereHas(
                                'employee',
                                fn(Builder $q) => $q->where('branch_id', $value)
                            )
                        );
                    })
                    ->searchable()
                    ->preload()
                    ->columnSpan(2),

                SelectFilter::make('employee_id')
                    ->label(__('lang.employee'))
                    ->relationship('employee', 'name')
                    ->searchable()
                    ->preload()
                    ->columnSpan(2),

                SelectFilter::make('payment_status')
                    ->label(__('lang.payment_status'))
                    ->options(AdvanceRequest::getPaymentStatusOptions())
                    ->query(function (Builder $query, array $data): Builder {
                        return $query->when(
                            $data['value'],
                            fn(Builder $query, $value) => $query->paymentStatus($value)
                        );
                    })
                    ->columnSpan(2),

                Filter::make('deduction_period')
                    ->form([
                        DatePicker::make('deduction_from')
                            ->label(__('lang.deduction_starts')),
                        DatePicker::make('deduction_to')
                            ->label(__('lang.deduction_ends')),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when(
                                $data['deduction_from'],
                                fn(Builder $query, $date): Builder => $query->whereDate('deduction_starts_from', '>=', $date)
                            )
                            ->when(
                                $data['deduction_to'],
                                fn(Builder $query, $date): Builder => $query->whereDate('deduction_ends_at', '<=', $date)
                            );
                    })
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];
                        if ($data['deduction_from'] ?? null) {
                            $indicators[] = __('lang.deduction_starts') . ': ' . $data['deduction_from'];
                        }
                        if ($data['deduction_to'] ?? null) {
                            $indicators[] = __('lang.deduction_ends') . ': ' . $data['deduction_to'];
                        }
                        return $indicators;
                    })
                    ->columnSpan(3)
                    ->columns(2),

                Filter::make('amount_range')
                    ->form([
                        TextInput::make('min_amount')
                            ->label(__('lang.min_amount'))
                            ->numeric(),
                        TextInput::make('max_amount')
                            ->label(__('lang.max_amount'))
                            ->numeric(),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when(
                                $data['min_amount'],
                                fn(Builder $query, $amount): Builder => $query->where('advance_amount', '>=', $amount)
                            )
                            ->when(
                                $data['max_amount'],
                                fn(Builder $query, $amount): Builder => $query->where('advance_amount', '<=', $amount)
                            );
                    })
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];
                        if ($data['min_amount'] ?? null) {
                            $indicators[] = __('lang.min_amount') . ': ' . formatMoneyWithCurrency($data['min_amount']);
                        }
                        if ($data['max_amount'] ?? null) {
                            $indicators[] = __('lang.max_amount') . ': ' . formatMoneyWithCurrency($data['max_amount']);
                        }
                        return $indicators;
                    })
                    ->columnSpan(3)
                    ->columns(2)
                    ->hidden()
                    ,
            ], FiltersLayout::Modal)
            ->filtersFormColumns(6)
            ->filtersFormWidth(Width::SixExtraLarge)
            ->recordActions([
                ActionGroup::make([

                    \App\Filament\Clusters\HRApplicationsCluster\Resources\EmployeeApplicationResource::advanceInstallmentsAction()
                    ->visible(function ($record) {
                        if($record->application->status === EmployeeApplicationV2::STATUS_REJECTED) {
                            return false;
                        }
                        return true;
                    }),
                    EmployeeApplicationResource::exportAdvanceRequestPdf(),
                    EmployeeApplicationResource::financeApproveAdvanceRequest()
                        ->visible(function ($record) {
                            if($record->application->status === EmployeeApplicationV2::STATUS_REJECTED) {
                                return false;
                            }
                            if ((isFinanceManager() || isHR() || isSuperAdmin())
                                && $record?->finance_approved_at === null
                            ) {
                                return true;
                            }
                            return false;
                        }),
                    EmployeeApplicationResource::financeRejectAdvanceRequest()
                        ->visible(function ($record) {
                            if($record->application->status === EmployeeApplicationV2::STATUS_REJECTED) {
                                return false;
                            }
                            if ((isFinanceManager() || isHR() || isSuperAdmin())
                                && $record?->finance_approved_at === null
                            ) {
                                return true;
                            }
                            return false;
                        }),
                    Action::make('defer_installment')
                        ->label(__('lang.defer_installment'))
                        // ->button()
                        ->icon('heroicon-o-clock')
                        ->color('warning')
                        ->schema(function ($record) {
                            $unpaidInstallments = $record->installments()
                                ->where('is_paid', false)
                                ->where('status', EmployeeAdvanceInstallment::STATUS_SCHEDULED)
                                ->orderBy('sequence')
                                ->get();

                            return [
                                Select::make('installment_id')
                                    ->label(__('lang.select_installment'))
                                    ->options(
                                        $unpaidInstallments->mapWithKeys(fn($inst) => [
                                            $inst->id => "#{$inst->sequence} - {$inst->due_date->format('Y-m')} (" . number_format($inst->installment_amount, 2) . ")"
                                        ])
                                    )
                                    ->required()
                                    ->rules([
                                        new \App\Rules\InstallmentPayrollNotGenerated(),
                                    ])
                                    ->native(false),
                                Textarea::make('reason')
                                    ->label(__('lang.reason'))
                                    ->rows(2)
                                    ->placeholder(__('lang.defer_reason_placeholder')),
                            ];
                        })
                        ->action(function (array $data, $record): void {
                            $installment = EmployeeAdvanceInstallment::find($data['installment_id']);

                            if (!$installment) {
                                Notification::make()
                                    ->title(__('lang.error'))
                                    ->body(__('lang.installment_not_found'))
                                    ->danger()
                                    ->send();
                                return;
                            }

                            $newInstallment = $installment->skipAndReschedule($data['reason'] ?? null);

                            Notification::make()
                                ->title(__('lang.success'))
                                ->body(__('lang.installment_deferred_success', [
                                    'old_date' => $installment->due_date->format('Y-m'),
                                    'new_date' => $newInstallment->due_date->format('Y-m'),
                                ]))
                                ->success()
                                ->send();
                        })
                        ->modalHeading(__('lang.defer_installment'))
                        ->modalDescription(__('lang.defer_installment_desc'))
                        ->modalSubmitActionLabel(__('lang.defer'))
                        ->visible(fn($record) => $record->remaining_total > 0 && $record->application?->status === EmployeeApplicationV2::STATUS_APPROVED && $record->finance_approved_by),
                    static::cancelInstallmentAction(),
                ])

            ])
            ->defaultSort('created_at', 'desc');
    }

    protected static function cancelInstallmentAction(): Action
    {
        return Action::make('cancel_installment')
            ->label(__('lang.cancel_installment'))
            ->icon('heroicon-o-x-circle')
            ->color('danger')
            ->modalHeading(__('lang.cancel_installment'))
            ->modalDescription(__('lang.cancel_installment_desc'))
            ->modalSubmitActionLabel(__('lang.cancel_installment'))
            ->schema(fn (AdvanceRequest $record): array => static::cancelInstallmentFormSchema($record))
            ->action(fn (array $data) => static::handleCancelInstallment($data))
            ->visible(fn (AdvanceRequest $record): bool => static::canCancelAnyInstallment($record));
    }

    protected static function cancelInstallmentFormSchema(AdvanceRequest $record): array
    {
        $service = app(AdvanceInstallmentCancellationService::class);

        $cancellableInstallments = $record->installments()
            ->where('is_paid', false)
            ->where('status', EmployeeAdvanceInstallment::STATUS_SCHEDULED)
            ->orderBy('sequence')
            ->get()
            ->filter(fn (EmployeeAdvanceInstallment $inst) => $service->canCancel($inst));

        return [
            Select::make('installment_id')
                ->label(__('lang.select_installment'))
                ->options(
                    $cancellableInstallments->mapWithKeys(fn (EmployeeAdvanceInstallment $inst) => [
                        $inst->id => "#{$inst->sequence} - {$inst->due_date->format('Y-m')} (" . number_format($inst->installment_amount, 2) . ')',
                    ])
                )
                ->required()
                ->native(false),
            Textarea::make('reason')
                ->label(__('lang.reason'))
                ->rows(2)
                ->placeholder(__('lang.cancel_reason_placeholder')),
        ];
    }

    protected static function canCancelAnyInstallment(AdvanceRequest $record): bool
    {
        if (! (isSuperAdmin() || isSystemManager() || isFinanceManager() || isHR())) {
            return false;
        }

        return $record->remaining_total > 0
            && $record->application?->status === EmployeeApplicationV2::STATUS_APPROVED
            && (bool) $record->finance_approved_by
            && $record->installments()
                ->where('is_paid', false)
                ->where('status', EmployeeAdvanceInstallment::STATUS_SCHEDULED)
                ->exists();
    }

    protected static function handleCancelInstallment(array $data): void
    {
        $installment = EmployeeAdvanceInstallment::find($data['installment_id'] ?? null);

        if (! $installment) {
            Notification::make()
                ->title(__('lang.error'))
                ->body(__('lang.installment_not_found'))
                ->danger()
                ->send();
            return;
        }

        try {
            app(AdvanceInstallmentCancellationService::class)->cancel(
                $installment,
                $data['reason'] ?? null,
                auth()->id()
            );

            Notification::make()
                ->title(__('lang.success'))
                ->body(__('lang.installment_cancelled_success'))
                ->success()
                ->send();
        } catch (ValidationException $e) {
            Notification::make()
                ->title(__('lang.error'))
                ->body(collect($e->errors())->flatten()->first() ?? $e->getMessage())
                ->danger()
                ->send();
        }
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListEmployeeAdvanceReport::route('/'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return AdvanceRequest::query()
            ->with(['employee:id,name,employee_no,branch_id', 'employee.branch:id,name', 'application:id,status,notes', 'financeApprovedBy:id,name'])
            ->whereHas('application', function ($query) {
                $query->whereIn('status', [EmployeeApplicationV2::STATUS_APPROVED, EmployeeApplicationV2::STATUS_REJECTED]);
            });
    }

    public static function canViewAny(): bool
    {
        return isSuperAdmin() || isSystemManager() || isFinanceManager() || isHR();
    }
}
