<?php

use App\Http\Controllers\Admin\CurrencyController;
use App\Http\Controllers\Admin\LanguageController;
use App\Http\Controllers\Admin\LicenseController;
use App\Http\Controllers\Admin\NotificationController;
use App\Http\Controllers\Admin\OtpController;
use App\Http\Controllers\Admin\PaymentGatewayController;
use App\Http\Controllers\Admin\SiteController;
use App\Http\Controllers\Admin\SmsGatewayController;
use App\Http\Controllers\Admin\ThemeController;
use App\Http\Controllers\Admin\TimezoneController;
use App\Http\Controllers\Platform\AuditController;
use App\Http\Controllers\Platform\BillingDirectoryController;
use App\Http\Controllers\Platform\EventController;
use App\Http\Controllers\Platform\OverviewController;
use App\Http\Controllers\Platform\PlanController;
use App\Http\Controllers\Platform\RestaurantController;
use App\Http\Controllers\Platform\SessionController;
use App\Http\Controllers\Platform\StaffController;
use App\Http\Controllers\Platform\SubscriptionController;
use App\Http\Controllers\Platform\UserController;
use App\Platform\PlatformPermission as Can;
use App\Http\Middleware\AuditPlatformSettings;
use Illuminate\Support\Facades\Route;

/*
| Every route names the permission it needs. "fresh" also asks staff who use an authenticator for a recent code.
| The restaurant switcher header has no effect here.
*/

$can = fn (Can $permission) => 'platform:'.$permission->value;
$fresh = fn (Can $permission) => 'platform:'.$permission->value.',fresh';

Route::controller(SessionController::class)->middleware('platform')->group(function () {
    Route::get('/session', 'show');
    Route::post('/mfa/enrol', 'enrol')->middleware('throttle:6,1,platform-enrol');
    Route::post('/mfa/confirm', 'confirm')->middleware('throttle:10,1,platform-mfa');
    Route::post('/mfa/verify', 'verify')->middleware('throttle:10,1,platform-mfa');
    Route::post('/mfa/disable', 'disable')->middleware('throttle:10,1,platform-mfa');
});

Route::get('/overview', OverviewController::class)->middleware($can(Can::View));
Route::get('/audit', AuditController::class)->middleware($can(Can::ViewAudit));

Route::controller(BillingDirectoryController::class)->middleware($can(Can::View))->group(function () {
    Route::get('/subscriptions', 'subscriptions');
    Route::get('/invoices', 'invoices');
    Route::get('/checkouts', 'checkouts');
});

Route::prefix('users')->controller(UserController::class)->group(function () use ($can, $fresh) {
    Route::get('/', 'index')->middleware($can(Can::View));
    Route::get('/{user}', 'show')->middleware($can(Can::View));
    Route::post('/{user}/verification', 'resendVerification')->middleware([$can(Can::RecoverUsers), 'throttle:20,1,platform-email']);
    Route::post('/{user}/recovery', 'recover')->middleware([$fresh(Can::RecoverUsers), 'throttle:20,1,platform-email']);
    Route::post('/{user}/revoke-sessions', 'revokeSessions')->middleware($fresh(Can::RevokeSessions));
    Route::post('/{user}/suspend', 'suspend')->middleware($fresh(Can::SuspendUsers));
    Route::post('/{user}/restore', 'restore')->middleware($fresh(Can::SuspendUsers));
});

Route::prefix('restaurants')->group(function () use ($can, $fresh) {
    Route::controller(RestaurantController::class)->group(function () use ($can, $fresh) {
        Route::get('/', 'index')->middleware($can(Can::View));
        Route::get('/{restaurant}', 'show')->middleware($can(Can::View));
        Route::post('/{restaurant}/suspend', 'suspend')->middleware($fresh(Can::SuspendRestaurants));
        Route::post('/{restaurant}/restore', 'restore')->middleware($fresh(Can::SuspendRestaurants));
        Route::post('/{restaurant}/enforcement', 'enforcement')->middleware($fresh(Can::ManageRollout));
        Route::post('/{restaurant}/online-payments', 'onlinePayments')->middleware($fresh(Can::ApprovePayments));
    });
    Route::controller(SubscriptionController::class)->group(function () use ($can, $fresh) {
        Route::post('/{restaurant}/trial', 'extendTrial')->middleware($fresh(Can::ExtendTrials));
        Route::post('/{restaurant}/assign', 'assign')->middleware($fresh(Can::AssignPlans));
        Route::post('/{restaurant}/change', 'change')->middleware($fresh(Can::ChangeSubscriptions));
        Route::post('/{restaurant}/cancel', 'cancel')->middleware($fresh(Can::ChangeSubscriptions));
        Route::post('/{restaurant}/undo-change', 'undo')->middleware($fresh(Can::ChangeSubscriptions));
        Route::post('/{restaurant}/refresh', 'refresh')->middleware($can(Can::Reconcile));
        Route::post('/{restaurant}/overrides', 'grantOverride')->middleware($fresh(Can::GrantOverrides));
        Route::post('/{restaurant}/usage', 'correctUsage')->middleware($fresh(Can::CorrectUsage));
    });
});
Route::post('/overrides/{override}/revoke', [SubscriptionController::class, 'revokeOverride'])->middleware($fresh(Can::GrantOverrides));
Route::post('/invoices/{invoice}/refund', [SubscriptionController::class, 'refund'])->middleware($fresh(Can::Refund));

