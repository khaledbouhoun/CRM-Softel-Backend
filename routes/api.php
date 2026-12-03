<?php

use App\Http\Controllers\Api\V1\ActivityController;
use App\Http\Controllers\Api\V1\AnalyticsController;
use App\Http\Controllers\Api\V1\AppointmentController;
use App\Http\Controllers\Api\V1\AuditLogController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BillingStaffController;
use App\Http\Controllers\Api\V1\CalendarController;
use App\Http\Controllers\Api\V1\ConfigEntityController;
use App\Http\Controllers\Api\V1\CustomerController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\EmployeeController;
use App\Http\Controllers\Api\V1\EmployeeSessionController;
use App\Http\Controllers\Api\V1\FollowUpController;
use App\Http\Controllers\Api\V1\InterventionDetailController;
use App\Http\Controllers\Api\V1\InterventionStaffController;
use App\Http\Controllers\Api\V1\LossReasonController;
use App\Http\Controllers\Api\V1\MessageTemplateAuditController;
use App\Http\Controllers\Api\V1\NewsPostController;
use App\Http\Controllers\Api\V1\PackController;
use App\Http\Controllers\Api\V1\PortalRequestStaffController;
use App\Http\Controllers\Api\V1\ProductConfiguratorController;
use App\Http\Controllers\Api\V1\ProductController;
use App\Http\Controllers\Api\V1\ProductReleaseController;
use App\Http\Controllers\Api\V1\ProspectActivityController;
use App\Http\Controllers\Api\V1\ProspectController;
use App\Http\Controllers\Api\V1\ProspectFollowUpController;
use App\Http\Controllers\Api\V1\ProspectFormOptionController;
use App\Http\Controllers\Api\V1\ProspectStageController;
use App\Http\Controllers\Api\V1\SalesStageController;
use App\Http\Controllers\Api\V1\SchedulingSettingsController;
use App\Http\Controllers\Api\V1\SettingsHelpController;
use App\Http\Controllers\Api\V1\SystemController;
use App\Http\Controllers\Api\V1\TrialController;
use App\Http\Middleware\EnforceRecordOwnership;
use App\Http\Middleware\EnsureEmployeeIsActive;
use App\Http\Middleware\RestrictToAllowedNetworks;
use Illuminate\Support\Facades\Route;

