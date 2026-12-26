<?php

use App\Http\Controllers\Api\V1\AdminController;
use App\Http\Controllers\Api\V1\AppConfigController;
use App\Http\Controllers\Api\V1\AttendanceController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BusinessController;
use App\Http\Controllers\Api\V1\BusinessTypeController;
use App\Http\Controllers\Api\V1\CategoryConfigurationController;
use App\Http\Controllers\Api\V1\ComplaintController;
use App\Http\Controllers\Api\V1\CustomerController;
use App\Http\Controllers\Api\V1\CustomerSubscriptionController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\EmployeeActivityController;
use App\Http\Controllers\Api\V1\EmployeeController;
use App\Http\Controllers\Api\V1\EmployeeOutletAllocationController;
use App\Http\Controllers\Api\V1\ExpenseController;
use App\Http\Controllers\Api\V1\FcmTokenController;
use App\Http\Controllers\Api\V1\FinancialTransactionController;
use App\Http\Controllers\Api\V1\HistoricalDataController;
use App\Http\Controllers\Api\V1\InventoryController;
use App\Http\Controllers\Api\V1\InvoiceController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\OtaUpdateController;
use App\Http\Controllers\Api\V1\PaymentWebhookController;
use App\Http\Controllers\Api\V1\PayrollController;
use App\Http\Controllers\Api\V1\ProductController;
use App\Http\Controllers\Api\V1\ProductFieldDefinitionController;
use App\Http\Controllers\Api\V1\PurchaseController;
use App\Http\Controllers\Api\V1\QuotationController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\ReturnController;
use App\Http\Controllers\Api\V1\ReturnReasonController;
use App\Http\Controllers\Api\V1\ServiceRecipeController;
use App\Http\Controllers\Api\V1\StockTransferController;
use App\Http\Controllers\Api\V1\StorageController;
use App\Http\Controllers\Api\V1\SuperAdminMasterDataController;
use App\Http\Controllers\Api\V1\SuperAdminTermsController;
use App\Http\Controllers\Api\V1\SuperUserController;
use App\Http\Controllers\Api\V1\SuperUserDataTransferController;
use App\Http\Controllers\Api\V1\SuperUserReleaseController;
use App\Http\Controllers\Api\V1\SuperUserSubscriptionController;
use App\Http\Controllers\Api\V1\SupplierController;
use App\Http\Controllers\Api\V1\SupplierRefundController;
use App\Http\Controllers\Api\V1\SyncController;
use App\Http\Controllers\Api\V1\SyncReplayController;
use App\Http\Controllers\Api\V1\TelemetryController;
use App\Http\Controllers\Api\V1\TermsController;
use App\Http\Controllers\Api\V1\UserController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    // Public Application Configuration & Metadata Routes
    Route::get('/app-config', [AppConfigController::class, 'show']);
    Route::get('/app-links', [AppConfigController::class, 'links']);
    Route::get('/terms/current', [TermsController::class, 'current']);

    // Public OTA Update Check, Release Catalog & Package Download Routes
    Route::prefix('updates')->group(function () {
        Route::get('/check', [OtaUpdateController::class, 'check'])->middleware('throttle:ota-check');
        Route::get('/releases', [OtaUpdateController::class, 'releases'])->middleware('throttle:ota-check');
        Route::get('/download/{release}', [OtaUpdateController::class, 'download'])
            ->middleware('throttle:ota-download')
            ->name('api.v1.updates.download');
    });
    Route::get('/business-types', [BusinessTypeController::class, 'types']);
    Route::get('/business-sub-types', [BusinessTypeController::class, 'subTypes']);
    Route::get('/product-masters', [ProductController::class, 'masters'])
        ->middleware(['auth:sanctum', 'active']);
    Route::post('/product-masters', [ProductController::class, 'storeMaster'])
        ->middleware(['auth:sanctum', 'active', 'permission:product.create,products.create']);
    Route::get('/product-field-definitions', [ProductFieldDefinitionController::class, 'indexForBusiness'])
        ->middleware(['auth:sanctum', 'active']);

    // Dynamic Category Attributes & Measurement Units Configuration (Gravels & Construction Accessories)
    Route::middleware(['auth:sanctum', 'active'])->prefix('category-config')->group(function () {
        Route::get('/', [CategoryConfigurationController::class, 'index']);
        Route::get('/units', [CategoryConfigurationController::class, 'listUnits']);

        Route::middleware(['subscribed', 'permission:settings.edit,settings,product.create,products.create,product.update,products.update'])->group(function () {
            Route::post('/gravels/options', [CategoryConfigurationController::class, 'storeGravelOption']);
            Route::put('/gravels/options/{id}', [CategoryConfigurationController::class, 'updateGravelOption']);
            Route::delete('/gravels/options/{id}', [CategoryConfigurationController::class, 'destroyGravelOption']);

            Route::post('/accessories/fields', [CategoryConfigurationController::class, 'storeAccessoryField']);
            Route::put('/accessories/fields/{id}', [CategoryConfigurationController::class, 'updateAccessoryField']);
            Route::delete('/accessories/fields/{id}', [CategoryConfigurationController::class, 'destroyAccessoryField']);
            Route::post('/accessories/fields/reorder', [CategoryConfigurationController::class, 'reorderAccessoryFields']);

            Route::post('/units', [CategoryConfigurationController::class, 'storeUnit']);
            Route::put('/units/{id}', [CategoryConfigurationController::class, 'updateUnit']);
            Route::delete('/units/{id}', [CategoryConfigurationController::class, 'destroyUnit']);
        });
    });
    // Signed Payment Gateway Webhooks (signature-verified server-to-server)
    Route::post('/webhooks/payments/{gateway}', [PaymentWebhookController::class, 'handle'])
        ->withoutMiddleware(['throttle:api'])
        ->middleware('throttle:webhooks')
        ->whereIn('gateway', ['paytm', 'razorpay', 'PAYTM', 'RAZORPAY']);

    // Public Authentication & Registration Routes
    Route::prefix('auth')->group(function () {
        Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:register');
        Route::post('/email-otp/resend', [AuthController::class, 'resendOtp'])->middleware('throttle:otp-send');
        Route::post('/email-otp/verify', [AuthController::class, 'verifyOtp'])->middleware('throttle:otp-verify');
        Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login')->name('login');
        Route::post('/forgot-password/send-otp', [AuthController::class, 'sendForgotPasswordOtp'])->middleware('throttle:otp-send');
        Route::post('/forgot-password/reset', [AuthController::class, 'resetPasswordWithOtp'])->middleware('throttle:otp-verify');

        // Authenticated Session Routes
        Route::middleware(['auth:sanctum', 'active'])->group(function () {
            Route::get('/me', [AuthController::class, 'me']);
            Route::post('/logout', [AuthController::class, 'logout']);
        });
    });

    // SQLite Outbox / Document Synchronization to Central MySQL
    Route::withoutMiddleware(['throttle:api'])->middleware(['auth:sanctum', 'active', 'throttle:sync'])->group(function () {
        Route::post('/sync/documents:commit', [SyncController::class, 'commit']);
        Route::post('/sync/commit', [SyncController::class, 'commit']);
        Route::get('/sync/documents/{collection}/{id}', [SyncController::class, 'getDocument']);
        Route::post('/sync/documents/{collection}/{id?}', [SyncController::class, 'createDocument']);
        Route::post('/sync/documents:runQuery', [SyncController::class, 'runQuery']);
        Route::post('/sync/runQuery', [SyncController::class, 'runQuery']);
        Route::post('/sync/delta', [SyncController::class, 'delta']);
    });

    // Authenticated Business & Workspace Routes
    Route::middleware(['auth:sanctum', 'active'])->group(function () {
        // User Complaints & Support Tickets (authenticated & scoped)
        Route::post('/complaints', [ComplaintController::class, 'store']);
        Route::get('/complaints', [ComplaintController::class, 'index']);
        Route::get('/complaints/{id}', [ComplaintController::class, 'show']);
        Route::get('/complaints/{id}/attachment', [ComplaintController::class, 'attachment'])
            ->name('api.v1.complaints.attachment');
        // Authenticated client telemetry and feature state.
        Route::get('/app/feature-flags', [TelemetryController::class, 'featureFlags']);
        Route::post('/telemetry/login', [TelemetryController::class, 'login']);
        Route::post('/telemetry/heartbeat', [TelemetryController::class, 'heartbeat']);
        Route::post('/telemetry/screen', [TelemetryController::class, 'recordScreen']);
        Route::post('/telemetry/logout', [TelemetryController::class, 'logout']);
        Route::post('/telemetry/error', [TelemetryController::class, 'reportError'])->middleware('throttle:30,1');
        Route::post('/telemetry/sync-diagnostic', [TelemetryController::class, 'uploadSyncDiagnostic']);
        Route::post('/telemetry/local-sql-chunk', [TelemetryController::class, 'uploadLocalSqlChunk'])
            ->withoutMiddleware(['throttle:api'])
            ->middleware('throttle:telemetry-chunk');

        // Firebase Cloud Messaging (FCM) Device Token Registration
        Route::post('/fcm/token', [FcmTokenController::class, 'store']);
        Route::delete('/fcm/token', [FcmTokenController::class, 'destroy']);

        // In-App Notification Center (accessible on Desktop, Web & Mobile even if subscription expired)
        Route::prefix('notifications')->group(function () {
            Route::get('/', [NotificationController::class, 'index']);
            Route::get('/unread-count', [NotificationController::class, 'unreadCount']);
            Route::post('/read-all', [NotificationController::class, 'markAllRead']);
            Route::post('/{id}/read', [NotificationController::class, 'markRead']);
        });

        // Customer Subscription, Queue, Payment & Offline License APIs (always accessible even when expired)
        Route::prefix('subscriptions')->group(function () {
            Route::get('/plans', [CustomerSubscriptionController::class, 'plans']);
            Route::get('/plans/{planId}', [CustomerSubscriptionController::class, 'showPlan'])->whereNumber('planId');
            Route::get('/current', [CustomerSubscriptionController::class, 'current']);
            Route::get('/queue', [CustomerSubscriptionController::class, 'queue']);
            Route::get('/history', [CustomerSubscriptionController::class, 'history']);
            Route::post('/purchases', [CustomerSubscriptionController::class, 'initiatePurchase']);
            Route::get('/payments/{paymentId}', [CustomerSubscriptionController::class, 'paymentStatus']);
            Route::post('/switch-now', [CustomerSubscriptionController::class, 'switchNow']);
            Route::get('/license', [CustomerSubscriptionController::class, 'licenseStatus']);
            Route::post('/license/verify', [CustomerSubscriptionController::class, 'verifyAndRenewLicense']);
        });

        Route::get('/businesses', [BusinessController::class, 'index']);
        Route::post('/businesses', [BusinessController::class, 'store'])
            ->middleware('permission:businesses.create,businesses');
        Route::get('/businesses/{id}', [BusinessController::class, 'show']);
        Route::get('/businesses/{id}/outlets', [BusinessController::class, 'outlets']);
        Route::post('/businesses/{id}/outlets', [BusinessController::class, 'storeOutlet'])
            ->middleware(['subscribed', 'permission:outlet.create,businesses']);
        Route::put('/businesses/{id}/outlets/{outletId}', [BusinessController::class, 'updateOutlet'])
            ->middleware('subscribed');
        Route::get('/businesses/{id}/settings', [BusinessController::class, 'settings'])
            ->middleware(['subscribed', 'permission:settings.view,settings']);
        Route::put('/businesses/{id}/settings', [BusinessController::class, 'saveSettings'])
            ->middleware(['subscribed', 'permission:settings.edit,settings']);
        Route::post('/businesses/{id}/logo', [BusinessController::class, 'uploadLogo'])
            ->middleware(['subscribed', 'permission:settings.edit,settings']);
        Route::delete('/businesses/{id}/logo', [BusinessController::class, 'deleteLogo'])
            ->middleware(['subscribed', 'permission:settings.edit,settings']);
        Route::post('/businesses/{id}/signature', [BusinessController::class, 'uploadSignature'])
            ->middleware(['subscribed', 'permission:settings.edit,settings']);
        Route::put('/businesses/{id}/signature/settings', [BusinessController::class, 'saveSignatureSettings'])
            ->middleware(['subscribed', 'permission:settings.edit,settings']);
        Route::delete('/businesses/{id}/signature', [BusinessController::class, 'deleteSignature'])
            ->middleware(['subscribed', 'permission:settings.edit,settings']);

        // Operational ERP Routes (Subscription-Enforced)
        Route::middleware('subscribed')->group(function () {
            // Product Catalog & Master Data Routes
            Route::get('/products/central/search', [ProductController::class, 'searchCentral']);
            Route::get('/products', [ProductController::class, 'index'])
                ->middleware('permission:product.read,products.view,inventory.view,sales,billing,barcode');
            Route::post('/products/barcodes/generate-missing', [ProductController::class, 'generateMissingBarcodes'])
                ->middleware(['subscribed:pos.barcode', 'permission:barcode,products.update,product.update']);
            Route::post('/products', [ProductController::class, 'store'])
                ->middleware('permission:product.create,products.create');
            Route::post('/products/status', [ProductController::class, 'updateStatus'])
                ->middleware('permission:product.update,products.update');
            Route::get('/outlets/{outletId}/products/assigned-ids', [ProductController::class, 'outletProductIds'])
                ->middleware('permission:product.read,product.update,products.view,products.update');
            Route::post('/outlets/{outletId}/products/remove', [ProductController::class, 'removeFromOutlet'])
                ->middleware('permission:product.update,products.update');
            Route::post('/outlets/{outletId}/products/assign', [ProductController::class, 'assignToOutlet'])
                ->middleware('permission:product.update,products.update');
            Route::get('/products/{id}', [ProductController::class, 'show'])
                ->middleware('permission:product.read,products.view,inventory.view,sales,billing,barcode');
            Route::put('/products/{id}', [ProductController::class, 'update'])
                ->middleware('permission:product.update,products.update');
            Route::delete('/products/{id}', [ProductController::class, 'destroy'])
                ->middleware('permission:product.delete,products.delete');

            // Customer Management & Khata (Credit Ledger) Routes
            Route::get('/customers', [CustomerController::class, 'index'])
                ->middleware('permission:customer.read,CUSTOMER_VIEW,CUSTOMER_EDIT,customers,billing');
            Route::post('/customers', [CustomerController::class, 'store'])
                ->middleware('permission:customer.create,CUSTOMER_CREATE,customers.create,CUSTOMER_EDIT,customers');
            Route::get('/customers/{id}', [CustomerController::class, 'show'])
                ->middleware('permission:customer.read,CUSTOMER_VIEW,CUSTOMER_EDIT,customers,billing');
            Route::put('/customers/{id}', [CustomerController::class, 'update'])
                ->middleware('permission:customer.update,CUSTOMER_EDIT,customers');
            Route::delete('/customers/{id}', [CustomerController::class, 'destroy'])
                ->middleware('permission:customer.delete,CUSTOMER_EDIT,customers');
            Route::get('/customers/{id}/ledger', [CustomerController::class, 'ledger'])
                ->middleware('permission:customer.read,CUSTOMER_LEDGER_VIEW,CUSTOMER_EDIT,customers');
            Route::post('/customers/{id}/payments', [CustomerController::class, 'recordPayment'])
                ->middleware('permission:payment.create,DUE_COLLECT,billing');

            // Supplier Management & Supplier Khata Routes
            Route::get('/suppliers', [SupplierController::class, 'index'])
                ->middleware('permission:supplier.read,suppliers.view,suppliers');
            Route::post('/suppliers', [SupplierController::class, 'store'])
                ->middleware('permission:supplier.create,suppliers.create,suppliers');
            Route::get('/suppliers/{id}', [SupplierController::class, 'show'])
                ->middleware('permission:supplier.read,suppliers.view,suppliers');
            Route::put('/suppliers/{id}', [SupplierController::class, 'update'])
                ->middleware('permission:supplier.update,suppliers.update,suppliers.edit,suppliers');
            Route::patch('/suppliers/{id}/status', [SupplierController::class, 'setStatus'])
                ->middleware('permission:supplier.update,suppliers.update,suppliers');
            Route::delete('/suppliers/{id}', [SupplierController::class, 'destroy'])
                ->middleware('permission:supplier.delete,suppliers.delete,suppliers');
            Route::get('/suppliers/{id}/ledger', [SupplierController::class, 'ledger'])
                ->middleware('permission:supplier.read,supplier.ledger.view,suppliers.read,suppliers');
            Route::get('/suppliers/{id}/outstanding-bills', [SupplierController::class, 'outstandingBills'])
                ->middleware('permission:supplier.read,supplier.payment,suppliers,purchase.view,purchase');
            Route::post('/suppliers/{id}/payments', [SupplierController::class, 'recordPayment'])
                ->middleware('permission:supplier.payment,suppliers,purchase.pay,purchase.create,purchase.approve,purchase.manage,purchase');
            Route::get('/supplier-refunds', [SupplierRefundController::class, 'index'])
                ->middleware('permission:supplier.read,supplier.ledger.view,suppliers.read,suppliers');
            Route::post('/supplier-refunds', [SupplierRefundController::class, 'store'])
                ->middleware('permission:supplier.payment,suppliers,purchase.pay,purchase.create,purchase.approve,purchase.manage,purchase');

            // Purchase Bills & Procurement Routes
            Route::get('/purchases', [PurchaseController::class, 'index'])
                ->middleware('permission:purchase.read,purchase.view,purchase,reports,reports.read,reports.view');
            Route::post('/purchases', [PurchaseController::class, 'store'])
                ->middleware('permission:purchase.create,purchase');
            Route::get('/purchases/{id}', [PurchaseController::class, 'show'])
                ->middleware('permission:purchase.read,purchase.view,purchase,reports,reports.read,reports.view');
            Route::put('/purchases/{id}', [PurchaseController::class, 'update'])
                ->middleware('permission:purchase.create,purchase.update,purchase');
            Route::post('/purchases/{id}/approve', [PurchaseController::class, 'approve'])
                ->middleware('permission:purchase.approve');

            // Billing, Point of Sale (POS) & Invoicing Routes
            Route::get('/invoices', [InvoiceController::class, 'index'])
                ->middleware('permission:sales.read,sales.view,sales,billing');
            Route::post('/invoices', [InvoiceController::class, 'store'])
                ->middleware(['subscribed:pos.basic', 'permission:sales.create,sales,billing']);
            Route::get('/invoices/{id}', [InvoiceController::class, 'show'])
                ->middleware('permission:sales.read,sales.view,sales,billing');
            Route::post('/invoices/{id}/settle', [InvoiceController::class, 'settle'])
                ->middleware('permission:payment.create,DUE_COLLECT,billing');
            Route::post('/invoices/{id}/cancel', [InvoiceController::class, 'cancel'])
                ->middleware('permission:sales.delete,sales.cancel,sales');
            Route::patch('/invoices/{id}/due-date', [InvoiceController::class, 'updateDueDate'])
                ->middleware('permission:sales.update,sales.edit,sales');

            // Quotations / Estimates Routes
            Route::get('/quotations', [QuotationController::class, 'index'])
                ->middleware('permission:sales.read,sales.view,sales,billing');
            Route::post('/quotations', [QuotationController::class, 'store'])
                ->middleware('permission:sales.create,sales,billing');
            Route::get('/quotations/{id}', [QuotationController::class, 'show'])
                ->middleware('permission:sales.read,sales.view,sales,billing');
            Route::put('/quotations/{id}', [QuotationController::class, 'update'])
                ->middleware('permission:sales.create,sales.update,sales.edit,sales,billing');
            Route::post('/quotations/{id}/finalize', [QuotationController::class, 'finalize'])
                ->middleware('permission:sales.create,sales,billing');
            Route::post('/quotations/{id}/cancel', [QuotationController::class, 'cancel'])
                ->middleware('permission:sales.delete,sales.cancel,sales,billing');

            // Storage Management (Godowns, Racks, Shelves) Routes
            Route::middleware('subscribed:inventory.godowns')->group(function () {
                Route::get('/storage/locations', [StorageController::class, 'index'])
                    ->middleware('permission:godown.read,godown.view,storage,rack.read');
                Route::post('/storage/locations', [StorageController::class, 'store'])
                    ->middleware('permission:godown.create,storage.create');
                Route::post('/storage/racks/batch', [StorageController::class, 'batchCreateRacks'])
                    ->middleware('permission:rack.create,godown.create,storage.create');
                Route::get('/storage/stock-buckets', [StorageController::class, 'stockBuckets'])
                    ->middleware('permission:godown.view,godown.read,storage,inventory.view,inventory.read');
                Route::get('/storage/ledger', [StorageController::class, 'productLedger'])
                    ->middleware('permission:godown.view,godown.read,storage,inventory.view,inventory.read,stock_movement.read,reports');
                Route::get('/storage/locations/{id}/stock', [StorageController::class, 'locationStock'])
                    ->middleware('permission:godown.view,godown.read,storage,inventory.view,inventory.read');
                Route::get('/storage/locations/{id}', [StorageController::class, 'show'])
                    ->middleware('permission:godown.view,godown.read,storage,rack.read');
                Route::put('/storage/locations/{id}', [StorageController::class, 'update'])
                    ->middleware('permission:godown.update,rack.update,rack.manage,godown.edit,godown.manage,storage.edit');
                Route::patch('/storage/locations/{id}/status', [StorageController::class, 'updateStatus'])
                    ->middleware('permission:godown.delete,rack.delete,godown.manage');
            });

            // Inventory, Stock Balances & Batch Movement Routes
            Route::get('/inventory/transfers', [StockTransferController::class, 'index'])
                ->middleware('permission:inventory.read,inventory.view,inventory.transfer,godown.read,godown.view,stock_movement.read,inventory');
            Route::get('/inventory/transfers/{id}', [StockTransferController::class, 'show'])
                ->middleware('permission:inventory.read,inventory.view,inventory.transfer,godown.read,godown.view,stock_movement.read,inventory');
            Route::post('/inventory/transfers', [StockTransferController::class, 'store'])
                ->middleware('permission:inventory.transfer,inventory.adjust,stock_movement.create,godown.update');
            Route::post('/inventory/transfers/{id}/receive', [StockTransferController::class, 'receive'])
                ->middleware('permission:inventory.transfer,inventory.adjust,stock_movement.create,godown.update');
            Route::post('/inventory/transfers/{id}/cancel', [StockTransferController::class, 'cancel'])
                ->middleware('permission:inventory.transfer,inventory.adjust,stock_movement.create,godown.update');
            Route::get('/inventory/stock', [InventoryController::class, 'stock'])
                ->middleware('permission:inventory.read,inventory.view,inventory,products,billing');
            Route::post('/inventory/reconcile-cft', [InventoryController::class, 'reconcileCft'])
                ->middleware('permission:inventory.adjust,inventory.update,inventory.read,inventory');
            Route::post('/inventory/movements', [InventoryController::class, 'recordMovement'])
                ->middleware('permission:inventory.adjust,inventory.transfer,stock_movement.create,inventory.opening_stock');
            Route::get('/inventory/movements', [InventoryController::class, 'movements'])
                ->middleware('permission:stock_movement.read,inventory.read,inventory.view,inventory');
            Route::get('/inventory/batches', [InventoryController::class, 'batches'])
                ->middleware(['subscribed:inventory.batches', 'permission:inventory.read,inventory.view,inventory']);
            Route::post('/inventory/batches', [InventoryController::class, 'storeBatch'])
                ->middleware(['subscribed:inventory.batches', 'permission:inventory.update,inventory.adjust']);
            Route::get('/inventory/batch-movements', [InventoryController::class, 'batchMovements'])
                ->middleware(['subscribed:inventory.batches', 'permission:stock_movement.read,inventory.read,inventory.view,inventory']);
            Route::post('/inventory/batch-movements', [InventoryController::class, 'recordBatchMovement'])
                ->middleware(['subscribed:inventory.batches', 'permission:inventory.transfer,inventory.adjust,stock_movement.create']);

            // Service Recipes / BOM Routes (Salon & Hotel operations)
            Route::get('/service-recipes', [ServiceRecipeController::class, 'index'])
                ->middleware('permission:product.read,products.view,sales,billing,inventory.view');
            Route::get('/service-recipes/{id}', [ServiceRecipeController::class, 'show'])
                ->middleware('permission:product.read,products.view,sales,billing,inventory.view');
            Route::post('/service-recipes', [ServiceRecipeController::class, 'store'])
                ->middleware('permission:product.create,products.create,product.update,products.update');
            Route::put('/service-recipes/{id}', [ServiceRecipeController::class, 'update'])
                ->middleware('permission:product.update,products.update');
            Route::delete('/service-recipes/{id}', [ServiceRecipeController::class, 'destroy'])
                ->middleware('permission:product.delete,products.delete');

            // Employees, Roles & Permissions Routes
            Route::get('/employees', [EmployeeController::class, 'index'])
                ->middleware('permission:employee.read,staff.view,staff');
            Route::get('/employees/by-uid/{uid}', [EmployeeController::class, 'showByUid']);
            Route::post('/employees', [EmployeeController::class, 'store'])
                ->middleware('permission:employee.create,staff.manage,staff');

            // Keep the fixed activity paths ahead of the /employees/{id} route.
            Route::get('/employees/activities', [EmployeeActivityController::class, 'index'])
                ->middleware('permission:employee_activity');
            Route::post('/employees/activities', [EmployeeActivityController::class, 'store'])
                ->middleware('permission:employee_activity');
            Route::get('/employees/activities/stats', [EmployeeActivityController::class, 'stats'])
                ->middleware('permission:employee_activity');

            Route::get('/employees/{id}', [EmployeeController::class, 'show'])
                ->middleware('permission:employee.read,staff.view,staff');
            Route::put('/employees/{id}', [EmployeeController::class, 'update'])
                ->middleware('permission:employee.update,staff.manage,staff');
            Route::patch('/employees/{id}/status', [EmployeeController::class, 'updateStatus'])
                ->middleware('permission:employee.update,staff.manage,staff');
            Route::get('/roles', [EmployeeController::class, 'roles']);
            Route::get('/permissions', [EmployeeController::class, 'permissions']);

            // Staff Attendance & Biometric Face Verification Routes
            Route::middleware('subscribed:hr.attendance_face')->group(function () {
                Route::get('/attendance', [AttendanceController::class, 'index'])
                    ->middleware('permission:attendance.view,attendance.manage,attendance.approve,ATTENDANCE_VIEW,ATTENDANCE_MANAGE,ATTENDANCE_APPROVE,attendance');
                Route::get('/attendance/events', [AttendanceController::class, 'events'])
                    ->middleware('permission:attendance.view,attendance.manage,attendance.approve,ATTENDANCE_VIEW,ATTENDANCE_MANAGE,ATTENDANCE_APPROVE,attendance');
                Route::post('/attendance/punch', [AttendanceController::class, 'punch'])
                    ->middleware('permission:attendance.manage,ATTENDANCE_MANAGE');
                Route::post('/attendance/manual', [AttendanceController::class, 'manual'])
                    ->middleware('permission:attendance.manage,ATTENDANCE_MANAGE');
                Route::post('/attendance/{id}/approve', [AttendanceController::class, 'approve'])
                    ->middleware('permission:attendance.approve,ATTENDANCE_APPROVE');
            });

            // Staff Salary, Payroll & Khata Routes
            Route::middleware('subscribed:hr.salary_khata')->group(function () {
                Route::get('/payroll/profiles', [PayrollController::class, 'profiles'])
                    ->middleware('permission:salary.view,salary.manage,salary.approve,salary.pay,salary.report,SALARY_VIEW,SALARY_MANAGE,SALARY_APPROVE,SALARY_PAY,SALARY_REPORT,staff_salary');
                Route::post('/payroll/profiles', [PayrollController::class, 'storeProfile'])
                    ->middleware('permission:salary.manage,SALARY_MANAGE,staff_salary.manage');
                Route::get('/payroll/outlet-allocations', [EmployeeOutletAllocationController::class, 'index'])
                    ->middleware('permission:salary.view,salary.manage,salary.approve,salary.pay,salary.report,SALARY_VIEW,SALARY_MANAGE,SALARY_APPROVE,SALARY_PAY,SALARY_REPORT,staff_salary');
                Route::post('/payroll/outlet-allocations', [EmployeeOutletAllocationController::class, 'store'])
                    ->middleware('permission:salary.manage,SALARY_MANAGE,staff_salary.manage');
                Route::get('/payroll/periods', [PayrollController::class, 'periods'])
                    ->middleware('permission:salary.view,salary.manage,salary.approve,salary.pay,salary.report,SALARY_VIEW,SALARY_MANAGE,SALARY_APPROVE,SALARY_PAY,SALARY_REPORT,staff_salary');
                Route::post('/payroll/disburse', [PayrollController::class, 'disburse'])
                    ->middleware('permission:salary.approve,salary.pay,SALARY_APPROVE,SALARY_PAY,staff_salary.approve,staff_salary.pay');
                Route::get('/payroll/khata', [PayrollController::class, 'khata'])
                    ->middleware('permission:salary.view,salary.manage,salary.approve,salary.pay,salary.report,staff_khata_charge,SALARY_VIEW,SALARY_MANAGE,SALARY_APPROVE,SALARY_PAY,SALARY_REPORT,STAFF_KHATA_CHARGE,staff_salary');
                Route::post('/payroll/advance', [PayrollController::class, 'recordAdvance'])
                    ->middleware('permission:salary.manage,SALARY_MANAGE,staff_salary.manage');
                Route::post('/payroll/salary-payment', [PayrollController::class, 'recordSalaryPayment'])
                    ->middleware('permission:salary.pay,SALARY_PAY,staff_salary.pay');
                Route::post('/payroll/advance-adjustment', [PayrollController::class, 'adjustAdvance'])
                    ->middleware('permission:salary.approve,SALARY_APPROVE,staff_salary.approve');
                Route::get('/payroll/employee-statement', [PayrollController::class, 'employeeStatement']);
            });

            // Expense Management Routes
            Route::get('/expenses', [ExpenseController::class, 'index'])
                ->middleware('permission:expenses.view,expenses');
            Route::post('/expenses', [ExpenseController::class, 'store'])
                ->middleware('permission:expenses.create,expenses');
            Route::get('/expenses/categories', [ExpenseController::class, 'categories'])
                ->middleware('permission:expenses.view,expenses');
            Route::get('/expenses/{id}', [ExpenseController::class, 'show'])
                ->middleware('permission:expenses.view,expenses');
            Route::put('/expenses/{id}', [ExpenseController::class, 'update'])
                ->middleware('permission:expenses.edit,expenses');
            Route::delete('/expenses/{id}', [ExpenseController::class, 'destroy'])
                ->middleware('permission:expenses.delete,expenses');

            // Financial Ledger & Cash Drawer Routes
            Route::get('/financial/transactions', [FinancialTransactionController::class, 'index'])
                ->middleware('permission:financial.view,expenses,reports');
            Route::post('/financial/transactions', [FinancialTransactionController::class, 'store'])
                ->middleware('permission:financial.create,expenses');
            Route::get('/financial/summary', [FinancialTransactionController::class, 'summary'])
                ->middleware('permission:financial.view,expenses,reports');

            // Dashboard Analytics Routes
            Route::get('/dashboard/metrics', [DashboardController::class, 'metrics'])
                ->middleware('permission:dashboard,sales,sales.view,billing,purchase,purchase.view,inventory,inventory.view,products,products.view,product.read,customers,customers.view,CUSTOMER_VIEW,expenses,expenses.view,reports,staff_salary,attendance');

            // Returns & Credit / Debit Notes Routes
            Route::post('/returns', [ReturnController::class, 'store'])
                ->middleware('permission:sales.return,sales,sales.view,billing,purchase,purchase.view,inventory');
            Route::get('/returns', [ReturnController::class, 'index'])
                ->middleware('permission:sales.read,sales,sales.view,billing,purchase,purchase.view,inventory');
            Route::get('/returns/{id}', [ReturnController::class, 'show'])
                ->middleware('permission:sales.read,sales,sales.view,billing,purchase,purchase.view,inventory');
            Route::put('/returns/{id}', [ReturnController::class, 'update'])
                ->middleware('permission:sales.return,sales,sales.view,billing,purchase,purchase.view,inventory');
            Route::post('/returns/{id}/cancel', [ReturnController::class, 'cancel'])
                ->middleware('permission:sales.return,sales,sales.view,billing,purchase,purchase.view,inventory');
            Route::get('/returns/{id}/pdf', [ReturnController::class, 'pdf'])
                ->middleware('permission:sales.read,sales,sales.view,billing,purchase,purchase.view,inventory');
            Route::get('/bills/{id}/returnable', [ReturnController::class, 'returnableBill'])
                ->middleware('permission:sales.read,sales,sales.view,billing,purchase,purchase.view,inventory');

            // Return Reasons
            Route::get('/return-reasons', [ReturnReasonController::class, 'index']);
            Route::post('/return-reasons', [ReturnReasonController::class, 'store']);

            // Stock History Timeline
            Route::get('/products/{id}/stock-history', [ProductController::class, 'stockHistory'])
                ->middleware('permission:inventory,inventory.view,products,products.view,product.read');
        });

        // Historical Data Management & Previous Records System Routes
        // Read-only historical views & reports remain accessible after expiry; mutations require active subscription.
        Route::prefix('historical')->group(function () {
            Route::get('/cutoff-date', [HistoricalDataController::class, 'getCutoffDate'])
                ->middleware('permission:settings.view,settings');
            Route::get('/batches', [HistoricalDataController::class, 'listBatches'])
                ->middleware('permission:settings.view,reports,reports.read');
            Route::get('/stock-availability', [HistoricalDataController::class, 'stockAvailability'])
                ->middleware('permission:sales.create,sales,billing,inventory.view,inventory');
            Route::get('/reconciliation/stock', [HistoricalDataController::class, 'stockReconciliation'])
                ->middleware('permission:reports.read,reports.view,reports,inventory.view');

            Route::get('/reports/sales', [HistoricalDataController::class, 'salesReport'])
                ->middleware('permission:reports.read,reports.view,reports');
            Route::get('/reports/purchases', [HistoricalDataController::class, 'purchaseReport'])
                ->middleware('permission:reports.read,reports.view,reports');
            Route::get('/reports/customer-ledger', [HistoricalDataController::class, 'customerLedgerReport'])
                ->middleware('permission:customer.read,CUSTOMER_LEDGER_VIEW,reports');
            Route::get('/reports/supplier-ledger', [HistoricalDataController::class, 'supplierLedgerReport'])
                ->middleware('permission:supplier.read,supplier.ledger.view,reports');
            Route::get('/reports/stock-movements', [HistoricalDataController::class, 'stockMovementsReport'])
                ->middleware('permission:stock_movement.read,inventory.read,reports');

            Route::middleware('subscribed')->group(function () {
                Route::post('/cutoff-date', [HistoricalDataController::class, 'setCutoffDate'])
                    ->middleware('permission:settings.edit,settings');
                Route::post('/batches', [HistoricalDataController::class, 'createBatch'])
                    ->middleware('permission:settings.edit,settings');
                Route::post('/batches/{id}/approve', [HistoricalDataController::class, 'approveBatch'])
                    ->middleware('permission:settings.edit,settings');
                Route::post('/batches/{id}/rollback', [HistoricalDataController::class, 'rollbackBatch'])
                    ->middleware('permission:settings.edit,settings');
                Route::post('/sales', [HistoricalDataController::class, 'storeSale'])
                    ->middleware('permission:sales.create,sales,billing');
                Route::post('/purchases', [HistoricalDataController::class, 'storePurchase'])
                    ->middleware('permission:purchase.create,purchase');
                Route::post('/opening-stock', [HistoricalDataController::class, 'storeOpeningStock'])
                    ->middleware('permission:inventory.adjust,inventory.opening_stock');
            });
        });
    });

    // Super User / Developer Portal (Live Screening, approvals & remote controls).
    Route::middleware(['auth:sanctum', 'active', 'admin'])
        ->prefix('superuser')
        ->group(function () {
            Route::get('/overview', [SuperUserController::class, 'overview']);
            Route::get('/live-sessions', [SuperUserController::class, 'liveSessions']);
            Route::get('/screen-traces', [SuperUserController::class, 'screenTraces']);
            Route::get('/users-search', [SuperUserController::class, 'searchUsers']);
            Route::post('/sessions/{sessionId}/terminate', [SuperUserController::class, 'terminateSession']);
            Route::get('/owners', [SuperUserController::class, 'owners']);
            Route::post('/notifications/send', [SuperUserController::class, 'sendNotification']);
            Route::get('/errors', [SuperUserController::class, 'systemErrors']);
            Route::post('/errors/{id}/resolve', [SuperUserController::class, 'resolveError']);
            Route::delete('/errors', [SuperUserController::class, 'clearErrors']);
            Route::delete('/errors/{id}', [SuperUserController::class, 'deleteError']);
            Route::get('/complaints', [SuperUserController::class, 'complaints']);
            Route::post('/complaints/{id}/status', [SuperUserController::class, 'updateComplaintStatus']);

            // OTA Release Management
            Route::get('/releases', [SuperUserReleaseController::class, 'index']);
            Route::post('/releases', [SuperUserReleaseController::class, 'store']);
            Route::post('/releases/{release}/toggle-mandatory', [SuperUserReleaseController::class, 'toggleMandatory']);
            Route::post('/releases/{release}/toggle-active', [SuperUserReleaseController::class, 'toggleActive']);
            Route::post('/releases/{release}/recall', [SuperUserReleaseController::class, 'recall']);
            Route::delete('/releases/{release}', [SuperUserReleaseController::class, 'destroy']);

            // Web Resources & App Links
            Route::get('/app-links', [AppConfigController::class, 'links']);
            Route::post('/app-links', [AppConfigController::class, 'updateLinks']);
            Route::put('/app-links', [AppConfigController::class, 'updateLinks']);

            // Sync Replay & Dead-Letter Queue (DLQ) Management
            Route::post('/sync/replay-bundle', [SyncReplayController::class, 'replayBundle']);
            Route::get('/sync/dlq', [SyncReplayController::class, 'listDlq']);
            Route::post('/sync/dlq/{id}/retry', [SyncReplayController::class, 'reprocessDlq']);
            Route::post('/sync/dlq/{id}/discard', [SyncReplayController::class, 'discardDlq']);
            Route::post('/sync/sessions/{sessionId}/request-diagnostic', [SyncReplayController::class, 'requestRemoteDiagnostic']);
            Route::post('/sync/sessions/{sessionId}/command', [SyncReplayController::class, 'sendCommand']);
            Route::get('/sync/sessions/{sessionId}/diagnostic', [SyncReplayController::class, 'getRemoteDiagnostic']);
            Route::get('/sync/sessions/{sessionId}/download', [SyncReplayController::class, 'downloadDiagnostic']);

            // SuperUser Subscription, Plans, Payments, Licensing, Kill-Switch & Gateway Administration (Platform SuperUser only)
            Route::middleware('superuser')->group(function () {
                // Batched Data Backup, Export, Online LocalSQL & Restore (Platform SuperUser only)
                Route::withoutMiddleware(['throttle:api'])->middleware('throttle:300,1')->prefix('data-transfer')->group(function () {
                    Route::get('/users', [SuperUserDataTransferController::class, 'users']);
                    Route::get('/manifest', [SuperUserDataTransferController::class, 'manifest']);
                    Route::get('/export-chunk', [SuperUserDataTransferController::class, 'exportChunk']);
                    Route::post('/import-prepare', [SuperUserDataTransferController::class, 'importPrepare']);
                    Route::post('/import-chunk', [SuperUserDataTransferController::class, 'importChunk']);
                    Route::post('/sessions/{sessionId}/request-local-sql', [SuperUserDataTransferController::class, 'requestLocalSqlDump']);
                    Route::get('/local-sql/{jobId}/status', [SuperUserDataTransferController::class, 'localSqlStatus']);
                    Route::get('/local-sql/{jobId}/download', [SuperUserDataTransferController::class, 'downloadLocalSql']);
                });

                Route::get('/feature-flags', [SuperUserController::class, 'featureFlags']);
                Route::post('/feature-flags/toggle', [SuperUserController::class, 'toggleFeature']);
                Route::post('/feature-flags', [SuperUserController::class, 'saveFeature']);
                Route::get('/user-overrides', [SuperUserController::class, 'userOverrides']);
                Route::post('/user-overrides/toggle', [SuperUserController::class, 'toggleUserOverride']);
                Route::delete('/user-overrides', [SuperUserController::class, 'removeUserOverride']);

                Route::get('/plans', [SuperUserSubscriptionController::class, 'indexPlans']);
                Route::post('/plans', [SuperUserSubscriptionController::class, 'storePublicPlan']);
                Route::put('/plans/{planId}', [SuperUserSubscriptionController::class, 'updatePublicPlan'])->whereNumber('planId');
                Route::patch('/plans/{planId}/status', [SuperUserSubscriptionController::class, 'togglePlanStatus'])->whereNumber('planId');
                Route::get('/plans/{planId}/dependencies', [SuperUserSubscriptionController::class, 'checkPlanDependencies'])->whereNumber('planId');
                Route::delete('/plans/{planId}', [SuperUserSubscriptionController::class, 'destroyPlan'])->whereNumber('planId');
                Route::post('/plans/private', [SuperUserSubscriptionController::class, 'storePrivatePlan']);
                Route::post('/plans/perpetual', [SuperUserSubscriptionController::class, 'storePerpetualPlan']);

                Route::get('/businesses/search', [SuperUserController::class, 'searchBusinesses']);

                Route::get('/businesses/{businessId}/subscriptions', [SuperUserSubscriptionController::class, 'businessOverview']);
                Route::get('/businesses/{businessId}/subscription-audits', [SuperUserSubscriptionController::class, 'businessAudits']);
                Route::post('/businesses/{businessId}/subscriptions/private-assign', [SuperUserSubscriptionController::class, 'assignPrivatePlan']);
                Route::post('/businesses/{businessId}/subscriptions/{subscriptionId}/verify-private-payment', [SuperUserSubscriptionController::class, 'verifyPrivatePlanPayment']);
                Route::post('/businesses/{businessId}/subscriptions/{subscriptionId}/activate-private', [SuperUserSubscriptionController::class, 'activatePrivateSubscription']);
                Route::post('/businesses/{businessId}/subscriptions/{subscriptionId}/cancel', [SuperUserSubscriptionController::class, 'cancelSubscription']);
                Route::post('/businesses/{businessId}/perpetual-licenses/assign', [SuperUserSubscriptionController::class, 'assignPerpetualLicense']);
                Route::post('/businesses/{businessId}/perpetual-licenses/{subscriptionId}/verify-payment', [SuperUserSubscriptionController::class, 'verifyPerpetualPayment']);
                Route::post('/businesses/{businessId}/perpetual-licenses/{subscriptionId}/revoke', [SuperUserSubscriptionController::class, 'revokePerpetualLicense']);
                Route::post('/businesses/{businessId}/subscriptions/suspend', [SuperUserSubscriptionController::class, 'suspendSubscription']);
                Route::post('/businesses/{businessId}/subscriptions/restore', [SuperUserSubscriptionController::class, 'restoreSubscription']);
                Route::put('/businesses/{businessId}/feature-overrides', [SuperUserSubscriptionController::class, 'upsertFeatureOverrides']);
                Route::put('/businesses/{businessId}/limit-overrides', [SuperUserSubscriptionController::class, 'upsertLimitOverrides']);

                Route::get('/payments', [SuperUserSubscriptionController::class, 'indexPayments']);
                Route::get('/payments/{paymentId}', [SuperUserSubscriptionController::class, 'showPayment']);
                Route::post('/payments/{paymentId}/verify-manual', [SuperUserSubscriptionController::class, 'verifyManualPayment']);
                Route::post('/payments/{paymentId}/reconcile', [SuperUserSubscriptionController::class, 'reconcilePayment']);
                Route::post('/payments/{paymentId}/refund-request', [SuperUserSubscriptionController::class, 'requestRefund']);
                Route::post('/payments/{paymentId}/refund-processing', [SuperUserSubscriptionController::class, 'markRefundProcessing']);
                Route::post('/payments/{paymentId}/refund-confirm', [SuperUserSubscriptionController::class, 'confirmRefund']);

                Route::get('/signing-keys', [SuperUserSubscriptionController::class, 'indexSigningKeys']);
                Route::post('/signing-keys/register', [SuperUserSubscriptionController::class, 'registerSigningKey']);
                Route::post('/signing-keys/rotate', [SuperUserSubscriptionController::class, 'rotateSigningKey']);
                Route::post('/signing-keys/{keyId}/revoke', [SuperUserSubscriptionController::class, 'revokeSigningKey']);

                Route::get('/businesses/{businessId}/licenses', [SuperUserSubscriptionController::class, 'businessLicenses']);
                Route::post('/businesses/{businessId}/licenses/issue', [SuperUserSubscriptionController::class, 'issueBusinessLicense']);
                Route::post('/businesses/{businessId}/licenses/{licenseId}/revoke', [SuperUserSubscriptionController::class, 'revokeBusinessLicense']);

                Route::get('/payment-gateways', [SuperUserSubscriptionController::class, 'indexGateways']);
                Route::put('/payment-gateways/{provider}', [SuperUserSubscriptionController::class, 'updateGateway']);

                // Dynamic Business Configuration — Product Field Definitions (Platform SuperUser only)
                Route::get('/field-definitions', [ProductFieldDefinitionController::class, 'indexSuperUser']);
                Route::post('/field-definitions', [ProductFieldDefinitionController::class, 'storeSuperUser']);
                Route::put('/field-definitions/{id}', [ProductFieldDefinitionController::class, 'updateSuperUser']);
                Route::patch('/field-definitions/{id}/toggle', [ProductFieldDefinitionController::class, 'toggleSuperUser']);
                Route::get('/field-definitions/{id}/dependencies', [ProductFieldDefinitionController::class, 'dependenciesSuperUser']);
                Route::delete('/field-definitions/{id}', [ProductFieldDefinitionController::class, 'destroySuperUser']);
                Route::post('/field-definitions/reorder', [ProductFieldDefinitionController::class, 'reorderSuperUser']);
            });

            // Super User Master Data Management Routes
            Route::prefix('master-data')->group(function () {
                Route::get('/overview', [SuperAdminMasterDataController::class, 'overview']);
                Route::post('/upload-image', [SuperAdminMasterDataController::class, 'uploadImage']);
                Route::get('/audit-logs', [SuperAdminMasterDataController::class, 'auditLogs']);

                Route::get('/business-types', [SuperAdminMasterDataController::class, 'businessTypes']);
                Route::get('/outlet-types', [SuperAdminMasterDataController::class, 'outletTypes']);
                Route::get('/categories', [SuperAdminMasterDataController::class, 'categories']);
                Route::get('/subcategories', [SuperAdminMasterDataController::class, 'subcategories']);
                Route::get('/brands', [SuperAdminMasterDataController::class, 'brands']);
                Route::get('/products', [SuperAdminMasterDataController::class, 'centralProducts']);
                Route::get('/products/{id}', [SuperAdminMasterDataController::class, 'showCentralProduct']);

                Route::middleware('superuser')->group(function () {
                    Route::post('/business-types', [SuperAdminMasterDataController::class, 'storeBusinessType']);
                    Route::put('/business-types/{id}', [SuperAdminMasterDataController::class, 'updateBusinessType']);
                    Route::get('/business-types/{id}/dependencies', [SuperAdminMasterDataController::class, 'checkBusinessTypeDependencies']);
                    Route::delete('/business-types/{id}', [SuperAdminMasterDataController::class, 'destroyBusinessType']);

                    Route::post('/outlet-types', [SuperAdminMasterDataController::class, 'storeOutletType']);
                    Route::put('/outlet-types/{id}', [SuperAdminMasterDataController::class, 'updateOutletType']);
                    Route::get('/outlet-types/{id}/dependencies', [SuperAdminMasterDataController::class, 'checkOutletTypeDependencies']);
                    Route::delete('/outlet-types/{id}', [SuperAdminMasterDataController::class, 'destroyOutletType']);

                    Route::post('/categories', [SuperAdminMasterDataController::class, 'storeCategory']);
                    Route::put('/categories/{id}', [SuperAdminMasterDataController::class, 'updateCategory']);
                    Route::get('/categories/{id}/dependencies', [SuperAdminMasterDataController::class, 'checkCategoryDependencies']);
                    Route::delete('/categories/{id}', [SuperAdminMasterDataController::class, 'destroyCategory']);

                    Route::post('/subcategories', [SuperAdminMasterDataController::class, 'storeSubcategory']);
                    Route::put('/subcategories/{id}', [SuperAdminMasterDataController::class, 'updateSubcategory']);
                    Route::get('/subcategories/{id}/dependencies', [SuperAdminMasterDataController::class, 'checkSubcategoryDependencies']);
                    Route::delete('/subcategories/{id}', [SuperAdminMasterDataController::class, 'destroySubcategory']);

                    Route::post('/brands', [SuperAdminMasterDataController::class, 'storeBrand']);
                    Route::put('/brands/{id}', [SuperAdminMasterDataController::class, 'updateBrand']);
                    Route::get('/brands/{id}/dependencies', [SuperAdminMasterDataController::class, 'checkBrandDependencies']);
                    Route::delete('/brands/{id}', [SuperAdminMasterDataController::class, 'destroyBrand']);

                    Route::post('/products', [SuperAdminMasterDataController::class, 'storeCentralProduct']);
                    Route::put('/products/{id}', [SuperAdminMasterDataController::class, 'updateCentralProduct']);
                    Route::post('/products/{id}/archive', [SuperAdminMasterDataController::class, 'archiveCentralProduct']);
                    Route::post('/products/{id}/restore', [SuperAdminMasterDataController::class, 'restoreCentralProduct']);
                    Route::get('/products/{id}/dependencies', [SuperAdminMasterDataController::class, 'checkCentralProductDependencies']);
                    Route::delete('/products/{id}', [SuperAdminMasterDataController::class, 'destroyCentralProduct']);
                });
            });
        });

    // Reports & Statutory Analytics Routes (Direct & Authenticated reporting)
    Route::middleware(['auth:sanctum', 'active', 'subscribed'])->group(function () {
        Route::get('/reports/overview', [ReportController::class, 'overview'])
            ->middleware('permission:reports.read,reports.view,reports');
        Route::get('/reports/sales', [ReportController::class, 'sales'])
            ->middleware('permission:reports.read,reports.view,reports');
        Route::get('/reports/purchases', [ReportController::class, 'purchases'])
            ->middleware('permission:reports.read,reports.view,reports');
        Route::get('/reports/inventory', [ReportController::class, 'inventory'])
            ->middleware('permission:reports.read,reports.view,reports');
        Route::get('/reports/profit-loss', [ReportController::class, 'profitLoss'])
            ->middleware(['subscribed:reports.gst_tax', 'permission:reports.read,reports.view,reports']);
        Route::get('/reports/returns', [ReportController::class, 'returnsSummary'])
            ->middleware('permission:reports.read,reports.view,reports');
        Route::get('/reports/tax', [ReportController::class, 'tax'])
            ->middleware(['subscribed:reports.gst_tax', 'permission:reports.read,reports.view,reports']);
        Route::get('/reports/reconciliation', [ReportController::class, 'reconciliation'])
            ->middleware(['subscribed:reports.gst_tax', 'permission:reports.read,reports.view,reports']);
    });

    // Authenticated Media Access
    Route::get('/users/{id}/photo', [UserController::class, 'photo'])
        ->middleware(['auth:sanctum', 'active'])
        ->name('api.v1.users.photo');
    Route::get('/businesses/{id}/logo', [BusinessController::class, 'logo'])
        ->middleware(['auth:sanctum', 'active'])
        ->name('api.v1.businesses.logo');
    Route::get('/businesses/{id}/signature', [BusinessController::class, 'signature'])
        ->middleware(['auth:sanctum', 'active'])
        ->name('api.v1.businesses.signature');

    // Admin Routes
    Route::middleware(['auth:sanctum', 'active', 'admin'])->prefix('admin')->group(function () {
        Route::put('/app-config/maintenance', [AppConfigController::class, 'updateMaintenance']);
        Route::patch('/users/{id}/status', [AdminController::class, 'updateUserStatus']);
        Route::patch('/users/{userId}/documents/{docId}', [AdminController::class, 'reviewDocument']);
        Route::get('/users/{userId}/documents/{docId}/file', [AdminController::class, 'streamDocumentFile']);
    });

    // Master Data Management Routes (Super Admin) - /api/v1/super-admin/*
    Route::middleware(['auth:sanctum', 'active', 'admin'])->prefix('super-admin')->group(function () {
        Route::get('/master-data/overview', [SuperAdminMasterDataController::class, 'overview']);
        Route::post('/master-data/upload-image', [SuperAdminMasterDataController::class, 'uploadImage']);
        Route::get('/audit-logs', [SuperAdminMasterDataController::class, 'auditLogs']);

        Route::get('/business-types', [SuperAdminMasterDataController::class, 'businessTypes']);
        Route::get('/outlet-types', [SuperAdminMasterDataController::class, 'outletTypes']);
        Route::get('/categories', [SuperAdminMasterDataController::class, 'categories']);
        Route::get('/subcategories', [SuperAdminMasterDataController::class, 'subcategories']);
        Route::get('/brands', [SuperAdminMasterDataController::class, 'brands']);
        Route::get('/products', [SuperAdminMasterDataController::class, 'centralProducts']);
        Route::get('/products/{id}', [SuperAdminMasterDataController::class, 'showCentralProduct']);
        Route::get('/units', [SuperAdminMasterDataController::class, 'units']);
        Route::get('/unit-conversions', [SuperAdminMasterDataController::class, 'unitConversions']);
        Route::post('/unit-conversions/convert', [SuperAdminMasterDataController::class, 'convertUnit']);
        Route::get('/specification-templates', [SuperAdminMasterDataController::class, 'specificationTemplates']);
        Route::get('/products/{productId}/variants', [SuperAdminMasterDataController::class, 'productVariants']);

        // Global Master Data mutations, lifecycle toggles, dependency previews & safe deletions (Platform SuperUser only)
        Route::middleware('superuser')->group(function () {
            // Business Types
            Route::post('/business-types', [SuperAdminMasterDataController::class, 'storeBusinessType']);
            Route::put('/business-types/{id}', [SuperAdminMasterDataController::class, 'updateBusinessType']);
            Route::get('/business-types/{id}/dependencies', [SuperAdminMasterDataController::class, 'checkBusinessTypeDependencies']);
            Route::delete('/business-types/{id}', [SuperAdminMasterDataController::class, 'destroyBusinessType']);

            // Outlet Types
            Route::post('/outlet-types', [SuperAdminMasterDataController::class, 'storeOutletType']);
            Route::put('/outlet-types/{id}', [SuperAdminMasterDataController::class, 'updateOutletType']);
            Route::get('/outlet-types/{id}/dependencies', [SuperAdminMasterDataController::class, 'checkOutletTypeDependencies']);
            Route::delete('/outlet-types/{id}', [SuperAdminMasterDataController::class, 'destroyOutletType']);

            // Product Categories
            Route::post('/categories', [SuperAdminMasterDataController::class, 'storeCategory']);
            Route::put('/categories/{id}', [SuperAdminMasterDataController::class, 'updateCategory']);
            Route::get('/categories/{id}/dependencies', [SuperAdminMasterDataController::class, 'checkCategoryDependencies']);
            Route::delete('/categories/{id}', [SuperAdminMasterDataController::class, 'destroyCategory']);

            // Product Subcategories
            Route::post('/subcategories', [SuperAdminMasterDataController::class, 'storeSubcategory']);
            Route::put('/subcategories/{id}', [SuperAdminMasterDataController::class, 'updateSubcategory']);
            Route::get('/subcategories/{id}/dependencies', [SuperAdminMasterDataController::class, 'checkSubcategoryDependencies']);
            Route::delete('/subcategories/{id}', [SuperAdminMasterDataController::class, 'destroySubcategory']);

            // Brands
            Route::post('/brands', [SuperAdminMasterDataController::class, 'storeBrand']);
            Route::put('/brands/{id}', [SuperAdminMasterDataController::class, 'updateBrand']);
            Route::get('/brands/{id}/dependencies', [SuperAdminMasterDataController::class, 'checkBrandDependencies']);
            Route::delete('/brands/{id}', [SuperAdminMasterDataController::class, 'destroyBrand']);

            // Central Products Catalogue
            Route::post('/products', [SuperAdminMasterDataController::class, 'storeCentralProduct']);
            Route::put('/products/{id}', [SuperAdminMasterDataController::class, 'updateCentralProduct']);
            Route::post('/products/{id}/archive', [SuperAdminMasterDataController::class, 'archiveCentralProduct']);
            Route::post('/products/{id}/restore', [SuperAdminMasterDataController::class, 'restoreCentralProduct']);
            Route::get('/products/{id}/dependencies', [SuperAdminMasterDataController::class, 'checkCentralProductDependencies']);
            Route::delete('/products/{id}', [SuperAdminMasterDataController::class, 'destroyCentralProduct']);

            // Phase 3: Unit Conversions
            Route::post('/unit-conversions', [SuperAdminMasterDataController::class, 'storeUnitConversion']);
            Route::put('/unit-conversions/{id}', [SuperAdminMasterDataController::class, 'updateUnitConversion']);
            Route::get('/unit-conversions/{id}/dependencies', [SuperAdminMasterDataController::class, 'checkUnitConversionDependencies']);
            Route::delete('/unit-conversions/{id}', [SuperAdminMasterDataController::class, 'destroyUnitConversion']);

            // Phase 3: Specification Templates
            Route::post('/specification-templates', [SuperAdminMasterDataController::class, 'storeSpecificationTemplate']);
            Route::put('/specification-templates/{id}', [SuperAdminMasterDataController::class, 'updateSpecificationTemplate']);
            Route::get('/specification-templates/{id}/dependencies', [SuperAdminMasterDataController::class, 'checkSpecificationTemplateDependencies']);
            Route::delete('/specification-templates/{id}', [SuperAdminMasterDataController::class, 'destroySpecificationTemplate']);

            // Phase 3: Central Product Variants
            Route::post('/products/{productId}/variants', [SuperAdminMasterDataController::class, 'storeProductVariant']);
            Route::put('/products/{productId}/variants/{variantId}', [SuperAdminMasterDataController::class, 'updateProductVariant']);
            Route::get('/products/{productId}/variants/{variantId}/dependencies', [SuperAdminMasterDataController::class, 'checkProductVariantDependencies']);
            Route::delete('/products/{productId}/variants/{variantId}', [SuperAdminMasterDataController::class, 'destroyProductVariant']);
        });

        // Terms & Conditions Management
        Route::get('/terms', [SuperAdminTermsController::class, 'index']);
        Route::get('/terms/current', [SuperAdminTermsController::class, 'current']);
        Route::get('/terms/history', [SuperAdminTermsController::class, 'history']);
        Route::post('/terms', [SuperAdminTermsController::class, 'store']);
        Route::put('/terms/{id}', [SuperAdminTermsController::class, 'update']);
        Route::post('/terms/{id}/publish', [SuperAdminTermsController::class, 'publish']);
    });
});

