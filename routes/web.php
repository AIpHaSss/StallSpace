<?php

use App\Http\Controllers\Admin;
use App\Http\Controllers\Admin\MarketStaffController;
use App\Http\Controllers\ContractFinalizationController;
use App\Http\Controllers\MarketStaff\AuthController as MarketStaffAuthController;
use App\Http\Controllers\MarketStaff\DashboardController as MarketStaffDashboardController;
use App\Http\Controllers\MarketStaff\DelinquencyCaseController as MarketStaffDelinquencyCaseController;
use App\Http\Controllers\MarketStaff\NotificationController as MarketStaffNotificationController;
use App\Http\Controllers\MarketStaff\PaymentController as MarketStaffPaymentController;
use App\Http\Controllers\MarketStaff\ProfileController as MarketStaffProfileController;
use App\Http\Controllers\MarketStaff\ReservationRequestController as MarketStaffReservationRequestController;
use App\Http\Controllers\MarketStaff\ReservationStallVerificationController as MarketStaffReservationStallVerificationController;
use App\Http\Controllers\MarketStaff\StallController as MarketStaffStallController;
use App\Http\Controllers\MarketStaff\VendorController as MarketStaffVendorController;
use App\Http\Controllers\MarketStaff\VendorRequestController as MarketStaffVendorRequestController;
use App\Http\Controllers\RentalEmailDeliveryController;
use App\Http\Controllers\SuperAdmin;
use App\Http\Controllers\VendorAccountController;
use App\Http\Controllers\VendorDocumentController;
use App\Http\Controllers\VendorNotificationController;
use App\Http\Controllers\VendorPortalController;
use App\Http\Controllers\VendorReservationRequestController;
use App\Http\Controllers\VendorSelfRegistrationController;
use App\Http\Middleware\EnsureAdmin;
use App\Http\Middleware\EnsureSuperAdmin;
use App\Http\Middleware\EnsureVendor;
use App\Http\Middleware\RedirectPendingVendorFromReservationRequests;
use Illuminate\Support\Facades\Route;

/* ---------- Vendor portal ---------- */

Route::get('/', [VendorPortalController::class, 'welcome'])
    ->name('welcome');

Route::get('/register', [VendorSelfRegistrationController::class, 'create'])
    ->name('vendor.register');

Route::post('/register', [VendorSelfRegistrationController::class, 'store'])
    ->middleware('throttle:vendor-registration')
    ->name('vendor.register.submit');

Route::get('/login', [VendorAccountController::class, 'loginForm'])
    ->name('vendor.login');

Route::post('/login', [VendorAccountController::class, 'requestCode'])
    ->middleware('throttle:vendor-login-code-request')
    ->name('vendor.login.submit');

Route::get('/login/code', [VendorAccountController::class, 'verificationForm'])
    ->name('vendor.login.code');

Route::post('/login/code', [VendorAccountController::class, 'verifyCode'])
    ->middleware('throttle:vendor-login-code-verify')
    ->name('vendor.login.verify');

Route::get('/activate', fn () => redirect()->route('vendor.login'))
    ->name('vendor.activation.form');

Route::post('/activate', fn () => redirect()->route('vendor.login'))
    ->name('vendor.activation.submit');

Route::post('/activate/resend', fn () => redirect()->route('vendor.login'))
    ->name('vendor.activation.resend');

Route::get('/verify', fn () => redirect()->route('vendor.login'))
    ->name('vendor.verify');

Route::post('/verify', fn () => redirect()->route('vendor.login'))
    ->name('vendor.verify.submit');