/*
| All routes are prefixed with /api (bootstrap/app.php) and /v1 here.
| Staff API: every route except health and sign-in needs an employee token
| (Sanctum). The IP allow-list is optional (crm.require_allowed_network).
*/
Route::prefix('v1')
    ->name('api.v1.')
    ->middleware([RestrictToAllowedNetworks::class])
    ->group(function () {
        // Public: health check and sign-in (rate limited, no token).
        Route::get('health', [SystemController::class, 'health'])->middleware('throttle:crm-api')->name('health');
        Route::prefix('auth')->name('auth.')->group(function () {
            Route::post('login', [AuthController::class, 'login'])->middleware('throttle:crm-login')->name('login');
            Route::post('google', [AuthController::class, 'google'])->middleware('throttle:crm-login')->name('google');
            Route::get('google/config', [AuthController::class, 'googleConfig'])->middleware('throttle:crm-api')->name('google.config');
            Route::post('forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:crm-password-reset')->name('forgot-password');
            Route::post('reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:crm-reset-submit')->name('reset-password');
        });

        // Everything else: a signed-in, active employee. Ownership of every
        // record touched by a write is checked by EnforceRecordOwnership.
        Route::middleware(['auth:sanctum', EnsureEmployeeIsActive::class, 'throttle:crm-api', EnforceRecordOwnership::class])->group(function () {
            Route::get('auth/me', [AuthController::class, 'me'])->name('auth.me');
            Route::post('auth/logout', [AuthController::class, 'logout'])->name('auth.logout');
            Route::post('auth/change-password', [AuthController::class, 'changePassword'])->name('auth.change-password');

            // Employee accounts: list for everyone, management for employees.manage.
            Route::get('employees', [EmployeeController::class, 'index'])->name('employees.index');
            Route::middleware('permission:employees.manage')->group(function () {
                Route::post('employees', [EmployeeController::class, 'store'])->name('employees.store');
                Route::get('employees/{employee}', [EmployeeController::class, 'show'])->name('employees.show');
                Route::match(['put', 'patch'], 'employees/{employee}', [EmployeeController::class, 'update'])->name('employees.update');
                Route::post('employees/{employee}/activate', [EmployeeController::class, 'activate'])->name('employees.activate');
                Route::post('employees/{employee}/deactivate', [EmployeeController::class, 'deactivate'])->name('employees.deactivate');
                Route::post('employees/{employee}/revoke-tokens', [EmployeeController::class, 'revokeTokens'])->name('employees.revoke-tokens');
                Route::post('employees/{employee}/send-password-reset', [EmployeeController::class, 'sendPasswordReset'])->name('employees.send-password-reset');
                Route::put('system/employees/{employeeId}', [EmployeeSessionController::class, 'update'])->where('employeeId', '.+')->name('system.employees.update');
            });
            Route::get('audit-logs', [AuditLogController::class, 'index'])->middleware('permission:audit.view')->name('audit-logs.index');

            Route::get('lookups', [SystemController::class, 'lookups'])->name('lookups');
            Route::post('system/heartbeat', [SystemController::class, 'heartbeat'])->name('system.heartbeat');
            Route::get('system/employees', [EmployeeSessionController::class, 'index'])->name('system.employees');
            Route::post('system/employees/presence', [EmployeeSessionController::class, 'presence'])->name('system.employees.presence');
            Route::get('dashboard', DashboardController::class)->name('dashboard');
            Route::get('analytics', [AnalyticsController::class, 'index'])->name('analytics.index');

            // Prospects
            Route::apiResource('prospects', ProspectController::class);
            Route::prefix('prospects/{prospect}')->name('prospects.')->group(function () {
                Route::get('activities', [ProspectActivityController::class, 'index'])->name('activities.index');
                Route::post('activities', [ProspectActivityController::class, 'store'])->name('activities.store');
                Route::get('follow-ups', [ProspectFollowUpController::class, 'index'])->name('follow-ups.index');
                Route::post('follow-ups', [ProspectFollowUpController::class, 'store'])->name('follow-ups.store');
                Route::post('change-stage', [ProspectStageController::class, 'change'])->name('change-stage');
                Route::get('stage-history', [ProspectStageController::class, 'history'])->name('stage-history');
            });

            // Activities: append-only history. Created from a prospect, converted from a
            // follow-up, or created on their own and linked to a prospect later.
            Route::get('activities', [ActivityController::class, 'index'])->name('activities.index');
            Route::post('activities', [ActivityController::class, 'store'])->name('activities.store');
            Route::get('activities/{activity}', [ActivityController::class, 'show'])->name('activities.show');
            Route::post('activities/{activity}/link-follow-up', [ActivityController::class, 'linkFollowUp'])->name('activities.link-follow-up');
            Route::post('activities/{activity}/link-prospect', [ActivityController::class, 'linkProspect'])->name('activities.link-prospect');

            // Follow-ups
            Route::get('follow-ups', [FollowUpController::class, 'index'])->name('follow-ups.index');
            Route::get('follow-ups/{followUp}', [FollowUpController::class, 'show'])->name('follow-ups.show');
            Route::match(['put', 'patch'], 'follow-ups/{followUp}', [FollowUpController::class, 'update'])->name('follow-ups.update');
            Route::post('follow-ups/{followUp}/complete', [FollowUpController::class, 'complete'])->name('follow-ups.complete');
            Route::post('follow-ups/{followUp}/convert-to-activity', [FollowUpController::class, 'convertToActivity'])->name('follow-ups.convert-to-activity');
            Route::post('follow-ups/{followUp}/cancel', [FollowUpController::class, 'cancel'])->name('follow-ups.cancel');

            // Configuration

            // Customers (converted prospects), conversion and trials
            Route::get('customers', [CustomerController::class, 'index'])->name('customers.index');
            Route::get('customers/{prospect}', [CustomerController::class, 'show'])->name('customers.show');
            Route::get('customers/{prospect}/timeline', [CustomerController::class, 'timeline'])->name('customers.timeline');
            Route::post('prospects/{prospect}/convert', [CustomerController::class, 'convert'])->name('prospects.convert');
            Route::get('prospects/{prospect}/trials', [TrialController::class, 'index'])->name('prospects.trials.index');
            Route::post('prospects/{prospect}/trials', [TrialController::class, 'store'])->name('prospects.trials.store');
            Route::post('trials/{trial}/revoke', [TrialController::class, 'revoke'])->name('trials.revoke');

            // Appointments: demo holds, training, accompaniment series
            Route::get('calendar', CalendarController::class)->name('calendar');
            Route::get('appointments', [AppointmentController::class, 'index'])->name('appointments.index');
            Route::post('appointments', [AppointmentController::class, 'store'])->name('appointments.store');
            Route::get('appointments/{appointment}', [AppointmentController::class, 'show'])->name('appointments.show');
            Route::post('appointments/{appointment}/confirm', [AppointmentController::class, 'confirm'])->name('appointments.confirm');
            Route::post('appointments/{appointment}/reject', [AppointmentController::class, 'reject'])->name('appointments.reject');
            Route::post('appointments/{appointment}/cancel', [AppointmentController::class, 'cancel'])->name('appointments.cancel');
            Route::post('appointments/{appointment}/propose', [AppointmentController::class, 'propose'])->name('appointments.propose');
            Route::post('appointments/{appointment}/reschedule', [AppointmentController::class, 'reschedule'])->name('appointments.reschedule');
            Route::post('appointments/{appointment}/complete', [AppointmentController::class, 'complete'])->name('appointments.complete');
            Route::post('appointments/{appointment}/no-show', [AppointmentController::class, 'noShow'])->name('appointments.no-show');
            Route::post('appointment-series/{series}/cancel', [AppointmentController::class, 'cancelSeries'])->name('appointment-series.cancel');

            // Website requests
            Route::get('portal-requests', [PortalRequestStaffController::class, 'index'])->name('portal-requests.index');
            Route::get('portal-requests/{portalRequest}', [PortalRequestStaffController::class, 'show'])->name('portal-requests.show');
            Route::patch('portal-requests/{portalRequest}', [PortalRequestStaffController::class, 'update'])->name('portal-requests.update');

            // After-sales interventions
            Route::get('interventions', [InterventionStaffController::class, 'index'])->name('interventions.index');
            Route::post('interventions', [InterventionStaffController::class, 'store'])->name('interventions.store');
            Route::get('interventions/{intervention}', [InterventionStaffController::class, 'show'])->name('interventions.show');
            Route::patch('interventions/{intervention}', [InterventionStaffController::class, 'update'])->name('interventions.update');
            Route::get('interventions/{intervention}/transitions', [InterventionStaffController::class, 'allowedTransitions'])->name('interventions.transitions');
            Route::post('interventions/{intervention}/transition', [InterventionStaffController::class, 'transition'])->name('interventions.transition');
            Route::post('interventions/{intervention}/messages', [InterventionStaffController::class, 'message'])->name('interventions.messages');
            Route::post('interventions/{intervention}/reopen', [InterventionStaffController::class, 'reopen'])->name('interventions.reopen');
            Route::get('interventions/{intervention}/attachments/{attachmentId}', [InterventionStaffController::class, 'download'])->whereNumber('attachmentId')->name('interventions.attachments.download');
            Route::get('interventions/{intervention}/attachments/{attachmentId}/preview', [InterventionStaffController::class, 'preview'])->whereNumber('attachmentId')->name('interventions.attachments.preview');
            Route::post('interventions/{intervention}/publish', [InterventionStaffController::class, 'publish'])->name('interventions.publish');
            Route::post('interventions/{intervention}/unpublish', [InterventionStaffController::class, 'unpublish'])->name('interventions.unpublish');

            // Product releases / updates

            // Website news / announcements (published to the public website through /api/public/v1/news)

            // Billing (cash only): maintenance status, pending renewals, invoices and scanned receipts

            // Scheduling and workflow configuration

            Route::middleware('permission:catalog.manage,write')->group(function () {
                Route::post('products/upload-demo', [ProductController::class, 'uploadDemo'])->name('products.upload-demo');
                Route::post('products/upload-image', [ProductController::class, 'uploadImage'])->name('products.upload-image');
                Route::get('products/{product}/configurator', [ProductConfiguratorController::class, 'show'])->name('products.configurator.show');
                Route::put('products/{product}/configurator', [ProductConfiguratorController::class, 'update'])->name('products.configurator.update');
                Route::post('products/{product}/configurator/validate', [ProductConfiguratorController::class, 'validateConfiguration'])->name('products.configurator.validate');
                Route::apiResource('products', ProductController::class);
                Route::apiResource('packs', PackController::class);
                Route::get('product-releases', [ProductReleaseController::class, 'index'])->name('product-releases.index');
                Route::post('product-releases', [ProductReleaseController::class, 'store'])->name('product-releases.store');
                Route::get('product-releases/{release}', [ProductReleaseController::class, 'show'])->name('product-releases.show');
                Route::match(['put', 'patch'], 'product-releases/{release}', [ProductReleaseController::class, 'update'])->name('product-releases.update');
                Route::delete('product-releases/{release}', [ProductReleaseController::class, 'destroy'])->name('product-releases.destroy');
                Route::post('product-releases/{release}/installer', [ProductReleaseController::class, 'uploadInstaller'])->name('product-releases.installer.store');
                Route::delete('product-releases/{release}/installer', [ProductReleaseController::class, 'removeInstaller'])->name('product-releases.installer.destroy');
                Route::get('product-releases/{release}/download', [ProductReleaseController::class, 'download'])->name('product-releases.download');
                Route::get('news', [NewsPostController::class, 'index'])->name('news.index');
                Route::post('news', [NewsPostController::class, 'store'])->name('news.store');
                Route::get('news/{newsPost}', [NewsPostController::class, 'show'])->name('news.show');
                Route::match(['put', 'patch'], 'news/{newsPost}', [NewsPostController::class, 'update'])->name('news.update');
                Route::delete('news/{newsPost}', [NewsPostController::class, 'destroy'])->name('news.destroy');
                Route::post('news/{newsPost}/image', [NewsPostController::class, 'uploadImage'])->name('news.image.store');
                Route::delete('news/{newsPost}/image', [NewsPostController::class, 'removeImage'])->name('news.image.destroy');
            });
            Route::middleware('permission:settings.manage,write')->group(function () {
                Route::post('sales-stages/reorder', [SalesStageController::class, 'reorder'])->name('sales-stages.reorder');
                Route::apiResource('sales-stages', SalesStageController::class)->parameters(['sales-stages' => 'salesStage']);
                Route::post('loss-reasons/reorder', [LossReasonController::class, 'reorder'])->name('loss-reasons.reorder');
                Route::apiResource('loss-reasons', LossReasonController::class)->parameters(['loss-reasons' => 'lossReason']);
                Route::post('prospect-form-options/reorder', [ProspectFormOptionController::class, 'reorder'])->name('prospect-form-options.reorder');
                Route::apiResource('prospect-form-options', ProspectFormOptionController::class)->parameters(['prospect-form-options' => 'prospectFormOption']);
                Route::get('intervention-details', [InterventionDetailController::class, 'index'])->name('intervention-details.index');
                Route::post('intervention-details', [InterventionDetailController::class, 'store'])->name('intervention-details.store');
                Route::get('settings/scheduling', [SchedulingSettingsController::class, 'show'])->name('settings.scheduling.show');
                Route::get('settings/message-templates/audit', MessageTemplateAuditController::class)->name('settings.message-templates.audit');
                Route::get('settings/help', [SettingsHelpController::class, 'index'])->name('settings.help.index');
                Route::get('settings/help/{section}', [SettingsHelpController::class, 'show'])->name('settings.help.show');
                Route::put('settings/scheduling', [SchedulingSettingsController::class, 'update'])->name('settings.scheduling.update');
                Route::prefix('config/{entity}')->where(['entity' => 'appointment-types|holidays|intervention-types|intervention-details|intervention-statuses|intervention-transitions|intervention-priorities|message-templates|product-resources'])
                    ->name('config.')->group(function () {
                        Route::get('/', [ConfigEntityController::class, 'index'])->name('index');
                        Route::post('/', [ConfigEntityController::class, 'store'])->name('store');
                        Route::match(['put', 'patch'], '{id}', [ConfigEntityController::class, 'update'])->whereNumber('id')->name('update');
                        Route::delete('{id}', [ConfigEntityController::class, 'destroy'])->whereNumber('id')->name('destroy');
                    });
            });
            Route::middleware('permission:billing.manage,write')->group(function () {
                Route::post('customers/{prospect}/quotas', [CustomerController::class, 'addQuota'])->name('customers.quotas.store');
                Route::prefix('billing')->name('billing.')->group(function () {
                    Route::get('subscriptions', [BillingStaffController::class, 'subscriptions'])->name('subscriptions');
                    Route::get('customers/{prospect}', [BillingStaffController::class, 'show'])->name('customers.show');
                    Route::put('customers/{prospect}/maintenance', [BillingStaffController::class, 'setMaintenance'])->name('customers.maintenance');
                    Route::post('customers/{prospect}/invoices', [BillingStaffController::class, 'storeInvoice'])->name('customers.invoices.store');
                    Route::post('renewal-requests/{renewalRequest}/quote', [BillingStaffController::class, 'quoteRenewal'])->name('renewal-requests.quote');
                    Route::post('renewal-requests/{renewalRequest}/mark-paid', [BillingStaffController::class, 'markRenewalPaid'])->name('renewal-requests.mark-paid');
                    Route::post('invoices/{invoice}/mark-paid', [BillingStaffController::class, 'markInvoicePaid'])->name('invoices.mark-paid');
                    Route::post('invoices/{invoice}/receipt', [BillingStaffController::class, 'uploadReceipt'])->name('invoices.receipt.store');
                    Route::get('invoices/{invoice}/receipt', [BillingStaffController::class, 'showReceipt'])->name('invoices.receipt.show');
                    Route::delete('invoices/{invoice}/receipt', [BillingStaffController::class, 'removeReceipt'])->name('invoices.receipt.destroy');
                });
            });
        });
    });
