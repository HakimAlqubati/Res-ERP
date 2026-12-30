<?php

namespace App\Services\Inventory\StockInventory;

use Illuminate\Support\Facades\Cache;

class StockInventoryDraftStore
{
    public const TTL_SECONDS = 21600; // 6 hours

    public function key(string $draftKey, ?int $userId = null): string
    {
        $tenantId = \Spatie\Multitenancy\Models\Tenant::current()?->id ?? 'central';
        $resolvedUserId = $userId ?? auth()->id() ?? 'guest';

        return "stocktake_draft:{$tenantId}:{$resolvedUserId}:{$draftKey}";
    }

    /**
     * @return array{pool: array<int, int>, pages: array<int, array<int, array<string, mixed>>>}
     */
    public function get(string $draftKey, ?int $userId = null): array
    {
        $draft = Cache::get($this->key($draftKey, $userId));

        if (! is_array($draft)) {
            return [
                'pool'  => [],
                'pages' => [],
            ];
        }

        return [
            'pool'  => is_array($draft['pool'] ?? null) ? $draft['pool'] : [],
            'pages' => is_array($draft['pages'] ?? null) ? $draft['pages'] : [],
        ];
    }

    public function has(string $draftKey, ?int $userId = null): bool
    {
        return Cache::has($this->key($draftKey, $userId));
    }

    /**
     * @return array<int, int>
     */
    public function getPool(string $draftKey, ?int $userId = null): array
    {
        return $this->get($draftKey, $userId)['pool'];
    }

    /**
     * Store a fresh product ID pool and reset cached pages.
     *
     * @param array<int, int> $pool
     */
    public function putPool(string $draftKey, array $pool, ?int $userId = null): void
    {
        Cache::put(
            $this->key($draftKey, $userId),
            [
                'pool'  => array_values($pool),
                'pages' => [],
            ],
            self::TTL_SECONDS
        );
    }

    /**
     * Save or remove a single page of rows in the draft.
     *
     * @param array<int, array<string, mixed>> $rows
     */
    public function putPage(string $draftKey, int $page, array $rows, ?int $userId = null): void
    {
        $draft = $this->get($draftKey, $userId);

        if (! empty($rows)) {
            $draft['pages'][$page] = $rows;
        } else {
            unset($draft['pages'][$page]);
        }

        Cache::put($this->key($draftKey, $userId), $draft, self::TTL_SECONDS);
    }

    /**
     * @return array<int, array<string, mixed>>|null
     */
    public function getPage(string $draftKey, int $page, ?int $userId = null): ?array
    {
        $pages = $this->get($draftKey, $userId)['pages'];

        return isset($pages[$page]) && is_array($pages[$page]) ? $pages[$page] : null;
    }

    /**
     * Replace all stored pages while keeping the existing product pool.
     *
     * @param array<int, array<int, array<string, mixed>>> $pages
     */
    public function putPages(string $draftKey, array $pages, ?int $userId = null): void
    {
        $draft = $this->get($draftKey, $userId);
        $draft['pages'] = $pages;

        Cache::put($this->key($draftKey, $userId), $draft, self::TTL_SECONDS);
    }

    /**
     * @return array<int, array<int, array<string, mixed>>>
     */
    public function getAllPages(string $draftKey, ?int $userId = null): array
    {
        return $this->get($draftKey, $userId)['pages'];
    }

    public function forget(string $draftKey, ?int $userId = null): void
    {
        Cache::forget($this->key($draftKey, $userId));
    }
}
