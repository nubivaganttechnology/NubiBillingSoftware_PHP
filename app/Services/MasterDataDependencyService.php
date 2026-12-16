<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class MasterDataDependencyService
{
    /**
     * Check if a business type can be safely deleted.
     */
    public function validateBusinessTypeDeletion(string $id): void
    {
        // 1. Check if any business uses this business type
        $businessCount = DB::table('businesses')
            ->where('is_deleted', 0)
            ->where(function ($query) use ($id) {
                $query->where('payload->fields->businessTypeId', $id)
                    ->orWhere('payload->fields->businessTypeId', str_replace('BT-', '', $id))
                    ->orWhere('business_id', $id);
            })
            ->count();

        if ($businessCount > 0) {
            throw ValidationException::withMessages([
                'deletion' => ["Cannot delete Business Type '$id' because it is in use by $businessCount active business account(s). You can deactivate it instead."],
            ]);
        }
    }

    /**
     * Check if an outlet type can be safely deleted.
     */
    public function validateOutletTypeDeletion(string $id): void
    {
        // Check if any outlet uses this outlet type
        $outletCount = DB::table('outlets')
            ->where('is_deleted', 0)
            ->where(function ($query) use ($id) {
                $query->where('payload->fields->outletTypeId', $id)
                    ->orWhere('payload->fields->outletTypeId', str_replace('BST-', '', $id))
                    ->orWhere('payload->fields->businessSubTypeId', $id);
            })
            ->count();

        if ($outletCount > 0) {
            throw ValidationException::withMessages([
                'deletion' => ["Cannot delete Outlet Type '$id' because it is in use by $outletCount active outlet(s). You can deactivate it instead."],
            ]);
        }
    }

    /**
     * Check if a product category can be safely deleted.
     */
    public function validateCategoryDeletion(string $id): void
    {
        // 1. Check if any subcategory belongs to this category
        $subCount = DB::table('product_subcategories')
            ->where('is_deleted', 0)
            ->where(function ($query) use ($id) {
                $query->where('category_id', $id)
                    ->orWhere('payload->fields->categoryId', $id);
            })
            ->count();

        if ($subCount > 0) {
            throw ValidationException::withMessages([
                'deletion' => ["Cannot delete Category '$id' because $subCount subcategory/subcategories depend on it. Please delete or reassign them first, or deactivate this category."],
            ]);
        }

        // 2. Check central product master
        $productCount = DB::table('central_product_master_verified')
            ->where('is_deleted', 0)
            ->where(function ($query) use ($id) {
                $query->where('payload->fields->categoryId', $id);
            })
            ->count();

        if ($productCount > 0) {
            throw ValidationException::withMessages([
                'deletion' => ["Cannot delete Category '$id' because $productCount verified product(s) are associated with it. You can deactivate it instead."],
            ]);
        }

        // 3. Check business products table
        if (DB::getSchemaBuilder()->hasTable('products')) {
            $localProdCount = DB::table('products')
                ->where('is_deleted', 0)
                ->where(function ($query) use ($id) {
                    $query->where('payload->fields->categoryId', $id);
                })
                ->count();

            if ($localProdCount > 0) {
                throw ValidationException::withMessages([
                    'deletion' => ["Cannot delete Category '$id' because $localProdCount product(s) in inventory reference it. You can deactivate it instead."],
                ]);
            }
        }
    }

    /**
     * Check if a product subcategory can be safely deleted.
     */
    public function validateSubcategoryDeletion(string $id): void
    {
        // Check central product master
        $productCount = DB::table('central_product_master_verified')
            ->where('is_deleted', 0)
            ->where(function ($query) use ($id) {
                $query->where('payload->fields->subcategoryId', $id);
            })
            ->count();

        if ($productCount > 0) {
            throw ValidationException::withMessages([
                'deletion' => ["Cannot delete Subcategory '$id' because $productCount verified product(s) depend on it. You can deactivate it instead."],
            ]);
        }

        if (DB::getSchemaBuilder()->hasTable('products')) {
            $localProdCount = DB::table('products')
                ->where('is_deleted', 0)
                ->where(function ($query) use ($id) {
                    $query->where('payload->fields->subcategoryId', $id);
                })
                ->count();

            if ($localProdCount > 0) {
                throw ValidationException::withMessages([
                    'deletion' => ["Cannot delete Subcategory '$id' because $localProdCount product(s) in inventory reference it. You can deactivate it instead."],
                ]);
            }
        }
    }

    /**
     * Check if a brand can be safely deleted.
     */
    public function validateBrandDeletion(string $id): void
    {
        // Check central product master
        $productCount = DB::table('central_product_master_verified')
            ->where('is_deleted', 0)
            ->where(function ($query) use ($id) {
                $query->where('payload->fields->brandId', $id);
            })
            ->count();

        if ($productCount > 0) {
            throw ValidationException::withMessages([
                'deletion' => ["Cannot delete Brand '$id' because $productCount verified product(s) reference it. You can deactivate it instead."],
            ]);
        }

        if (DB::getSchemaBuilder()->hasTable('products')) {
            $localProdCount = DB::table('products')
                ->where('is_deleted', 0)
                ->where(function ($query) use ($id) {
                    $query->where('payload->fields->brandId', $id);
                })
                ->count();

            if ($localProdCount > 0) {
                throw ValidationException::withMessages([
                    'deletion' => ["Cannot delete Brand '$id' because $localProdCount product(s) in inventory reference it. You can deactivate it instead."],
                ]);
            }
        }
    }

    public function validateCentralProductDeletion(string $id): void
    {
        // 1. Check if any tenant products reference this master product
        if (Schema::hasTable('products')) {
            $tenantProductCount = DB::table('products')
                ->where('is_deleted', 0)
                ->where(function ($q) use ($id) {
                    $q->where('master_product_id', $id)
                      ->orWhere('id', $id)
                      ->orWhere('product_id', $id)
                      ->orWhere('payload->fields->masterProductId', $id);
                })
                ->count();

            if ($tenantProductCount > 0) {
                throw ValidationException::withMessages([
                    'deletion' => ["Cannot delete Central Product '$id' because $tenantProductCount tenant business product catalog(s) reference it. You can archive or deactivate it instead."],
                ]);
            }
        }

        // 2. Check inventory batches
        if (Schema::hasTable('inventory_batches')) {
            $batchCount = DB::table('inventory_batches')
                ->where('is_deleted', 0)
                ->where(function ($q) use ($id) {
                    $q->where('product_id', $id)
                      ->orWhere('payload->fields->productId', $id);
                })
                ->count();

            if ($batchCount > 0) {
                throw ValidationException::withMessages([
                    'deletion' => ["Cannot delete Central Product '$id' because $batchCount inventory batch record(s) reference it. You can archive or deactivate it instead."],
                ]);
            }
        }

        // 3. Check purchase bills
        if (Schema::hasTable('purchase_bill_items')) {
            $purchaseCount = DB::table('purchase_bill_items')
                ->where('is_deleted', 0)
                ->where(function ($q) use ($id) {
                    $q->where('product_id', $id)
                      ->orWhere('payload->fields->productId', $id);
                })
                ->count();

            if ($purchaseCount > 0) {
                throw ValidationException::withMessages([
                    'deletion' => ["Cannot delete Central Product '$id' because $purchaseCount purchase bill item(s) reference it. You can archive or deactivate it instead."],
                ]);
            }
        }

        // 4. Check sales invoices
        if (Schema::hasTable('invoice_items')) {
            $salesCount = DB::table('invoice_items')
                ->where('is_deleted', 0)
                ->where(function ($q) use ($id) {
                    $q->where('product_id', $id)
                      ->orWhere('payload->fields->productId', $id);
                })
                ->count();

            if ($salesCount > 0) {
                throw ValidationException::withMessages([
                    'deletion' => ["Cannot delete Central Product '$id' because $salesCount sales invoice line item(s) reference it. You can archive or deactivate it instead."],
                ]);
            }
        }
    }
}