Route::controller(PlanController::class)->group(function () use ($can, $fresh) {
    Route::get('/plans', 'index')->middleware($can(Can::View));
    Route::post('/plans/{plan}/draft', 'draft')->middleware($can(Can::DraftPlans));
    Route::post('/plans/{plan}/retire', 'retire')->middleware($fresh(Can::PublishPlans));
    Route::put('/plan-versions/{version}', 'update')->middleware($can(Can::DraftPlans));
    Route::post('/plan-versions/{version}/publish', 'publish')->middleware($fresh(Can::PublishPlans));
    Route::get('/plan-versions/{version}/migration', 'previewMigration')->middleware($can(Can::MigrateVersions));
    Route::post('/plan-versions/{version}/migration', 'migrate')->middleware($fresh(Can::MigrateVersions));
});

Route::controller(EventController::class)->group(function () use ($can) {
    Route::get('/events', 'index')->middleware($can(Can::View));
    Route::post('/events/{event}/retry', 'retry')->middleware($can(Can::Reconcile));
});

Route::prefix('staff')->controller(StaffController::class)->group(function () use ($can, $fresh) {
    Route::get('/', 'index')->middleware($can(Can::ManageStaff));
    Route::post('/', 'assign')->middleware($fresh(Can::ManageStaff));
    Route::post('/{staff}/revoke', 'revoke')->middleware($fresh(Can::ManageStaff));
    Route::post('/{staff}/reset-mfa', 'resetMfa')->middleware($fresh(Can::ManageStaff));
});

Route::prefix('settings')->name('settings.')->middleware([$can(Can::ManageSettings), 'localization', AuditPlatformSettings::class])->group(function () {
    Route::get('/timezones', [TimezoneController::class, 'index'])->name('timezones');

    Route::prefix('site')->name('site.')->group(function () {
        Route::get('/', [SiteController::class, 'index'])->name('index');
        Route::match(['put', 'patch'], '/', [SiteController::class, 'update'])->name('update');
    });

    Route::prefix('currency')->name('currency.')->group(function () {
        Route::get('/', [CurrencyController::class, 'index'])->name('index');
        Route::get('/show/{currency}', [CurrencyController::class, 'show'])->name('show');
        Route::post('/', [CurrencyController::class, 'store'])->name('store');
        Route::match(['put', 'patch'], '/{currency}', [CurrencyController::class, 'update'])->name('update');
        Route::delete('/{currency}', [CurrencyController::class, 'destroy'])->name('destroy');
    });

    Route::prefix('license')->name('license.')->group(function () {
        Route::get('/', [LicenseController::class, 'index'])->name('index');
        Route::match(['put', 'patch'], '/', [LicenseController::class, 'update'])->name('update');
    });

    Route::prefix('theme')->name('theme.')->group(function () {
        Route::get('/', [ThemeController::class, 'index'])->name('index');
        Route::post('/', [ThemeController::class, 'update'])->name('update');
    });

    Route::prefix('sms-gateway')->name('sms-gateway.')->group(function () {
        Route::get('/', [SmsGatewayController::class, 'index'])->name('index');
        Route::match(['put', 'patch'], '/', [SmsGatewayController::class, 'update'])->name('update');
    });

    Route::prefix('payment-gateway')->name('payment-gateway.')->group(function () {
        Route::get('/', [PaymentGatewayController::class, 'index'])->name('index');
        Route::match(['put', 'patch'], '/', [PaymentGatewayController::class, 'update'])->name('update');
    });

    Route::prefix('otp')->name('otp.')->group(function () {
        Route::get('/', [OtpController::class, 'index'])->name('index');
        Route::match(['put', 'patch'], '/', [OtpController::class, 'update'])->name('update');
    });

    Route::prefix('language')->name('language.')->group(function () {
        Route::get('/', [LanguageController::class, 'index'])->name('index');
        Route::post('/', [LanguageController::class, 'store'])->name('store');
        Route::get('/show/{language}', [LanguageController::class, 'show'])->name('show');
        Route::match(['post', 'put', 'patch'], '/update/{language}', [LanguageController::class, 'update'])->name('update');
        Route::delete('/{language}', [LanguageController::class, 'destroy'])->name('destroy');

        Route::get('/file-list/{language:code}', [LanguageController::class, 'fileList'])->name('file-list');
        Route::post('/file-text', [LanguageController::class, 'fileText'])->name('file-text');
        Route::post('/file-text/store', [LanguageController::class, 'fileTextStore'])->name('file-text.store');
    });

    Route::prefix('notification')->name('notification.')->group(function () {
        Route::get('/', [NotificationController::class, 'index'])->name('index');
        Route::post('/', [NotificationController::class, 'update'])->name('update');
    });
});

Route::prefix('restaurants/{restaurant}/settings/payment-gateway')->name('settings.restaurant-payment-gateway.')
    ->middleware([$can(Can::ManageSettings), AuditPlatformSettings::class])->group(function () {
        Route::get('/', [PaymentGatewayController::class, 'restaurantIndex'])->name('index');
        Route::match(['put', 'patch'], '/', [PaymentGatewayController::class, 'restaurantUpdate'])->name('update');
    });
