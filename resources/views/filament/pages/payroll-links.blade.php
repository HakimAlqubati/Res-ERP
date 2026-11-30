<x-filament-panels::page>
    @push('styles')
        <style>
            .tile-container {
                display: grid;
                grid-template-columns: repeat(auto-fill, minmax(200px, 1fr));
                gap: 1.5rem;
                padding-top: 3rem;
            }

            .tile {
                position: relative;
                background-color: #0d7c66;
                border: 1.5px solid #0d7c66;
                border-radius: 1.5rem;
                display: flex;
                flex-direction: column;
                align-items: center;
                justify-content: center;
                padding: 1rem;
                font-weight: 500;
                font-size: 0.75rem;
                color: #ffffff;
                width: 180px;
                height: 180px;
                transition: all 0.3s ease-in-out;
                opacity: 0;
                transform: translateY(20px);
                animation: fadeInUp 0.6s ease forwards;
                text-decoration: none;
                text-align: center;
                overflow: hidden;
            }

            .tile:hover {
                transform: scale(1.05) translateY(-4px);
                background: #ffffff;
                color: #0d7c66;
                border-color: #0d7c66;
                font-weight: 700;
            }

            .tile svg {
                width: 6.5rem;
                height: 6.5rem;
                color: #ffffff;
                flex-shrink: 0;
                margin-bottom: 0.5rem;
                transition: color 0.3s ease-in-out;
            }

            .tile:hover svg {
                color: #0d7c66;
            }

            .tile-badge {
                position: absolute;
                top: 0.75rem;
                inset-inline-end: 0.75rem;
                background-color: rgba(255, 255, 255, 0.2);
                color: #ffffff;
                font-size: 0.75rem;
                font-weight: 700;
                padding: 0.15rem 0.55rem;
                border-radius: 9999px;
                line-height: 1.25;
                border: 1px solid rgba(255, 255, 255, 0.35);
                transition: all 0.3s ease-in-out;
            }

            .tile:hover .tile-badge {
                background-color: #0d7c66;
                color: #ffffff;
                border-color: #0d7c66;
            }

            @keyframes fadeInUp {
                to {
                    opacity: 1;
                    transform: translateY(0);
                }
            }

            @media (prefers-color-scheme: dark) {
                .tile {
                    background-color: #0d7c66;
                    color: white;
                    border-color: #334155;
                }

                .tile:hover {
                    background: linear-gradient(135deg, #ffffff, #f3f4f6);
                    border-color: #fb923c;
                    color: #0d7c66;
                }

                .tile svg {
                    color: #ffffff;
                }

                .tile:hover svg {
                    color: #0d7c66;
                }
            }

            .fi-header {
                display: none;
            }
        </style>
    @endpush

    <div class="tile-container">
        @foreach ($this->getPayrollLinks() as $link)
            <a href="{{ $link['url'] }}" class="tile" wire:navigate>
                @if (filled($link['badge']))
                    <span class="tile-badge">{{ $link['badge'] }}</span>
                @endif

                @if ($link['icon'])
                    <x-filament::icon :icon="$link['icon']" class="w-10 h-10" />
                @endif

                <span>{{ $link['title'] }}</span>
            </a>
        @endforeach
    </div>
</x-filament-panels::page>