// Public Terms & Conditions endpoint - /api/terms/current
Route::get('/terms/current', [TermsController::class, 'current']);

// Root Super Admin Routes - /api/super-admin/*
Route::middleware(['auth:sanctum', 'active', 'admin'])->prefix('super-admin')->group(function () {
    Route::get('/master-data/overview', [SuperAdminMasterDataController::class, 'overview']);
    Route::post('/master-data/upload-image', [SuperAdminMasterDataController::class, 'uploadImage']);
    Route::get('/audit-logs', [SuperAdminMasterDataController::class, 'auditLogs']);

    Route::get('/business-types', [SuperAdminMasterDataController::class, 'businessTypes']);
    Route::get('/outlet-types', [SuperAdminMasterDataController::class, 'outletTypes']);
    Route::get('/categories', [SuperAdminMasterDataController::class, 'categories']);
    Route::get('/subcategories', [SuperAdminMasterDataController::class, 'subcategories']);
    Route::get('/brands', [SuperAdminMasterDataController::class, 'brands']);
    Route::get('/products', [SuperAdminMasterDataController::class, 'centralProducts']);
    Route::get('/products/{id}', [SuperAdminMasterDataController::class, 'showCentralProduct']);
    Route::get('/units', [SuperAdminMasterDataController::class, 'units']);
    Route::get('/unit-conversions', [SuperAdminMasterDataController::class, 'unitConversions']);
    Route::post('/unit-conversions/convert', [SuperAdminMasterDataController::class, 'convertUnit']);
    Route::get('/specification-templates', [SuperAdminMasterDataController::class, 'specificationTemplates']);
    Route::get('/products/{productId}/variants', [SuperAdminMasterDataController::class, 'productVariants']);

    Route::middleware('superuser')->group(function () {
        // Business Types
        Route::post('/business-types', [SuperAdminMasterDataController::class, 'storeBusinessType']);
        Route::put('/business-types/{id}', [SuperAdminMasterDataController::class, 'updateBusinessType']);
        Route::get('/business-types/{id}/dependencies', [SuperAdminMasterDataController::class, 'checkBusinessTypeDependencies']);
        Route::delete('/business-types/{id}', [SuperAdminMasterDataController::class, 'destroyBusinessType']);

        // Outlet Types
        Route::post('/outlet-types', [SuperAdminMasterDataController::class, 'storeOutletType']);
        Route::put('/outlet-types/{id}', [SuperAdminMasterDataController::class, 'updateOutletType']);
        Route::get('/outlet-types/{id}/dependencies', [SuperAdminMasterDataController::class, 'checkOutletTypeDependencies']);
        Route::delete('/outlet-types/{id}', [SuperAdminMasterDataController::class, 'destroyOutletType']);

        // Product Categories
        Route::post('/categories', [SuperAdminMasterDataController::class, 'storeCategory']);
        Route::put('/categories/{id}', [SuperAdminMasterDataController::class, 'updateCategory']);
        Route::get('/categories/{id}/dependencies', [SuperAdminMasterDataController::class, 'checkCategoryDependencies']);
        Route::delete('/categories/{id}', [SuperAdminMasterDataController::class, 'destroyCategory']);

        // Product Subcategories
        Route::post('/subcategories', [SuperAdminMasterDataController::class, 'storeSubcategory']);
        Route::put('/subcategories/{id}', [SuperAdminMasterDataController::class, 'updateSubcategory']);
        Route::get('/subcategories/{id}/dependencies', [SuperAdminMasterDataController::class, 'checkSubcategoryDependencies']);
        Route::delete('/subcategories/{id}', [SuperAdminMasterDataController::class, 'destroySubcategory']);

        // Brands
        Route::post('/brands', [SuperAdminMasterDataController::class, 'storeBrand']);
        Route::put('/brands/{id}', [SuperAdminMasterDataController::class, 'updateBrand']);
        Route::get('/brands/{id}/dependencies', [SuperAdminMasterDataController::class, 'checkBrandDependencies']);
        Route::delete('/brands/{id}', [SuperAdminMasterDataController::class, 'destroyBrand']);

        // Central Products Catalogue
        Route::post('/products', [SuperAdminMasterDataController::class, 'storeCentralProduct']);
        Route::put('/products/{id}', [SuperAdminMasterDataController::class, 'updateCentralProduct']);
        Route::post('/products/{id}/archive', [SuperAdminMasterDataController::class, 'archiveCentralProduct']);
        Route::post('/products/{id}/restore', [SuperAdminMasterDataController::class, 'restoreCentralProduct']);
        Route::get('/products/{id}/dependencies', [SuperAdminMasterDataController::class, 'checkCentralProductDependencies']);
        Route::delete('/products/{id}', [SuperAdminMasterDataController::class, 'destroyCentralProduct']);

        // Phase 3: Unit Conversions
        Route::post('/unit-conversions', [SuperAdminMasterDataController::class, 'storeUnitConversion']);
        Route::put('/unit-conversions/{id}', [SuperAdminMasterDataController::class, 'updateUnitConversion']);
        Route::get('/unit-conversions/{id}/dependencies', [SuperAdminMasterDataController::class, 'checkUnitConversionDependencies']);
        Route::delete('/unit-conversions/{id}', [SuperAdminMasterDataController::class, 'destroyUnitConversion']);

        // Phase 3: Specification Templates
        Route::post('/specification-templates', [SuperAdminMasterDataController::class, 'storeSpecificationTemplate']);
        Route::put('/specification-templates/{id}', [SuperAdminMasterDataController::class, 'updateSpecificationTemplate']);
        Route::get('/specification-templates/{id}/dependencies', [SuperAdminMasterDataController::class, 'checkSpecificationTemplateDependencies']);
        Route::delete('/specification-templates/{id}', [SuperAdminMasterDataController::class, 'destroySpecificationTemplate']);

        // Phase 3: Central Product Variants
        Route::post('/products/{productId}/variants', [SuperAdminMasterDataController::class, 'storeProductVariant']);
        Route::put('/products/{productId}/variants/{variantId}', [SuperAdminMasterDataController::class, 'updateProductVariant']);
        Route::get('/products/{productId}/variants/{variantId}/dependencies', [SuperAdminMasterDataController::class, 'checkProductVariantDependencies']);
        Route::delete('/products/{productId}/variants/{variantId}', [SuperAdminMasterDataController::class, 'destroyProductVariant']);
    });

    // Terms & Conditions Management
    Route::get('/terms', [SuperAdminTermsController::class, 'index']);
    Route::get('/terms/current', [SuperAdminTermsController::class, 'current']);
    Route::get('/terms/history', [SuperAdminTermsController::class, 'history']);
    Route::post('/terms', [SuperAdminTermsController::class, 'store']);
    Route::put('/terms/{id}', [SuperAdminTermsController::class, 'update']);
    Route::post('/terms/{id}/publish', [SuperAdminTermsController::class, 'publish']);
});
