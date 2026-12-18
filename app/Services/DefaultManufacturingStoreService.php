<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Category;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

class DefaultManufacturingStoreService
{
    /**
     * Get the default supplying store for a product (Single Source of Truth).
     */
    public function getDefaultStoreForProduct(Product $product): ?Store
    {
        $category = $product->category;

        if (! $category) {
            return null;
        }

        if ($category->is_manafacturing) {
            $assignedBranch = $this->getExplicitManufacturingBranchForCategory($category);

            if ($assignedBranch) {
                return $assignedBranch->store;
            }

            $fallbackBranch = $this->getFallbackCentralKitchenBranch();

            if ($fallbackBranch) {
                return $fallbackBranch->store;
            }
        }

        return Store::defaultStore();
    }

    /**
     * Resolve the active manufacturing branch explicitly assigned to a product's manufacturing category.
     * Returns null for non-manufacturing categories (e.g. raw materials) or unassigned categories.
     */
    public function getExplicitManufacturingBranchForProduct(Product $product): ?Branch
    {
        $category = $product->category;

        if (! $category) {
            return null;
        }

        return $this->getExplicitManufacturingBranchForCategory($category);
    }

    /**
     * Resolve the active manufacturing branch explicitly assigned to a manufacturing category.
     */
    public function getExplicitManufacturingBranchForCategory(Category $category): ?Branch
    {
        if (! $category->is_manafacturing) {
            return null;
        }

        return $this->activeManufacturingBranchesQuery()
            ->whereHas('manufacturingCategories', function (Builder $query) use ($category) {
                $query->where('categories.id', $category->id);
            })
            ->with('store')
            ->first();
    }

    /**
     * Determine whether a user is forbidden from requesting a product because
     * it belongs to a manufacturing category supplied by one of the user's own branches.
     */
    public function isProductForbiddenForUser(User $user, Product $product): bool
    {
        $supplyingBranch = $this->getExplicitManufacturingBranchForProduct($product);

        if (! $supplyingBranch) {
            return false;
        }

        return in_array($supplyingBranch->id, $user->all_branch_ids);
    }

    /**
     * Get manufacturing category IDs explicitly assigned to the given manufacturing branch IDs.
     *
     * @param  array<int>  $branchIds
     * @return array<int>
     */
    public function getAssignedManufacturingCategoryIdsForBranches(array $branchIds): array
    {
        $branchIds = array_values(array_filter(array_map('intval', $branchIds)));

        if (empty($branchIds)) {
            return [];
        }

        return $this->activeManufacturingBranchesQuery()
            ->whereIn('id', $branchIds)
            ->with('manufacturingCategories:id')
            ->get()
            ->pluck('manufacturingCategories')
            ->flatten()
            ->pluck('id')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Get manufacturing category IDs explicitly assigned to OTHER manufacturing branches
     * (excluding the given branch IDs).
     *
     * @param  array<int>  $excludedBranchIds
     * @return array<int>
     */
    public function getOtherManufacturingBranchesCategoryIds(array $excludedBranchIds = []): array
    {
        $excludedBranchIds = array_values(array_filter(array_map('intval', $excludedBranchIds)));

        return $this->activeManufacturingBranchesQuery()
            ->when(! empty($excludedBranchIds), fn (Builder $query) => $query->whereNotIn('id', $excludedBranchIds))
            ->with('manufacturingCategories:id')
            ->get()
            ->pluck('manufacturingCategories')
            ->flatten()
            ->pluck('id')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Get all manufacturing category IDs explicitly assigned to any active manufacturing branch.
     *
     * @return array<int>
     */
    public function getAllAssignedManufacturingCategoryIds(): array
    {
        return $this->getOtherManufacturingBranchesCategoryIds([]);
    }

    /**
     * Fallback central kitchen branch (no assigned manufacturing categories) with a store.
     */
    protected function getFallbackCentralKitchenBranch(): ?Branch
    {
        return $this->activeManufacturingBranchesQuery()
            ->whereDoesntHave('manufacturingCategories')
            ->with('store')
            ->first();
    }

    /**
     * Base query for active manufacturing branches that have an associated store.
     */
    protected function activeManufacturingBranchesQuery(): Builder
    {
        return Branch::withoutGlobalScopes()
            ->whereNull('branches.deleted_at')
            ->active()
            ->centralKitchens()
            ->whereNotNull('store_id');
    }
}
