<?php

use App\Http\Controllers\Admin\AuthController;
use App\Http\Controllers\Admin\CalendarController;
use App\Http\Controllers\Admin\ConsultationAdminController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\PasswordController;
use App\Http\Controllers\Admin\PasswordResetController;
use App\Http\Controllers\Admin\SettingsController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\WebsiteFormAdminController;
use App\Http\Controllers\Payments\ConvergeCheckoutController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return redirect()->route('admin.dashboard');
});

Route::get('/login', function () {
    return redirect()->route('admin.login');
})->name('login');

Route::prefix('admin')->middleware('guest')->group(function () {
    Route::get('forgot-password', [PasswordResetController::class, 'create'])
        ->name('admin.password.request');
    Route::post('forgot-password', [PasswordResetController::class, 'store'])
        ->middleware('throttle:5,1')
        ->name('admin.password.email');
    Route::get('reset-password/{token}', [PasswordResetController::class, 'edit'])
        ->name('password.reset');
    Route::post('reset-password', [PasswordResetController::class, 'update'])
        ->middleware('throttle:5,1')
        ->name('admin.password.reset.update');
});

Route::get('payments/{paymentRequest}/checkout', [ConvergeCheckoutController::class, 'checkout'])
    ->middleware('signed')
    ->name('payments.checkout');

Route::post('payments/converge/return', [ConvergeCheckoutController::class, 'return'])
    ->middleware('throttle:30,1')
    ->name('payments.converge.return.web');

Route::post('payments/{paymentRequest}/converge-return', [ConvergeCheckoutController::class, 'returnForPayment'])
    ->middleware('throttle:30,1')
    ->name('payments.converge.return.payment');

Route::get('payments/{paymentRequest}/status/{state}', [ConvergeCheckoutController::class, 'status'])
    ->whereIn('state', ['success', 'failed', 'pending'])
    ->middleware('signed')
    ->name('payments.status.show');

Route::prefix('admin')->name('admin.')->group(function () {

    Route::middleware('guest')->group(function () {
        Route::get('login', [AuthController::class, 'showLogin'])->name('login');
        Route::post('login', [AuthController::class, 'login'])->name('login.store');
    });

    Route::middleware('auth')->group(function () {
        Route::post('logout', [AuthController::class, 'logout'])->name('logout');
        Route::get('password', [PasswordController::class, 'edit'])->name('password.edit');
        Route::put('password', [PasswordController::class, 'update'])->name('password.update');
        Route::get('/', DashboardController::class)->name('dashboard');
        Route::get('consultations', [ConsultationAdminController::class, 'index'])->name('consultations.index');
        Route::get('consultations/{consultation}', [ConsultationAdminController::class, 'show'])->name('consultations.show');
        Route::get('consultations/{consultation}/questionnaires/{submission}/pdf', [ConsultationAdminController::class, 'downloadQuestionnairePdf'])->name('consultations.questionnaires.pdf');
        Route::get('consultations/{consultation}/questionnaires/{submission}/agreement-pdf', [ConsultationAdminController::class, 'downloadAgreementPdf'])->name('consultations.questionnaires.agreement-pdf');
        Route::post('consultations/{consultation}/payment-links', [ConsultationAdminController::class, 'sendPaymentLinks'])->name('consultations.payment-links');
        Route::post('consultations/{consultation}/reminder', [ConsultationAdminController::class, 'sendReminder'])->name('consultations.reminder');
        Route::post('consultations/{consultation}/questionnaire-reminder', [ConsultationAdminController::class, 'sendQuestionnaireReminder'])->name('consultations.questionnaire-reminder');
        Route::post('consultations/{consultation}/zoom-link', [ConsultationAdminController::class, 'resendZoomLink'])->name('consultations.zoom-link');
        Route::post('consultations/{consultation}/regenerate-zoom', [ConsultationAdminController::class, 'regenerateZoomLink'])->name('consultations.regenerate-zoom');
        Route::post('consultations/{consultation}/statuses', [ConsultationAdminController::class, 'updateStatuses'])->name('consultations.statuses');
        Route::post('consultations/{consultation}/cancel', [ConsultationAdminController::class, 'cancel'])->name('consultations.cancel');
        Route::post('consultations/{consultation}/reschedule', [ConsultationAdminController::class, 'reschedule'])->name('consultations.reschedule');
        Route::post('consultations/{consultation}/sync-outlook', [ConsultationAdminController::class, 'syncOutlook'])->name('consultations.sync-outlook');
        Route::get('calendar', [CalendarController::class, 'index'])->name('calendar.index');
        Route::post('calendar/sync', [CalendarController::class, 'sync'])->name('calendar.sync');

        Route::middleware('admin.role')->group(function () {
            Route::get('website-forms', [WebsiteFormAdminController::class, 'index'])->name('website-forms.index');
            Route::get('website-forms/{websiteForm}', [WebsiteFormAdminController::class, 'show'])->name('website-forms.show');
            Route::get('settings', [SettingsController::class, 'edit'])->name('settings.edit');
            Route::put('settings', [SettingsController::class, 'update'])->name('settings.update');
            Route::resource('users', UserController::class)->except(['show', 'destroy']);
        });
    });
});
