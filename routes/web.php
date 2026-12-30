<?php

use App\Http\Controllers\AdminController;
use App\Http\Controllers\BillingController;
use App\Http\Controllers\ChatController;
use App\Http\Controllers\ClearanceController;
use App\Http\Controllers\CohReportController;
use App\Http\Controllers\CreditPromissoryController;
use App\Http\Controllers\DashboardPortalController;
use App\Http\Controllers\DischargeSlipController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\QualityManagementController;
use App\Http\Controllers\SupervisorController;
use Illuminate\Support\Facades\Route;

// --- PUBLIC TV DISPLAY ROUTE (ER ONLY) ---
Route::get('/tv-queue', [ClearanceController::class, 'tvQueue'])->name('tv.queue');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/', [DashboardPortalController::class, 'index'])->name('dashboard');

    // --- ICT DEMO MODE CONTROLS ---
    Route::post('/admin/demo/enable', [AdminController::class, 'enableDemo'])->name('admin.demo.enable');
    Route::post('/admin/demo/disable', [AdminController::class, 'disableDemo'])->name('admin.demo.disable');
    Route::post('/admin/demo/reset', [AdminController::class, 'resetDemo'])->name('admin.demo.reset');

    Route::middleware('ict.demo')->group(function () {
        // --- ADMIN ROUTES ---
        Route::get('/admin', [AdminController::class, 'index'])->name('admin.index');
        Route::get('/admin/demo/route-patient', [AdminController::class, 'demoWardRouting'])->name('admin.demo.ward');
        Route::post('/admin/demo/ward', [AdminController::class, 'setDemoWard'])->name('admin.demo.ward.select');
        Route::post('/admin/demo/maintenance', [AdminController::class, 'updateDemoMaintenance'])->name('admin.demo.maintenance');
        Route::get('/admin/demo/maintenance-preview', [AdminController::class, 'demoMaintenancePreview'])->name('admin.demo.maintenance-preview');
        Route::get('/admin/analytics', [AdminController::class, 'getAnalytics'])->name('admin.analytics');
        Route::post('/admin/users', [AdminController::class, 'storeUser'])->name('admin.users.store');
        Route::put('/admin/users/{id}', [AdminController::class, 'updateUser'])->name('admin.users.update');
        Route::post('/admin/users/{id}/toggle-active', [AdminController::class, 'toggleUserActive'])->name('admin.users.toggle-active');
        Route::post('/admin/users/{id}/revoke-session', [AdminController::class, 'revokeUserSession'])->name('admin.users.revoke-session');
        Route::delete('/admin/users/{id}', [AdminController::class, 'deleteUser'])->name('admin.users.destroy');

        Route::get('/admin/system-health', [AdminController::class, 'systemHealth'])->name('admin.system-health');
        Route::get('/admin/error-logs', [AdminController::class, 'errorLogs'])->name('admin.error-logs');
        Route::get('/admin/audit-logs', [AdminController::class, 'auditLogs'])->name('admin.audit-logs');
        Route::post('/admin/announcement', [AdminController::class, 'updateAnnouncement'])->name('admin.announcement.update');
        Route::post('/admin/diagnostics/ping', [AdminController::class, 'diagnosticsPing'])->name('admin.diagnostics.ping');
        Route::get('/admin/backup/download', [AdminController::class, 'downloadBackup'])->name('admin.backup.download');
        
        Route::post('/admin/departments', [AdminController::class, 'storeDepartment'])->name('admin.departments.store');
        Route::put('/admin/departments/{id}', [AdminController::class, 'updateDepartment'])->name('admin.departments.update');
        Route::delete('/admin/departments/{id}', [AdminController::class, 'deleteDepartment'])->name('admin.departments.destroy');

        Route::post('/admin/holidays', [AdminController::class, 'storeHoliday'])->name('admin.holidays.store');
        Route::delete('/admin/holidays/{id}', [AdminController::class, 'deleteHoliday'])->name('admin.holidays.destroy');

        Route::put('/admin/transactions/{id}', [AdminController::class, 'updateTransaction'])->name('admin.transactions.update');
        Route::post('/admin/transactions/{id}/clear-all', [AdminController::class, 'clearAllCostCenters'])->name('admin.transactions.clear-all');
        Route::post('/admin/transactions/{id}/undo-clearance', [AdminController::class, 'undoClearance'])->name('admin.transactions.undo-clearance');
        Route::post('/admin/transactions/{id}/cancel', [AdminController::class, 'cancelTransaction'])->name('admin.transactions.cancel');
        Route::post('/admin/transactions/{id}/reactivate', [AdminController::class, 'reactivateTransaction'])->name('admin.transactions.reactivate');
        Route::delete('/admin/transactions/{id}', [AdminController::class, 'deleteTransaction'])->name('admin.transactions.destroy');

        // --- SUPERVISOR ROUTES ---
        Route::get('/supervisor', [SupervisorController::class, 'index'])->name('supervisor.index');
        Route::put('/supervisor/transactions/{id}', [SupervisorController::class, 'updateTransaction'])->name('supervisor.transactions.update');
        Route::post('/supervisor/transactions/{id}/cancel', [SupervisorController::class, 'cancelTransaction'])->name('supervisor.transactions.cancel');
        Route::post('/supervisor/transactions/{id}/reactivate', [SupervisorController::class, 'reactivateTransaction'])->name('supervisor.transactions.reactivate');

        // --- DISCHARGE SLIPS (RMH-BCS-F01) ---
        Route::get('/discharge-slips', [DischargeSlipController::class, 'index'])->name('discharge-slips.index');
        Route::get('/discharge-slips/quick-picks', [DischargeSlipController::class, 'quickPicks'])->name('discharge-slips.quick-picks');
        Route::get('/discharge-slips/lookup', [DischargeSlipController::class, 'lookup'])->name('discharge-slips.lookup');
        Route::get('/discharge-slips/quick-print', [DischargeSlipController::class, 'quickPrint'])->name('discharge-slips.quick-print');
        Route::get('/discharge-slips/report', [DischargeSlipController::class, 'report'])->name('discharge-slips.report');
        Route::post('/discharge-slips', [DischargeSlipController::class, 'store'])->name('discharge-slips.store');
        Route::patch('/discharge-slips/{dischargeSlip}/billing', [DischargeSlipController::class, 'updateBilling'])->name('discharge-slips.billing.update');
        Route::patch('/discharge-slips/{dischargeSlip}/cancel', [DischargeSlipController::class, 'cancel'])->name('discharge-slips.cancel');
        Route::delete('/discharge-slips/{dischargeSlip}', [DischargeSlipController::class, 'destroy'])->name('discharge-slips.destroy');
        Route::get('/discharge-slips/{dischargeSlip}/print', [DischargeSlipController::class, 'print'])->name('discharge-slips.print');

        // --- QUALITY MANAGEMENT OFFICE (QMO) ROUTES ---
        Route::get('/qmo', [QualityManagementController::class, 'index'])->name('qmo.index');
        Route::get('/qmo/analytics', [QualityManagementController::class, 'analytics'])->name('qmo.analytics');
        Route::get('/qmo/scorecards/csv', [QualityManagementController::class, 'scorecardsCsv'])->name('qmo.scorecards.csv');
        Route::get('/qmo/audit-feed', [QualityManagementController::class, 'auditFeed'])->name('qmo.audit-feed');
        Route::get('/qmo/archives', [QualityManagementController::class, 'archives'])->name('qmo.archives');
        Route::get('/qmo/variances', [QualityManagementController::class, 'variancesIndex'])->name('qmo.variances.index');
        Route::post('/qmo/variances', [QualityManagementController::class, 'storeVariance'])->name('qmo.variances.store');
        Route::patch('/qmo/variances/{variance}', [QualityManagementController::class, 'updateVariance'])->name('qmo.variances.update');
        Route::delete('/qmo/variances/{variance}', [QualityManagementController::class, 'destroyVariance'])->name('qmo.variances.destroy');
        Route::get('/qmo/variances/csv', [QualityManagementController::class, 'variancesCsv'])->name('qmo.variances.csv');

        // --- CHIEF OF HOSPITAL II (COH II) REPORT ROUTES ---
        Route::get('/coh', [CohReportController::class, 'index'])->name('coh.index');
        Route::get('/coh/discharged-patients', [CohReportController::class, 'data'])->name('coh.discharged-patients');
        Route::get('/coh/discharged-patients/print', [CohReportController::class, 'printReport'])->name('coh.discharged-patients.print');
        Route::get('/coh/discharged-patients/csv', [CohReportController::class, 'csv'])->name('coh.discharged-patients.csv');
    });

    // --- BILLING ROUTES ---
    Route::get('/billing', [BillingController::class, 'index'])->name('billing.index');
    Route::get('/billing/analytics', [BillingController::class, 'getCostCenterAnalytics'])->name('billing.analytics');
    Route::get('/billing/reports', [BillingController::class, 'routedReports'])
        ->middleware('ict.demo')
        ->name('billing.reports');
    Route::get('/billing/reports/print', [BillingController::class, 'printRoutedReports'])
        ->middleware('ict.demo')
        ->name('billing.reports.print');
    Route::get('/billing/reports/csv', [BillingController::class, 'exportRoutedReportsCsv'])
        ->middleware('ict.demo')
        ->name('billing.reports.csv');
    Route::get('/billing/may-go-home', [BillingController::class, 'mayGoHomePatients'])
        ->middleware('ict.demo')
        ->name('billing.may-go-home');
    Route::post('/billing/clear-credit', [BillingController::class, 'clearCreditOffHours'])->name('billing.clear-credit');

    // --- CLEARANCE ROUTES ---
    Route::post('/transactions', [ClearanceController::class, 'storeTransaction'])
        ->middleware('ict.demo')
        ->name('transactions.store');
    Route::post('/clearance', [ClearanceController::class, 'store'])
        ->middleware('ict.demo')
        ->name('clearance.store');
    Route::post('/clearance/pending-remarks', [ClearanceController::class, 'storePendingRemark'])
        ->middleware('ict.demo')
        ->name('clearance.pending-remarks.store');
    Route::post('/clearance/reroute', [ClearanceController::class, 'rerouteTransaction'])
        ->middleware('ict.demo')
        ->name('clearance.reroute');
    Route::get('/cost-center/reports/print', [ClearanceController::class, 'printCostCenterDailyReport'])->name('cost-center.reports.print');
    Route::post('/clearance/archive', [ClearanceController::class, 'archiveTransaction'])->name('clearance.archive');

    // SAFE FETCH ROUTE (Bypasses Apache Slash Blocking)
    Route::get('/clearance-data/fetch', [ClearanceController::class, 'fetchSafe'])
        ->middleware('ict.demo')
        ->name('clearance.show.safe');

    // --- SAFE PRINT ROUTE ---
    Route::get('/print-clearance/document', [ClearanceController::class, 'printDocument'])
        ->middleware('ict.demo')
        ->name('clearance.print');

    // --- CREDIT & COLLECTION PROMISSORY NOTES & REPORTS API ROUTES ---
    Route::get('/credit-promissory/notes', [CreditPromissoryController::class, 'index'])->name('credit.notes.index');
    Route::get('/credit-promissory/grantors', [CreditPromissoryController::class, 'grantors'])->name('credit.grantors.index');
    Route::get('/credit-promissory/grantor-patients', [CreditPromissoryController::class, 'grantorPatients'])->name('credit.grantor.patients');
    Route::get('/credit-promissory/nbb-patients', [CreditPromissoryController::class, 'nbbPatients'])->name('credit.nbb.patients');
    Route::post('/credit-promissory/grantors', [CreditPromissoryController::class, 'storeGrantor'])->name('credit.grantors.store');
    Route::put('/credit-promissory/grantors/{id}', [CreditPromissoryController::class, 'updateGrantor'])->name('credit.grantors.update');
    Route::delete('/credit-promissory/grantors/{id}', [CreditPromissoryController::class, 'destroyGrantor'])->name('credit.grantors.destroy');
    Route::get('/credit-promissory/reports', [CreditPromissoryController::class, 'reports'])->name('credit.reports.index');
    Route::get('/credit-promissory/check-patient', [CreditPromissoryController::class, 'checkPatient'])->name('credit.notes.check');
    Route::post('/credit-promissory/notes', [CreditPromissoryController::class, 'store'])->name('credit.notes.store');
    Route::put('/credit-promissory/notes/{id}', [CreditPromissoryController::class, 'update'])->name('credit.notes.update');
    Route::delete('/credit-promissory/notes/{id}', [CreditPromissoryController::class, 'destroy'])->name('credit.notes.destroy');

    // --- STAFF CHAT ROUTES ---
    Route::get('/chat/summary', [ChatController::class, 'summary'])->name('chat.summary');
    Route::get('/chat/messages/{user}', [ChatController::class, 'messages'])->name('chat.messages');
    Route::post('/chat/messages', [ChatController::class, 'store'])->name('chat.messages.store');
    Route::post('/chat/messages/{user}/read', [ChatController::class, 'markRead'])->name('chat.messages.read');

}); 

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

require __DIR__.'/auth.php';
