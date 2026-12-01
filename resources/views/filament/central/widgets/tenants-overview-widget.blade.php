@php
    use Filament\Support\Icons\Heroicon;

    $cards = [
        [
            'theme' => 'primary',
            'label' => 'Total Tenants',
            'value' => (string) $totalTenants,
            'description' => 'All registered tenants on landlord',
            'icon' => Heroicon::OutlinedBuildingOffice2,
            'url' => $totalTenantsUrl,
        ],
        [
            'theme' => 'primary',
            'label' => 'Active Tenants',
            'value' => (string) $activeTenants,
            'description' => "{$inactiveTenants} inactive",
            'icon' => Heroicon::OutlinedCheckCircle,
            'url' => $activeTenantsUrl,
        ],
        [
            'theme' => 'primary',
            'label' => 'Daily Backups Enabled',
            'value' => (string) $dailyBackupCount,
            'description' => 'Active tenants scheduled at 04:00',
            'icon' => Heroicon::OutlinedCloudArrowUp,
            'url' => $dailyBackupsUrl,
        ],
        [
            'theme' => 'primary',
            'label' => 'Tenant Invoices',
            'value' => (string) $totalInvoices,
            'description' => "{$unpaidInvoices} unpaid",
            'icon' => Heroicon::OutlinedDocumentText,
            'url' => $tenantInvoicesUrl,
        ],
    ];
@endphp

<x-filament-widgets::widget class="wb-central-stats-widget">
    <style>
        .wb-central-stats-widget {
            display: block;
            width: 100%;
        }

        .wb-central-fieldset {
            margin: 0;
            width: 100%;
            border-radius: 0.75rem;
            border: 1px solid #e5e7eb;
            padding: 1rem 1.25rem 1.375rem;
        }

        .wb-central-fieldset > legend {
            margin-inline-start: -0.5rem;
            padding-inline: 0.5rem;
            font-size: 0.875rem;
            font-weight: 500;
            line-height: 1.5rem;
            color: #030712;
        }

        .dark .wb-central-fieldset {
            border-color: rgba(255, 255, 255, 0.1);
        }

        .dark .wb-central-fieldset > legend {
            color: #ffffff;
        }

        .wb-central-kpi-grid {
            display: grid;
            grid-template-columns: minmax(0, 1fr);
            grid-auto-rows: 1fr;
            gap: 1rem;
            place-items: center;
            width: 100%;
        }

        @media (min-width: 640px) {
            .wb-central-kpi-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        @media (min-width: 1024px) {
            .wb-central-kpi-grid {
                grid-template-columns: repeat(4, minmax(0, 1fr));
            }
        }

        .wb-kpi-card {
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            width: 100%;
            max-width: 220px;
            height: 100%;
            min-height: 188px;
            padding: 1.125rem 0.875rem;
            gap: 0.375rem;
            text-align: center;
            text-decoration: none;
            border-radius: 1rem;
            background-color: #0d7c66;
            color: #ffffff;
            border: 1px solid transparent;
            cursor: pointer;
            transition: all 0.2s ease;
        }

        .wb-kpi-card:focus-visible {
            outline: 2px solid #0d7c66;
            outline-offset: 3px;
        }

        .wb-kpi-card-icon {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            margin-bottom: 0.125rem;
        }

        .wb-kpi-card-icon svg {
            width: 3.25rem;
            height: 3.25rem;
            color: #ffffff;
            transition: color 0.2s ease;
        }

        .wb-kpi-card-label {
            margin: 0;
            font-size: 0.95rem;
            font-weight: 700;
            line-height: 1.25;
            color: #ffffff;
            transition: color 0.2s ease;
        }

        .wb-kpi-card-value {
            margin: 0.125rem 0 0;
            font-size: 1.375rem;
            font-weight: 700;
            line-height: 1.1;
            font-variant-numeric: tabular-nums;
            color: #ffffff;
            transition: color 0.2s ease;
        }

        .wb-kpi-card-subtitle {
            margin: 0;
            font-size: 0.75rem;
            font-weight: 500;
            line-height: 1.3;
            color: rgba(255, 255, 255, 0.88);
            overflow-wrap: anywhere;
            transition: color 0.2s ease;
        }

        @media (hover: hover) {
            .wb-kpi-card:hover {
                transform: translateY(-4px);
                border-color: #0d7c66;
                color: #0d7c66;
                background-color: #ffffff;
            }

            .wb-kpi-card:hover .wb-kpi-card-icon svg,
            .wb-kpi-card:hover .wb-kpi-card-label,
            .wb-kpi-card:hover .wb-kpi-card-value,
            .wb-kpi-card:hover .wb-kpi-card-subtitle {
                color: #0d7c66;
            }
        }

        .dark .wb-kpi-card {
            background-color: #0d7c66;
            color: #ffffff;
            border-color: rgba(255, 255, 255, 0.25);
        }

        .dark .wb-kpi-card-icon svg,
        .dark .wb-kpi-card-label,
        .dark .wb-kpi-card-value {
            color: #ffffff;
        }

        .dark .wb-kpi-card-subtitle {
            color: rgba(255, 255, 255, 0.88);
        }

        @media (hover: hover) {
            .dark .wb-kpi-card:hover {
                background-color: rgba(255, 255, 255, 0.08);
                color: #6ee7b7;
                border-color: #0d7c66;
            }

            .dark .wb-kpi-card:hover .wb-kpi-card-icon svg,
            .dark .wb-kpi-card:hover .wb-kpi-card-label,
            .dark .wb-kpi-card:hover .wb-kpi-card-value,
            .dark .wb-kpi-card:hover .wb-kpi-card-subtitle {
                color: #6ee7b7;
            }
        }

        @media (max-width: 639px) {
            .wb-central-fieldset {
                padding: 0.875rem 1rem 1.125rem;
            }

            .wb-kpi-card {
                max-width: 240px;
                min-height: 172px;
            }
        }
    </style>

    <x-filament::fieldset label="Tenants Overview" class="wb-central-fieldset">
        <section class="wb-central-kpi-grid" aria-label="Central tenant metrics">
            @foreach ($cards as $card)
                <a
                    href="{{ $card['url'] }}"
                    wire:navigate
                    @class([
                        'wb-kpi-card',
                        "wb-kpi-card--{$card['theme']}",
                    ])
                >
                    <span class="wb-kpi-card-icon" aria-hidden="true">
                        <x-filament::icon :icon="$card['icon']" />
                    </span>

                    <h2 class="wb-kpi-card-label">{{ $card['label'] }}</h2>

                    <p class="wb-kpi-card-value">{{ $card['value'] }}</p>

                    <p class="wb-kpi-card-subtitle">{{ $card['description'] }}</p>
                </a>
            @endforeach
        </section>
    </x-filament::fieldset>
</x-filament-widgets::widget>