Route::middleware(EnsureVendor::class)->group(function () {

    Route::get('/my-stalls', [VendorPortalController::class, 'dashboard'])
        ->name('vendor.dashboard');

    Route::get('/notifications', [VendorNotificationController::class, 'index'])
        ->name('vendor.notifications.index');

    Route::post('/notifications/read-all', [VendorNotificationController::class, 'markAllAsRead'])
        ->name('vendor.notifications.read-all');

    Route::post('/notifications/{notificationId}/read', [VendorNotificationController::class, 'markAsRead'])
        ->whereUuid('notificationId')
        ->name('vendor.notifications.read');

    Route::get('/account', [VendorPortalController::class, 'account'])
        ->name('vendor.account');

    Route::get('/my-rentals-and-payments', [VendorPortalController::class, 'payments'])
        ->name('vendor.payments.index');

    Route::get('/my-documents', [VendorPortalController::class, 'documents'])
        ->name('vendor.documents.index');

    Route::post('/my-documents', [VendorDocumentController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('vendor.documents.store');

    Route::get('/my-documents/{document}/file', [VendorPortalController::class, 'viewDocument'])
        ->name('vendor.documents.file');

    Route::get('/my-reservation-requests/activation-required', [
        VendorReservationRequestController::class,
        'activationRequired',
    ])->name('vendor.reservations.activation-required');

    Route::middleware(RedirectPendingVendorFromReservationRequests::class)->group(function (): void {
        Route::get('/my-reservation-requests', [VendorReservationRequestController::class, 'index'])
            ->name('vendor.reservations.index');

        Route::get('/my-reservation-requests/create', [VendorReservationRequestController::class, 'create'])
            ->name('vendor.reservations.create');

        Route::get('/my-reservation-requests/availability', [VendorReservationRequestController::class, 'availability'])
            ->middleware('throttle:60,1')
            ->name('vendor.reservations.availability');

        Route::post('/my-reservation-requests', [VendorReservationRequestController::class, 'store'])
            ->middleware('throttle:10,1')
            ->name('vendor.reservations.store');

        Route::get('/my-reservation-requests/{requestId}', [VendorReservationRequestController::class, 'show'])
            ->whereNumber('requestId')
            ->name('vendor.reservations.show');
    });

    Route::post('/vendor/logout', [VendorPortalController::class, 'logout'])
        ->name('vendor.logout');
});

/* ---------- Market Staff side ---------- */

Route::prefix('market-staff')->name('market-staff.')->group(function () {

    Route::get('/', fn () => redirect()->route('market-staff.login'))
        ->name('home');

    Route::get('activate/{token}', [MarketStaffAuthController::class, 'activationForm'])
        ->where('token', '[a-f0-9]{64}')
        ->name('activation.form');

    Route::post('activate/{token}', [MarketStaffAuthController::class, 'activate'])
        ->where('token', '[a-f0-9]{64}')
        ->middleware('throttle:6,1')
        ->name('activation.submit');

    Route::get('login', [MarketStaffAuthController::class, 'loginForm'])
        ->name('login');

    Route::post('login', [MarketStaffAuthController::class, 'login'])
        ->middleware('throttle:market-staff-login')
        ->name('login.submit');

    Route::middleware('market-staff')->group(function () {

        Route::post('logout', [MarketStaffAuthController::class, 'logout'])
            ->name('logout');

        Route::get('dashboard', [MarketStaffDashboardController::class, 'index'])
            ->name('dashboard');

        Route::get('change-password', [MarketStaffAuthController::class, 'editPassword'])
            ->name('password.edit');

        Route::put('change-password', [MarketStaffAuthController::class, 'updatePassword'])
            ->name('password.update');

        Route::get('profile', [MarketStaffProfileController::class, 'edit'])
            ->name('profile.edit');

        Route::put('profile', [MarketStaffProfileController::class, 'update'])
            ->name('profile.update');

        Route::get('my-vendors', [MarketStaffVendorController::class, 'index'])
            ->name('vendors.index');

        Route::get('my-vendors/create', [MarketStaffVendorController::class, 'create'])
            ->name('vendors.create');

        Route::post('my-vendors/registration-requests', [MarketStaffVendorRequestController::class, 'storeRegistration'])
            ->name('vendor-requests.registration.store');

        Route::get('my-vendors/{vendorId}', [MarketStaffVendorController::class, 'show'])
            ->whereNumber('vendorId')
            ->name('vendors.show');

        Route::get('documents/{document}/file', [MarketStaffVendorController::class, 'viewDocument'])
            ->name('documents.file');

        Route::get('my-vendors/{vendorId}/update-request', [MarketStaffVendorController::class, 'editRequest'])
            ->whereNumber('vendorId')
            ->name('vendors.update-request.edit');

        Route::post('my-vendors/{vendorId}/update-request', [MarketStaffVendorRequestController::class, 'storeUpdate'])
            ->whereNumber('vendorId')
            ->name('vendor-requests.update.store');

        Route::get('my-stalls', [MarketStaffStallController::class, 'index'])
            ->name('stalls.index');

        Route::get('my-stalls/{stallId}', [MarketStaffStallController::class, 'show'])
            ->whereNumber('stallId')
            ->name('stalls.show');

        Route::get('reservations', [MarketStaffReservationRequestController::class, 'index'])
            ->name('reservations.index');

        Route::get('reservations/{requestId}', [MarketStaffReservationRequestController::class, 'show'])
            ->whereNumber('requestId')
            ->name('reservations.show');

        Route::get('stall-verifications', [MarketStaffReservationStallVerificationController::class, 'index'])
            ->name('stall-verifications.index');

        Route::get(
            'stall-verifications/{reservationId}/{stallId}',
            [MarketStaffReservationStallVerificationController::class, 'show']
        )->whereNumber('reservationId')->whereNumber('stallId')
            ->name('stall-verifications.show');

        Route::get(
            'stall-verifications/{reservationId}/summary',
            [MarketStaffReservationStallVerificationController::class, 'summary']
        )->whereNumber('reservationId')
            ->name('stall-verifications.summary');

        Route::post(
            'stall-verifications/{reservationId}/summary/endorse',
            [MarketStaffReservationStallVerificationController::class, 'endorseSummary']
        )->whereNumber('reservationId')
            ->name('stall-verifications.summary.endorse');

        Route::patch(
            'stall-verifications/{reservationId}/{stallId}',
            [MarketStaffReservationStallVerificationController::class, 'update']
        )->whereNumber('reservationId')->whereNumber('stallId')
            ->name('stall-verifications.update');

        Route::get('delinquency-cases', [MarketStaffDelinquencyCaseController::class, 'index'])
            ->name('delinquency-cases.index');
        Route::get('delinquency-cases/{caseId}', [MarketStaffDelinquencyCaseController::class, 'show'])
            ->whereNumber('caseId')
            ->name('delinquency-cases.show');
        Route::post(
            'delinquency-cases/{caseId}/endorse',
            [MarketStaffDelinquencyCaseController::class, 'endorse']
        )->whereNumber('caseId')
            ->name('delinquency-cases.endorse');

        Route::patch(
            'reservations/{reservation}/contract-requirements/submitted',
            [ContractFinalizationController::class, 'markRequirementsSubmitted']
        )->name('reservations.contract-requirements.submit');

        Route::patch(
            'reservations/{reservation}/contract-requirements/{requirement}',
            [ContractFinalizationController::class, 'updateRequirement']
        )->name('reservations.contract-requirements.update');

        Route::post(
            'reservations/{reservation}/finalize-contract',
            [ContractFinalizationController::class, 'finalize']
        )->name('reservations.contract-finalize');

        Route::get('payments/reservations', [MarketStaffPaymentController::class, 'reservations'])
            ->name('payments.reservations');

        Route::get(
            'payments/reservations/{reservationId}',
            [MarketStaffPaymentController::class, 'reservation']
        )->whereNumber('reservationId')
            ->name('payments.reservation');

        Route::post(
            'payments/reservations/{reservationId}',
            [MarketStaffPaymentController::class, 'store']
        )->whereNumber('reservationId')
            ->name('payments.store');

        Route::get('payments', [MarketStaffPaymentController::class, 'index'])
            ->name('payments.index');

        Route::get('payments/{paymentId}', [MarketStaffPaymentController::class, 'show'])
            ->whereNumber('paymentId')
            ->name('payments.show');

        Route::get('requests', [MarketStaffVendorRequestController::class, 'index'])
            ->name('requests.index');

        Route::get('requests/{requestId}', [MarketStaffVendorRequestController::class, 'show'])
            ->whereNumber('requestId')
            ->name('requests.show');

        Route::get('notifications', [MarketStaffNotificationController::class, 'index'])
            ->name('notifications.index');

        Route::post('notifications/read-all', [MarketStaffNotificationController::class, 'markAllAsRead'])
            ->name('notifications.read-all');

        Route::post('notifications/{notificationId}/read', [MarketStaffNotificationController::class, 'markAsRead'])
            ->whereUuid('notificationId')
            ->name('notifications.read');
    });
});

/* ---------- Super Administrator side ---------- */

Route::prefix('super-admin')->name('super-admin.')->group(function () {

    Route::get('login', [SuperAdmin\AuthController::class, 'loginForm'])
        ->name('login');

    Route::post('login', [SuperAdmin\AuthController::class, 'login'])
        ->middleware('throttle:super-admin-login')
        ->name('login.submit');

    Route::middleware(EnsureSuperAdmin::class)->group(function () {

        Route::post('logout', [SuperAdmin\AuthController::class, 'logout'])
            ->name('logout');

        Route::get('/', [SuperAdmin\DashboardController::class, 'index'])
            ->name('dashboard');

        Route::get('notifications', [SuperAdmin\NotificationController::class, 'index'])
            ->name('notifications.index');

        Route::post('notifications/read-all', [SuperAdmin\NotificationController::class, 'markAllAsRead'])
            ->name('notifications.read-all');

        Route::post('notifications/{notificationId}/read', [SuperAdmin\NotificationController::class, 'markAsRead'])
            ->whereUuid('notificationId')
            ->name('notifications.read');

        Route::get('system-health', [SuperAdmin\SystemHealthController::class, 'index'])
            ->name('system-health');

        Route::get('security-center', [SuperAdmin\SecurityCenterController::class, 'index'])
            ->name('security-center');

        Route::get('activity-logs', [SuperAdmin\ActivityLogController::class, 'index'])
            ->name('activity-logs.index');

        Route::get('activity-logs/{auditId}', [SuperAdmin\ActivityLogController::class, 'show'])
            ->whereNumber('auditId')
            ->name('activity-logs.show');

        Route::get('rental-email-deliveries', [RentalEmailDeliveryController::class, 'index'])
            ->name('rental-email-deliveries.index');

        Route::get('rental-email-deliveries/{category}/{delivery}', [RentalEmailDeliveryController::class, 'show'])
            ->where('category', 'vendor|admin')
            ->whereNumber('delivery')
            ->name('rental-email-deliveries.show');

        Route::post(
            'rental-email-deliveries/{category}/{delivery}/resend',
            [RentalEmailDeliveryController::class, 'authorizeResend']
        )->where('category', 'vendor|admin')
            ->whereNumber('delivery')
            ->name('rental-email-deliveries.resend');

        Route::get('backups', [SuperAdmin\BackupManagementController::class, 'index'])
            ->name('backups.index');

        Route::post('backups', [SuperAdmin\BackupManagementController::class, 'store'])
            ->name('backups.store');

        Route::get('backups/{filename}/download', [SuperAdmin\BackupManagementController::class, 'download'])
            ->name('backups.download');

        Route::delete('backups/{filename}', [SuperAdmin\BackupManagementController::class, 'destroy'])
            ->name('backups.destroy');

        Route::get('settings', [SuperAdmin\SystemSettingsController::class, 'index'])
            ->name('settings.index');

        Route::patch('settings/general', [SuperAdmin\SystemSettingsController::class, 'updateGeneral'])
            ->name('settings.general');

        Route::patch('settings/application', [SuperAdmin\SystemSettingsController::class, 'updateApplication'])
            ->name('settings.application');

        Route::patch('settings/security', [SuperAdmin\SystemSettingsController::class, 'updateSecurity'])
            ->name('settings.security');

        Route::get('administrators', [SuperAdmin\AdministratorController::class, 'index'])
            ->name('administrators.index');

        Route::get('administrators/create', [SuperAdmin\AdministratorController::class, 'create'])
            ->name('administrators.create');

        Route::post('administrators', [SuperAdmin\AdministratorController::class, 'store'])
            ->name('administrators.store');

        Route::get('administrators/{administrator}/edit', [SuperAdmin\AdministratorController::class, 'edit'])
            ->name('administrators.edit');

        Route::put('administrators/{administrator}', [SuperAdmin\AdministratorController::class, 'update'])
            ->name('administrators.update');

        Route::patch('administrators/{administrator}/status', [SuperAdmin\AdministratorController::class, 'updateStatus'])
            ->name('administrators.status');

        Route::get('administrators/{administrator}/password', [SuperAdmin\AdministratorController::class, 'editPassword'])
            ->name('administrators.password.edit');

        Route::put('administrators/{administrator}/password', [SuperAdmin\AdministratorController::class, 'updatePassword'])
            ->name('administrators.password.update');

        Route::get('administrators/{administrator}', [SuperAdmin\AdministratorController::class, 'show'])
            ->name('administrators.show');
    });
});

/* ---------- Administrator side ---------- */

Route::prefix('admin')->name('admin.')->group(function () {

    Route::get('login', [Admin\AuthController::class, 'loginForm'])
        ->name('login');

    Route::post('login', [Admin\AuthController::class, 'login'])
        ->middleware('throttle:admin-login')
        ->name('login.submit');

    Route::middleware(EnsureAdmin::class)->group(function () {

        Route::post('logout', [Admin\AuthController::class, 'logout'])
            ->name('logout');

        Route::get('change-password', [Admin\AuthController::class, 'editPassword'])
            ->name('password.edit');

        Route::put('change-password', [Admin\AuthController::class, 'updatePassword'])
            ->name('password.update');

        Route::get('/', [Admin\DashboardController::class, 'index'])
            ->name('dashboard');

        Route::get('notifications', [Admin\NotificationController::class, 'index'])
            ->name('notifications.index');

        Route::post('notifications/read-all', [Admin\NotificationController::class, 'markAllAsRead'])
            ->name('notifications.read-all');

        Route::post('notifications/{notificationId}/read', [Admin\NotificationController::class, 'markAsRead'])
            ->whereUuid('notificationId')
            ->name('notifications.read');

        Route::get('rental-email-deliveries', [RentalEmailDeliveryController::class, 'index'])
            ->name('rental-email-deliveries.index');

        Route::get('rental-email-deliveries/{category}/{delivery}', [RentalEmailDeliveryController::class, 'show'])
            ->where('category', 'vendor|admin')
            ->whereNumber('delivery')
            ->name('rental-email-deliveries.show');

        Route::post(
            'rental-email-deliveries/{category}/{delivery}/review',
            [RentalEmailDeliveryController::class, 'markReviewed']
        )->where('category', 'vendor|admin')
            ->whereNumber('delivery')
            ->name('rental-email-deliveries.review');

        /* ---------- Vendor Management ---------- */

        Route::resource('vendors', Admin\VendorController::class)
            ->except(['show']);

        Route::get('vendor-requests', [Admin\VendorApprovalController::class, 'index'])
            ->name('vendor-requests.index');

        Route::get('vendor-requests/{requestId}', [Admin\VendorApprovalController::class, 'show'])
            ->whereNumber('requestId')
            ->name('vendor-requests.show');

        Route::get('vendor-self-registrations', [Admin\VendorSelfRegistrationController::class, 'index'])
            ->name('vendor-self-registrations.index');

        Route::get('vendor-self-registrations/{requestId}', [Admin\VendorSelfRegistrationController::class, 'show'])
            ->whereNumber('requestId')
            ->name('vendor-self-registrations.show');

        Route::post('vendor-self-registrations/{requestId}/approve', [Admin\VendorSelfRegistrationController::class, 'approve'])
            ->whereNumber('requestId')
            ->name('vendor-self-registrations.approve');

        Route::post('vendor-self-registrations/{requestId}/reject', [Admin\VendorSelfRegistrationController::class, 'reject'])
            ->whereNumber('requestId')
            ->name('vendor-self-registrations.reject');

        Route::get('reservation-requests', [Admin\ReservationRequestController::class, 'index'])
            ->name('reservation-requests.index');

        Route::get('reservation-requests/{requestId}', [Admin\ReservationRequestController::class, 'show'])
            ->whereNumber('requestId')
            ->name('reservation-requests.show');

        Route::patch(
            'reservation-requests/{requestId}/stalls/{stallId}/responsible-staff',
            [Admin\ReservationRequestController::class, 'repairStallResponsibility']
        )->whereNumber('requestId')
            ->whereNumber('stallId')
            ->name('reservation-requests.stalls.responsible-staff');

        Route::post('reservation-requests/{requestId}/approve', [Admin\ReservationRequestController::class, 'approve'])
            ->whereNumber('requestId')
            ->name('reservation-requests.approve');

        Route::post('reservation-requests/{requestId}/reject', [Admin\ReservationRequestController::class, 'reject'])
            ->whereNumber('requestId')
            ->name('reservation-requests.reject');

        Route::post('vendor-requests/{requestId}/approve', [Admin\VendorApprovalController::class, 'approve'])
            ->whereNumber('requestId')
            ->name('vendor-requests.approve');

        Route::post('vendor-requests/{requestId}/reject', [Admin\VendorApprovalController::class, 'reject'])
            ->whereNumber('requestId')
            ->name('vendor-requests.reject');

        Route::post('vendors/{vendor}/documents', [Admin\VendorController::class, 'storeDocument'])
            ->name('vendors.documents.store');

        Route::get('documents/{document}/file', [Admin\VendorController::class, 'viewDocument'])
            ->name('documents.file');

        Route::patch('documents/{document}/verification', [Admin\VendorController::class, 'updateDocumentVerification'])
            ->name('documents.verification');

        Route::delete('documents/{document}', [Admin\VendorController::class, 'destroyDocument'])
            ->name('documents.destroy');

        /* ---------- Market Staff Management ---------- */

        Route::resource('market-staff', MarketStaffController::class)
            ->except(['destroy']);

        Route::patch(
            'market-staff/{marketStaff}/transfer-responsibilities',
            [MarketStaffController::class, 'transferResponsibilities']
        )->name('market-staff.transfer-responsibilities');

        Route::patch(
            'market-staff/{marketStaff}/transfer-selected-blocks',
            [MarketStaffController::class, 'transferSelectedBlocks']
        )->name('market-staff.transfer-selected-blocks');

        Route::patch(
            'market-staff/{marketStaff}/status',
            [MarketStaffController::class, 'toggleStatus']
        )->name('market-staff.status');

        Route::post(
            'market-staff/{marketStaff}/activation/resend',
            [MarketStaffController::class, 'resendActivation']
        )->name('market-staff.activation.resend');

        Route::patch(
            'vendors/{vendor}/reassign-staff',
            [MarketStaffController::class, 'reassignVendor']
        )->name('vendors.reassign-staff');

        /* ---------- Stall Management ---------- */

        Route::get('stalls/archived', [Admin\StallController::class, 'archived'])
            ->name('stalls.archived');
        Route::get('stalls/{stall}/archived', [Admin\StallController::class, 'showArchived'])
            ->name('stalls.archived.show');
        Route::patch('stalls/{stall}/restore', [Admin\StallController::class, 'restore'])
            ->name('stalls.restore');

        Route::get('stalls/map/{mapId}', [Admin\StallController::class, 'mapDetails'])
            ->name('stalls.map-details');

        // Temporarily disable selected stalls.
        Route::patch(
            'stalls/maintenance',
            [Admin\StallController::class, 'setMaintenance']
        )->name('stalls.maintenance');

        // Reactivate selected stalls.
        Route::patch(
            'stalls/reactivate',
            [Admin\StallController::class, 'reactivate']
        )->name('stalls.reactivate');

        Route::resource('stalls', Admin\StallController::class)
            ->only(['index', 'store', 'update', 'destroy']);

        /* ---------- Ongoing Rentals ---------- */

        Route::get('ongoing-rentals', [Admin\ReservationController::class, 'ongoingRentals'])
            ->name('ongoing-rentals.index');

        Route::get(
            'responsibility-health',
            [Admin\ResponsibilityHealthController::class, 'index']
        )->name('responsibility-health.index');

        /* ---------- Reservation Management ---------- */

        Route::resource('reservations', Admin\ReservationController::class)
            ->only(['index', 'show']);

        Route::get(
            'reservations/{reservation}/rental-summary',
            [Admin\ReservationController::class, 'rentalSummary']
        )->name('reservations.rental-summary');

        Route::post(
            'reservations/{reservation}/rental-summary/approve',
            [Admin\ReservationController::class, 'approveRentalSummary']
        )->name('reservations.rental-summary.approve');

        Route::post(
            'reservations/{reservation}/rental-summary/return',
            [Admin\ReservationController::class, 'returnRentalSummary']
        )->name('reservations.rental-summary.return');

        Route::patch(
            'reservations/{reservation}/stalls/{stallId}/responsible-staff',
            [Admin\ReservationController::class, 'assignStallResponsibility']
        )->whereNumber('stallId')
            ->name('reservations.stalls.responsible-staff');

        Route::delete('reservations/{reservation}', [Admin\ReservationController::class, 'destroy'])
            ->name('reservations.destroy');

        Route::patch('reservations/{reservation}/status', [Admin\ReservationController::class, 'updateStatus'])
            ->name('reservations.status');

        Route::post('reservations/{reservation}/payments', [Admin\ReservationController::class, 'storePayment'])
            ->name('reservations.payments.store');

        Route::post(
            'reservations/{reservation}/additional-rental-charges/{charge}/payments',
            [Admin\AdditionalRentalChargePaymentController::class, 'store']
        )->name('reservations.additional-rental-charges.payments.store');

        Route::get('delinquency-cases', [Admin\DelinquencyCaseController::class, 'index'])
            ->name('delinquency-cases.index');
        Route::get('delinquency-cases/{caseId}', [Admin\DelinquencyCaseController::class, 'show'])
            ->whereNumber('caseId')
            ->name('delinquency-cases.show');
        Route::patch('delinquency-cases/{caseId}', [Admin\DelinquencyCaseController::class, 'update'])
            ->whereNumber('caseId')
            ->name('delinquency-cases.update');

        Route::patch(
            'reservations/{reservation}/contract-requirements/submitted',
            [ContractFinalizationController::class, 'markRequirementsSubmitted']
        )->name('reservations.contract-requirements.submit');

        Route::patch(
            'reservations/{reservation}/contract-requirements/{requirement}',
            [ContractFinalizationController::class, 'updateRequirement']
        )->name('reservations.contract-requirements.update');

        Route::post(
            'reservations/{reservation}/finalize-contract',
            [ContractFinalizationController::class, 'finalize']
        )->name('reservations.contract-finalize');

        // Add another stall to an existing reservation.
        Route::post(
            'reservations/{reservation}/additional-stalls',
            [Admin\ReservationController::class, 'storeAdditionalStall']
        )->name('reservations.additional-stalls.store');

        /* ---------- Reports ---------- */

        Route::get(
            'reports/reservations-contracts/export',
            [Admin\ReportController::class, 'exportReservationsContracts']
        )->name('reports.reservations-contracts.export');

        Route::get(
            'reports/payments-delinquency/export',
            [Admin\ReportController::class, 'exportPaymentsDelinquency']
        )->name('reports.payments-delinquency.export');

        Route::get(
            'reports/operations-oversight/export',
            [Admin\ReportController::class, 'exportOperationsOversight']
        )->name('reports.operations-oversight.export');

        Route::get('reports', [Admin\ReportController::class, 'index'])
            ->name('reports.index');

        Route::get('reports/markets-stalls/export', [Admin\ReportController::class, 'exportMarketsStalls'])
            ->name('reports.markets-stalls.export');

        Route::get('reports/vendors-documents/export', [Admin\ReportController::class, 'exportVendorsDocuments'])
            ->name('reports.vendors-documents.export');

        Route::get('audit-reports/export', [Admin\AuditReportController::class, 'export'])
            ->name('audit-reports.export');

        Route::get('audit-reports', [Admin\AuditReportController::class, 'index'])
            ->name('audit-reports.index');

    });
});
