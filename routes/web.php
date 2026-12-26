<?php

use App\Http\Controllers\Api\V1\SuperAdminMasterDataController;
use App\Http\Controllers\Web\SubscriptionCheckoutController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return response()->json([
        'status' => 'online',
        'service' => 'NubiBill API',
        'version' => '1.0.0',
        'health' => '/up',
    ]);
})->middleware('throttle:web-public');

Route::get('/checkout/subscriptions/{paymentId}', [SubscriptionCheckoutController::class, 'show'])
    ->middleware(['signed', 'throttle:web-public'])
    ->name('subscription.checkout.show');
Route::post('/checkout/subscriptions/{paymentId}/complete', [SubscriptionCheckoutController::class, 'complete'])
    ->middleware(['signed', 'throttle:web-public'])
    ->name('subscription.checkout.complete');

// Resilient routes for Super Admin / Master Data without /api/v1 prefix
Route::middleware(['api', 'auth:sanctum', 'active', 'admin'])->prefix('super-admin')->group(function () {
    Route::get('/master-data/overview', [SuperAdminMasterDataController::class, 'overview']);
    Route::post('/master-data/upload-image', [SuperAdminMasterDataController::class, 'uploadImage']);
    Route::get('/audit-logs', [SuperAdminMasterDataController::class, 'auditLogs']);

    Route::get('/business-types', [SuperAdminMasterDataController::class, 'businessTypes']);
    Route::post('/business-types', [SuperAdminMasterDataController::class, 'storeBusinessType']);
    Route::put('/business-types/{id}', [SuperAdminMasterDataController::class, 'updateBusinessType']);
    Route::delete('/business-types/{id}', [SuperAdminMasterDataController::class, 'destroyBusinessType']);

    Route::get('/outlet-types', [SuperAdminMasterDataController::class, 'outletTypes']);
    Route::post('/outlet-types', [SuperAdminMasterDataController::class, 'storeOutletType']);
    Route::put('/outlet-types/{id}', [SuperAdminMasterDataController::class, 'updateOutletType']);
    Route::delete('/outlet-types/{id}', [SuperAdminMasterDataController::class, 'destroyOutletType']);

    Route::get('/categories', [SuperAdminMasterDataController::class, 'categories']);
    Route::post('/categories', [SuperAdminMasterDataController::class, 'storeCategory']);
    Route::put('/categories/{id}', [SuperAdminMasterDataController::class, 'updateCategory']);
    Route::delete('/categories/{id}', [SuperAdminMasterDataController::class, 'destroyCategory']);

    Route::get('/subcategories', [SuperAdminMasterDataController::class, 'subcategories']);
    Route::post('/subcategories', [SuperAdminMasterDataController::class, 'storeSubcategory']);
    Route::put('/subcategories/{id}', [SuperAdminMasterDataController::class, 'updateSubcategory']);
    Route::delete('/subcategories/{id}', [SuperAdminMasterDataController::class, 'destroySubcategory']);

    Route::get('/brands', [SuperAdminMasterDataController::class, 'brands']);
    Route::post('/brands', [SuperAdminMasterDataController::class, 'storeBrand']);
    Route::put('/brands/{id}', [SuperAdminMasterDataController::class, 'updateBrand']);
    Route::delete('/brands/{id}', [SuperAdminMasterDataController::class, 'destroyBrand']);

    Route::get('/products', [SuperAdminMasterDataController::class, 'centralProducts']);
    Route::get('/products/{id}', [SuperAdminMasterDataController::class, 'showCentralProduct']);
    Route::post('/products', [SuperAdminMasterDataController::class, 'storeCentralProduct']);
    Route::put('/products/{id}', [SuperAdminMasterDataController::class, 'updateCentralProduct']);
    Route::post('/products/{id}/archive', [SuperAdminMasterDataController::class, 'archiveCentralProduct']);
    Route::post('/products/{id}/restore', [SuperAdminMasterDataController::class, 'restoreCentralProduct']);
    Route::delete('/products/{id}', [SuperAdminMasterDataController::class, 'destroyCentralProduct']);

    Route::get('/units', [SuperAdminMasterDataController::class, 'units']);
    Route::get('/unit-conversions', [SuperAdminMasterDataController::class, 'unitConversions']);
    Route::post('/unit-conversions', [SuperAdminMasterDataController::class, 'storeUnitConversion']);
    Route::put('/unit-conversions/{id}', [SuperAdminMasterDataController::class, 'updateUnitConversion']);
    Route::delete('/unit-conversions/{id}', [SuperAdminMasterDataController::class, 'destroyUnitConversion']);
    Route::post('/unit-conversions/convert', [SuperAdminMasterDataController::class, 'convertUnit']);

    Route::get('/specification-templates', [SuperAdminMasterDataController::class, 'specificationTemplates']);
    Route::post('/specification-templates', [SuperAdminMasterDataController::class, 'storeSpecificationTemplate']);
    Route::put('/specification-templates/{id}', [SuperAdminMasterDataController::class, 'updateSpecificationTemplate']);
    Route::delete('/specification-templates/{id}', [SuperAdminMasterDataController::class, 'destroySpecificationTemplate']);

    Route::get('/products/{productId}/variants', [SuperAdminMasterDataController::class, 'productVariants']);
    Route::post('/products/{productId}/variants', [SuperAdminMasterDataController::class, 'storeProductVariant']);
    Route::put('/products/{productId}/variants/{variantId}', [SuperAdminMasterDataController::class, 'updateProductVariant']);
    Route::delete('/products/{productId}/variants/{variantId}', [SuperAdminMasterDataController::class, 'destroyProductVariant']);
});
