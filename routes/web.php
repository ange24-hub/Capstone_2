<?php

use App\Http\Controllers\AssistantController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BarangayDocumentRequestController;
use App\Http\Controllers\BarangayPaymentSettingsController;
use App\Http\Controllers\BarangayRbiUpdateController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DocumentPaymentController;
use App\Http\Controllers\DocumentRequestController;
use App\Http\Controllers\MigrationDashboardController;
use App\Http\Controllers\OfflineHouseholdController;
use App\Http\Controllers\RegistryController;
use App\Http\Controllers\RbiFormSettingsController;
use App\Http\Controllers\RbiWorkbookController;
use App\Http\Controllers\ResidentApprovalController;
use App\Http\Controllers\SecretaryApprovalController;
use App\Http\Controllers\SpatialVisualizationController;
use App\Models\User;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "web" middleware group. Make something great!
|
*/

Route::get('/', fn () => view('welcome'))->name('home');

Route::get('/offline', fn () => view('offline'))->name('offline');
Route::get('/offline-household', [OfflineHouseholdController::class, 'index'])->name('offline.household');

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:5,1')->name('login.store');
    Route::get('/register', [AuthController::class, 'showRegister'])->name('register');
    Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:3,1')->name('register.store');
    Route::get('/forgot-password', [AuthController::class, 'showForgotPassword'])->name('password.request');
    Route::post('/forgot-password', [AuthController::class, 'sendPasswordResetLink'])->middleware('throttle:3,1')->name('password.email');
    Route::get('/reset-password/{token}', [AuthController::class, 'showResetPassword'])->name('password.reset');
    Route::post('/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:5,1')->name('password.update');
    Route::get('/services', fn () => view('services'))->name('services');
});

Route::middleware(['auth', 'auth.session'])->group(function () {
    Route::get('/concerns/summary', [\App\Http\Controllers\ResidentConcernController::class, 'summary'])
        ->middleware('role:'.User::ROLE_MUNICIPAL_LGU)->name('concerns.summary');
    Route::middleware('role:'.User::ROLE_RESIDENT.','.User::ROLE_BARANGAY)->group(function () {
        Route::get('/concerns', [\App\Http\Controllers\ResidentConcernController::class, 'index'])->name('concerns.index');
        Route::get('/concerns/create', [\App\Http\Controllers\ResidentConcernController::class, 'create'])->name('concerns.create');
        Route::post('/concerns', [\App\Http\Controllers\ResidentConcernController::class, 'store'])->middleware('throttle:6,1')->name('concerns.store');
        Route::get('/concerns/{concern}', [\App\Http\Controllers\ResidentConcernController::class, 'show'])->name('concerns.show');
        Route::put('/concerns/{concern}', [\App\Http\Controllers\ResidentConcernController::class, 'update'])->name('concerns.update');
        Route::post('/concerns/{concern}/reply', [\App\Http\Controllers\ResidentConcernController::class, 'reply'])->middleware('throttle:10,1')->name('concerns.reply');
        Route::get('/concerns/{concern}/attachment', [\App\Http\Controllers\ResidentConcernController::class, 'attachment'])->name('concerns.attachment');
        Route::post('/concerns/{concern}/suggest', [\App\Http\Controllers\ResidentConcernController::class, 'suggest'])->middleware('throttle:3,1')->name('concerns.suggest');
    });
    Route::middleware('role:'.User::ROLE_BARANGAY.','.User::ROLE_MUNICIPAL_LGU)->group(function () {
        Route::get('/reports/population', \App\Http\Controllers\PopulationReportController::class)->name('reports.population');
        Route::get('/reports/population/pdf', \App\Http\Controllers\PopulationReportController::class)->name('reports.population.pdf');
        Route::get('/reports/population/excel', \App\Http\Controllers\PopulationReportController::class)->name('reports.population.excel');
        Route::controller(\App\Http\Controllers\PopulationReportSubmissionController::class)->group(function () {
            Route::get('/reports/population/history', 'index')->name('reports.population.submissions.index');
            Route::post('/reports/population/submit', 'store')->name('reports.population.submissions.store');
            Route::get('/reports/population/sign', 'signing')->name('reports.population.submissions.sign');
            Route::get('/reports/population/history/{submission}', 'show')->name('reports.population.submissions.show');
            Route::get('/reports/population/history/{submission}/pdf', 'show')->name('reports.population.submissions.pdf');
            Route::get('/reports/population/history/{submission}/excel', 'show')->name('reports.population.submissions.excel');
            Route::get('/reports/population/history/{submission}/source', 'show')->name('reports.population.submissions.source');
        });
        Route::get('/reports/migration', \App\Http\Controllers\MigrationReportController::class)->name('reports.migration');
        Route::get('/analysis/forecast-readiness', fn () => redirect()->route('migration.dashboard',
            auth()->user()->hasRole(User::ROLE_MUNICIPAL_LGU) ? request()->only('barangay_id') : []
        ))->middleware('role:'.User::ROLE_MUNICIPAL_LGU)->name('analysis.forecast-readiness');
        Route::get('/reports/migration/pdf', \App\Http\Controllers\MigrationReportController::class)->name('reports.migration.pdf');
        Route::get('/profile', [\App\Http\Controllers\ProfileController::class, 'edit'])->name('profile.edit');
        Route::put('/profile', [\App\Http\Controllers\ProfileController::class, 'update'])->name('profile.update');
    });

    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
    Route::post('/assistant/chat', AssistantController::class)
        ->middleware('throttle:30,1')
        ->name('assistant.chat');
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

    Route::get('/account/pending-approval', [AuthController::class, 'pendingApproval'])
        ->middleware('role:'.User::ROLE_RESIDENT.','.User::ROLE_BARANGAY)
        ->name('approval.pending');

    Route::get('/dashboard/municipal', [DashboardController::class, 'municipal'])
        ->middleware('role:'.User::ROLE_MUNICIPAL_LGU)
        ->name('dashboard.municipal');

    Route::middleware('role:'.User::ROLE_MUNICIPAL_LGU)->group(function () {
        Route::get('/municipal/submission-history', \App\Http\Controllers\MunicipalSubmissionHistoryController::class)
            ->name('municipal.submission-history');
        Route::prefix('municipal/population-templates')->name('municipal.population-template.')
            ->controller(\App\Http\Controllers\PopulationTemplateController::class)->group(function () {
                Route::get('/', 'index')->name('index');
                Route::get('/sample', 'sample')->name('sample');
                Route::post('/upload', 'upload')->name('upload');
                Route::match(['get','post'], '/match/{token}', 'matchFields')->whereUuid('token')->name('match');
                Route::post('/built-in', 'reset')->name('reset');
            });
        Route::get('/municipal/rbi-form', [RbiFormSettingsController::class, 'index'])->name('municipal.rbi-form.index');
        Route::post('/municipal/rbi-form', [RbiFormSettingsController::class, 'publish'])->name('municipal.rbi-form.publish');
        Route::prefix('municipal/rbi-form/template')->name('municipal.rbi-template.')->group(function () {
            Route::post('/upload', [RbiWorkbookController::class, 'upload'])->name('upload');
            Route::match(['get', 'post'], '/match/{token}', [RbiWorkbookController::class, 'matchFields'])->whereUuid('token')->name('match');
            Route::get('/', [RbiWorkbookController::class, 'edit'])->name('edit');
            Route::get('/sample', [RbiWorkbookController::class, 'sample'])->name('sample');
            Route::post('/preview', [RbiWorkbookController::class, 'preview'])->name('preview');
            Route::get('/preview/{token}', [RbiWorkbookController::class, 'review'])->whereUuid('token')->name('review');
            Route::post('/preview/{token}/activate', [RbiWorkbookController::class, 'activate'])->whereUuid('token')->name('activate');
            Route::post('/built-in', [RbiWorkbookController::class, 'reset'])->name('reset');
        });
    });

    Route::get('/municipal/account-approvals', [DashboardController::class, 'municipalApprovals'])
        ->middleware('role:'.User::ROLE_MUNICIPAL_LGU)
        ->name('municipal.approvals.index');

    Route::get('/municipal/barangays', [DashboardController::class, 'municipalBarangays'])
        ->middleware('role:'.User::ROLE_MUNICIPAL_LGU)
        ->name('municipal.barangays.index');

    Route::get('/municipal/registry-submissions', [\App\Http\Controllers\RegistryReportSubmissionController::class, 'index'])
        ->middleware('role:'.User::ROLE_MUNICIPAL_LGU)->name('municipal.registry-submissions.index');
    Route::get('/municipal/registry-submissions/{submission}', [\App\Http\Controllers\RegistryReportSubmissionController::class, 'show'])
        ->middleware('role:'.User::ROLE_MUNICIPAL_LGU)->name('municipal.registry-submissions.show');
    Route::get('/municipal/registry-submissions/{submission}/download', [\App\Http\Controllers\RegistryReportSubmissionController::class, 'download'])
        ->middleware('role:'.User::ROLE_MUNICIPAL_LGU)->name('municipal.registry-submissions.download');

    Route::post('/barangay/registry-submissions', [\App\Http\Controllers\RegistryReportSubmissionController::class, 'store'])
        ->middleware('role:'.User::ROLE_BARANGAY)->name('barangay.registry-submissions.store');

    Route::put('/municipal/barangays/{barangay}/gcash-profile', [BarangayPaymentSettingsController::class, 'update'])
        ->middleware('role:'.User::ROLE_MUNICIPAL_LGU)
        ->name('municipal.barangays.gcash.update');

    Route::get('/barangays/{barangay}/gcash-qr', [BarangayPaymentSettingsController::class, 'qr'])
        ->middleware('role:'.User::ROLE_MUNICIPAL_LGU.','.User::ROLE_BARANGAY.','.User::ROLE_RESIDENT)
        ->name('barangays.gcash.qr');

    Route::get('/dashboard/barangay', [DashboardController::class, 'barangay'])
        ->middleware('role:'.User::ROLE_BARANGAY)
        ->name('dashboard.barangay');

    Route::get('/barangay/resident-approvals', [DashboardController::class, 'barangay'])
        ->middleware('role:'.User::ROLE_BARANGAY)
        ->name('barangay.resident-approvals.index');

    Route::get('/barangay/document-requests', [DashboardController::class, 'barangay'])
        ->middleware('role:'.User::ROLE_BARANGAY)
        ->name('barangay.document-requests.index');

    Route::get('/barangay/document-requests/history', [DashboardController::class, 'barangay'])
        ->middleware('role:'.User::ROLE_BARANGAY)
        ->name('barangay.document-requests.history');

    Route::get('/barangay/rbi-updates', [DashboardController::class, 'barangay'])
        ->middleware('role:'.User::ROLE_BARANGAY)
        ->name('barangay.rbi-updates.index');

    Route::get('/barangay/rbi-updates/add-residents', [DashboardController::class, 'barangay'])
        ->middleware('role:'.User::ROLE_BARANGAY)
        ->name('barangay.rbi-updates.residents');

    Route::get('/barangay/rbi-updates/history', [DashboardController::class, 'barangay'])
        ->middleware('role:'.User::ROLE_BARANGAY)
        ->name('barangay.rbi-updates.history');

    Route::get('/barangay/rbi-arrivals', [\App\Http\Controllers\RbiArrivalPeriodController::class, 'index'])
        ->middleware('role:'.User::ROLE_BARANGAY.','.User::ROLE_MUNICIPAL_LGU)->name('rbi.arrivals.index');
    Route::post('/barangay/rbi-arrivals', [\App\Http\Controllers\RbiArrivalPeriodController::class, 'store'])
        ->middleware('role:'.User::ROLE_BARANGAY.','.User::ROLE_MUNICIPAL_LGU)->name('rbi.arrivals.store');
    Route::post('/barangay/rbi-arrivals/reopen', [\App\Http\Controllers\RbiArrivalPeriodController::class, 'reopen'])
        ->middleware('role:'.User::ROLE_BARANGAY.','.User::ROLE_MUNICIPAL_LGU)->name('rbi.arrivals.reopen');

    Route::get('/barangay/rbi-updates/deceased-inhabitants', [DashboardController::class, 'barangay'])
        ->middleware('role:'.User::ROLE_BARANGAY)
        ->name('barangay.rbi-updates.deceased');

    Route::post('/barangay/rbi-updates', [BarangayRbiUpdateController::class, 'store'])
        ->middleware('role:'.User::ROLE_BARANGAY)
        ->name('barangay.rbi-updates.store');
    Route::post('/barangay/rbi-updates/zero-activity', [BarangayRbiUpdateController::class, 'storeZeroActivity'])
        ->middleware('role:'.User::ROLE_BARANGAY)->name('barangay.rbi-updates.zero-activity');
    Route::put('/barangay/rbi-residents/{resident}', [\App\Http\Controllers\RbiResidentController::class, 'update'])
        ->middleware('role:'.User::ROLE_BARANGAY)->name('barangay.rbi-residents.update');

    Route::put('/barangay/rbi-updates/{rbiUpdate}', [BarangayRbiUpdateController::class, 'update'])
        ->middleware('role:'.User::ROLE_BARANGAY)
        ->name('barangay.rbi-updates.update');
    Route::delete('/barangay/rbi-updates/{rbiUpdate}', [BarangayRbiUpdateController::class, 'destroy'])
        ->middleware('role:'.User::ROLE_BARANGAY)
        ->name('barangay.rbi-updates.destroy');

    Route::get('/barangay/rbi-updates/{rbiUpdate}/certification', [BarangayRbiUpdateController::class, 'certification'])
        ->middleware('role:'.User::ROLE_BARANGAY)
        ->name('barangay.rbi-updates.certification');

    Route::post('/barangay/rbi-updates/{rbiUpdate}/submit', [BarangayRbiUpdateController::class, 'submit'])
        ->middleware('role:'.User::ROLE_BARANGAY)
        ->name('barangay.rbi-updates.submit');

    Route::post('/barangay/rbi-updates/{rbiUpdate}/add-to-registry', [BarangayRbiUpdateController::class, 'addToRegistry'])
        ->middleware('role:'.User::ROLE_BARANGAY)
        ->name('barangay.rbi-updates.add-to-registry');

    Route::get('/generated-report-history/{barangay}/{month}', [\App\Http\Controllers\GeneratedReportHistoryController::class, 'show'])
        ->middleware('role:'.User::ROLE_MUNICIPAL_LGU.','.User::ROLE_BARANGAY)
        ->where('month', '[0-9]{4}-[0-9]{2}')
        ->name('rbi.generated-history.show');

    Route::get('/rbi-updates/{rbiUpdate}/download', [BarangayRbiUpdateController::class, 'download'])
        ->middleware('role:'.User::ROLE_MUNICIPAL_LGU.','.User::ROLE_BARANGAY)
        ->name('rbi-updates.download');

    Route::get('/rbi-updates/{rbiUpdate}', [BarangayRbiUpdateController::class, 'show'])
        ->middleware('role:'.User::ROLE_MUNICIPAL_LGU.','.User::ROLE_BARANGAY)
        ->name('rbi-updates.show');

    Route::post('/barangay/signature-preview', [BarangayRbiUpdateController::class, 'previewSignature'])
        ->middleware('role:'.User::ROLE_BARANGAY)->name('barangay.signature-preview');

    Route::get('/rbi-updates/{rbiUpdate}/signatures/{type}/{family?}', [BarangayRbiUpdateController::class, 'signature'])
        ->middleware('role:'.User::ROLE_MUNICIPAL_LGU.','.User::ROLE_BARANGAY)
        ->whereIn('type', ['secretary', 'captain', 'certified'])
        ->whereNumber('family')
        ->name('rbi-updates.signature');

    Route::get('/rbi-updates/{rbiUpdate}/word-document', [BarangayRbiUpdateController::class, 'exportWord'])
        ->middleware('role:'.User::ROLE_MUNICIPAL_LGU.','.User::ROLE_BARANGAY)
        ->name('rbi-updates.export-word');

    Route::get('/rbi-updates/{rbiUpdate}/excel', [BarangayRbiUpdateController::class, 'exportExcel'])
        ->middleware('role:'.User::ROLE_MUNICIPAL_LGU.','.User::ROLE_BARANGAY)
        ->name('rbi-updates.export-excel');

    Route::get('/rbi-updates/{rbiUpdate}/pdf', [BarangayRbiUpdateController::class, 'exportPdf'])
        ->middleware('role:'.User::ROLE_MUNICIPAL_LGU.','.User::ROLE_BARANGAY)
        ->name('rbi-updates.export-pdf');

    Route::get('/dashboard/resident', [DashboardController::class, 'resident'])
        ->middleware('role:'.User::ROLE_RESIDENT)
        ->middleware('resident.approved')
        ->name('dashboard.resident');

    Route::get('/resident/request-document', [DashboardController::class, 'resident'])
        ->middleware('role:'.User::ROLE_RESIDENT)
        ->middleware('resident.approved')
        ->name('resident.document-requests.create');

    Route::get('/resident/my-requests', [DashboardController::class, 'resident'])
        ->middleware('role:'.User::ROLE_RESIDENT)
        ->middleware('resident.approved')
        ->name('resident.document-requests.index');

    Route::post('/barangay/residents/{resident}/approve', [ResidentApprovalController::class, 'approve'])
        ->middleware('role:'.User::ROLE_BARANGAY)
        ->name('barangay.residents.approve');

    Route::post('/barangay/residents/{resident}/reject', [ResidentApprovalController::class, 'reject'])
        ->middleware('role:'.User::ROLE_BARANGAY)
        ->name('barangay.residents.reject');

    Route::post('/municipal/secretaries/{secretary}/approve', [SecretaryApprovalController::class, 'approve'])
        ->middleware('role:'.User::ROLE_MUNICIPAL_LGU)
        ->name('municipal.secretaries.approve');

    Route::post('/municipal/secretaries/{secretary}/reject', [SecretaryApprovalController::class, 'reject'])
        ->middleware('role:'.User::ROLE_MUNICIPAL_LGU)
        ->name('municipal.secretaries.reject');

    Route::middleware('role:'.User::ROLE_MUNICIPAL_LGU)->group(function () {
        Route::post('/municipal/secretary-access/{accessRequest}/approve', [SecretaryApprovalController::class, 'approveAccess'])
            ->name('municipal.secretary-access.approve');
        Route::post('/municipal/secretary-access/{accessRequest}/reject', [SecretaryApprovalController::class, 'rejectAccess'])
            ->name('municipal.secretary-access.reject');
    });

    Route::put('/barangay/document-requests/{documentRequest}', [BarangayDocumentRequestController::class, 'update'])
        ->middleware('role:'.User::ROLE_BARANGAY)
        ->name('barangay.document-requests.update');

    Route::get('/registry', [RegistryController::class, 'index'])
        ->middleware('role:'.User::ROLE_BARANGAY)
        ->name('registry.index');

    Route::get('/barangay/resident-registry', [RegistryController::class, 'activeRegistry'])
        ->middleware('role:'.User::ROLE_BARANGAY)
        ->name('barangay.registry.active');

    Route::get('/barangay/resident-registry/print', \App\Http\Controllers\RegistryPrintController::class)
        ->middleware('role:'.User::ROLE_BARANGAY)
        ->name('barangay.registry.print');

    Route::get('/barangay/resident-registry/download', [\App\Http\Controllers\RegistryPrintController::class, 'download'])
        ->middleware('role:'.User::ROLE_BARANGAY)
        ->name('barangay.registry.download');

    Route::get('/barangay/living-in-barangay', [\App\Http\Controllers\ResidenceRegistryController::class, 'index'])
        ->middleware('role:'.User::ROLE_BARANGAY)->name('barangay.residence.index');
    Route::get('/barangay/residence-file', [\App\Http\Controllers\ResidenceRegistryController::class, 'download'])
        ->middleware('role:'.User::ROLE_BARANGAY)->name('barangay.residence.download');
    Route::put('/barangay/residence/{inhabitant}', [\App\Http\Controllers\ResidenceRegistryController::class, 'update'])
        ->middleware('role:'.User::ROLE_BARANGAY)->name('barangay.residence.update');

    Route::get('/barangay/new-inhabitants', [RegistryController::class, 'newInhabitants'])
        ->middleware('role:'.User::ROLE_BARANGAY)
        ->name('barangay.registry.new-inhabitants');

    Route::get('/barangay/deceased-records', [RegistryController::class, 'deceasedRecords'])
        ->middleware('role:'.User::ROLE_BARANGAY)
        ->name('barangay.registry.deceased');

    Route::get('/barangay/moved-out', [RegistryController::class, 'movedOut'])
        ->middleware('role:'.User::ROLE_BARANGAY)->name('barangay.registry.moved-out');
    Route::post('/barangay/moved-out', [RegistryController::class, 'storeMovedOut'])
        ->middleware('role:'.User::ROLE_BARANGAY)->name('barangay.registry.moved-out.store');

    Route::post('/registry', [RegistryController::class, 'store'])
        ->middleware('role:'.User::ROLE_BARANGAY)
        ->name('registry.store');

    Route::put('/registry/deceased/{deceasedInhabitant}', [RegistryController::class, 'updateDeceased'])
        ->middleware('role:'.User::ROLE_BARANGAY)
        ->name('registry.deceased.update');

    Route::put('/registry/new-inhabitants/{newInhabitant}', [RegistryController::class, 'updateNewInhabitant'])
        ->middleware('role:'.User::ROLE_BARANGAY)
        ->name('registry.new-inhabitants.update');

    Route::post('/registry/new-inhabitants', [RegistryController::class, 'storeNewInhabitant'])
        ->middleware('role:'.User::ROLE_BARANGAY)
        ->name('registry.new-inhabitants.store');

    Route::post('/registry/new-inhabitant-families', [RegistryController::class, 'storeNewInhabitantFamily'])
        ->middleware('role:'.User::ROLE_BARANGAY)
        ->name('registry.new-inhabitant-families.store');

    Route::post('/registry/new-inhabitant-monthly-reports', [RegistryController::class, 'storeNewInhabitantMonthlyReport'])
        ->middleware('role:'.User::ROLE_BARANGAY)
        ->name('registry.new-inhabitant-monthly-reports.store');

    Route::delete('/registry/new-inhabitants/{newInhabitant}', [RegistryController::class, 'destroyNewInhabitant'])
        ->middleware('role:'.User::ROLE_BARANGAY)->name('registry.new-inhabitants.destroy');
    Route::get('/registry/new-inhabitants/{newInhabitant}/edit', [RegistryController::class, 'editNewInhabitant'])
        ->middleware('role:'.User::ROLE_BARANGAY)->name('registry.new-inhabitants.edit');
    Route::get('/registry/new-inhabitant-monthly-reports/{month}/pdf', [RegistryController::class, 'downloadNewMonthlyReportPdf'])
        ->middleware('role:'.User::ROLE_BARANGAY)->name('registry.new-inhabitant-monthly-reports.pdf');
    Route::get('/registry/new-inhabitant-monthly-reports/{month}/submit', [RegistryController::class, 'signNewMonthlyReport'])
        ->middleware('role:'.User::ROLE_BARANGAY)->name('registry.new-inhabitant-monthly-reports.sign');
    Route::post('/registry/new-inhabitant-monthly-reports/{month}/submit', [RegistryController::class, 'submitNewMonthlyReport'])
        ->middleware('role:'.User::ROLE_BARANGAY)->name('registry.new-inhabitant-monthly-reports.submit');
    Route::post('/registry/report-history/{month}/prepare-arrivals', [RegistryController::class, 'prepareHistoryForArrivals'])
        ->middleware('role:'.User::ROLE_BARANGAY)->name('registry.history.prepare-arrivals');

    Route::post('/registry/new-inhabitants/{newInhabitant}/add-to-active', [RegistryController::class, 'addNewMemberToActive'])
        ->middleware('role:'.User::ROLE_BARANGAY)->name('registry.new-inhabitants.add-to-active');

    Route::post('/registry/new-inhabitant-families/add-to-active', [RegistryController::class, 'addNewFamilyToActive'])
        ->middleware('role:'.User::ROLE_BARANGAY)
        ->name('registry.new-inhabitant-families.add-to-active');

    Route::delete('/registry/new-inhabitant-families/remove-from-active', [RegistryController::class, 'removeNewFamilyFromActive'])
        ->middleware('role:'.User::ROLE_BARANGAY)
        ->name('registry.new-inhabitant-families.remove-from-active');

    Route::get('/registry/{inhabitant}/edit', [RegistryController::class, 'edit'])
        ->middleware('role:'.User::ROLE_BARANGAY)
        ->name('registry.edit');

    Route::get('/registry/{inhabitant}/movement', [RegistryController::class, 'movement'])
        ->middleware('role:'.User::ROLE_BARANGAY)->name('registry.movement');
    Route::put('/registry/{inhabitant}/movement', [RegistryController::class, 'updateMovement'])
        ->middleware('role:'.User::ROLE_BARANGAY)->name('registry.movement.update');

    Route::put('/registry/{inhabitant}', [RegistryController::class, 'update'])
        ->middleware('role:'.User::ROLE_BARANGAY)
        ->name('registry.update');

    Route::delete('/registry/{inhabitant}', [RegistryController::class, 'destroy'])
        ->middleware('role:'.User::ROLE_BARANGAY)
        ->name('registry.destroy');

    Route::get('/migration-monitoring', MigrationDashboardController::class)
        ->middleware('role:'.User::ROLE_MUNICIPAL_LGU.','.User::ROLE_BARANGAY)
        ->name('migration.dashboard');

    // Old bookmarks lead to the one supported prediction screen; retired experiments cannot run.
    $retiredPrediction = function (\Illuminate\Http\Request $request) {
        abort_unless($request->user()->isApproved(),403);
        $filters=$request->validate(['barangay_id'=>['nullable','integer','exists:barangays,id'],'year'=>['nullable','integer','between:1900,9999']]);
        return redirect()->route('municipal.prediction-forecast',array_filter($filters,fn($value)=>$value!==null));
    };
    foreach ([
        ['/municipal/prediction-analytics/svr','municipal.prediction-svr'],
        ['/migration-monitoring/demo','migration.demo'],
        ['/migration-monitoring/history-experiment','migration.history-experiment'],
        ['/municipal/prediction-analytics','municipal.prediction-analytics'],
        ['/municipal/prediction-analytics/scenarios','municipal.prediction-scenarios'],
    ] as [$path,$name]) {
        Route::get($path,$retiredPrediction)->middleware('role:'.User::ROLE_MUNICIPAL_LGU)->name($name);
    }

    Route::get('/municipal/rbi-report-history', [\App\Http\Controllers\MunicipalPredictionController::class, 'reports'])
        ->middleware('role:'.User::ROLE_MUNICIPAL_LGU)
        ->name('municipal.rbi-report-history');

    // Local statistics: municipal mahimong mopili og barangay; secretary own barangay ra.
    Route::controller(\App\Http\Controllers\PredictionDashboardController::class)
        ->middleware('role:'.User::ROLE_MUNICIPAL_LGU.','.User::ROLE_BARANGAY)->group(function () {
            Route::get('/prediction-dashboard', 'index')->name('prediction.dashboard');
            Route::get('/prediction-dashboard/population', 'index')->name('prediction.population');
            Route::get('/prediction-dashboard/migration-records', 'index')->name('prediction.migration');
            Route::post('/prediction-dashboard/issue', 'retiredStore')->name('prediction.store');
            Route::post('/prediction-dashboard/verify', 'verify')->name('prediction.verify');
            Route::post('/prediction-dashboard/sync', 'sync')->name('prediction.sync');
            Route::post('/prediction-dashboard/movements', 'recordMovement')->name('prediction.movements.store');
        });

    Route::get('/municipal/prediction-analytics/forecast', [\App\Http\Controllers\PredictionDashboardController::class, 'index'])
        ->middleware('role:'.User::ROLE_MUNICIPAL_LGU)
        ->name('municipal.prediction-forecast');

    // Mga karaang ML endpoint: redirect ang read, 410 ang prediction writes.
    foreach ([
        ['/municipal/prediction-analytics/pooled-svr', 'municipal.prediction-pooled'],
        ['/municipal/prediction-analytics/pooled-svr/evidence', 'municipal.prediction-pooled.evidence'],
        ['/municipal/prediction-analytics/pooled-svr/defense', 'municipal.prediction-pooled.defense'],
        ['/municipal/prediction-analytics/pooled-svr/future/{snapshot}', 'municipal.prediction-pooled.future.show'],
        ['/municipal/prediction-analytics/pooled-svr/future/{snapshot}/evidence', 'municipal.prediction-pooled.future.evidence'],
        ['/municipal/prediction-analytics/forecast/evidence', 'municipal.prediction-forecast-evidence'],
    ] as [$path, $name]) {
        Route::get($path, \App\Http\Controllers\RetiredMlForecastController::class)
            ->middleware('role:'.User::ROLE_MUNICIPAL_LGU)->name($name);
    }
    Route::post('/municipal/prediction-analytics/pooled-svr/future', \App\Http\Controllers\RetiredMlForecastController::class)
        ->middleware('role:'.User::ROLE_MUNICIPAL_LGU)->name('municipal.prediction-pooled.future.store');

    Route::get('/municipal/prediction-analytics/history/{barangay}', [\App\Http\Controllers\MunicipalPredictionController::class, 'history'])
        ->middleware('role:'.User::ROLE_MUNICIPAL_LGU)
        ->name('municipal.prediction-history');

    Route::post('/migration-monitoring/reporting-periods', [\App\Http\Controllers\MigrationReportingPeriodController::class, 'store'])
        ->middleware('role:'.User::ROLE_MUNICIPAL_LGU.','.User::ROLE_BARANGAY)
        ->name('migration.reporting-periods.store');

    Route::get('/spatial-visualization', SpatialVisualizationController::class)
        ->middleware('role:'.User::ROLE_MUNICIPAL_LGU.','.User::ROLE_BARANGAY)
        ->name('spatial.index');

    Route::get('/spatial-visualization/layers/{layer}', \App\Http\Controllers\GisLayerController::class)
        ->middleware('role:'.User::ROLE_MUNICIPAL_LGU.','.User::ROLE_BARANGAY)
        ->name('spatial.layers');

    Route::get('/spatial-visualization/households/{household}/members', [\App\Http\Controllers\MapHouseholdController::class, 'members'])
        ->middleware('role:'.User::ROLE_MUNICIPAL_LGU.','.User::ROLE_BARANGAY)
        ->name('spatial.households.members');

    Route::post('/spatial-visualization/households', [\App\Http\Controllers\MapHouseholdController::class, 'store'])
        ->middleware('role:'.User::ROLE_MUNICIPAL_LGU.','.User::ROLE_BARANGAY)
        ->name('spatial.households.store');

    Route::put('/spatial-visualization/households/{household}', [\App\Http\Controllers\MapHouseholdController::class, 'update'])
        ->middleware('role:'.User::ROLE_MUNICIPAL_LGU.','.User::ROLE_BARANGAY)
        ->name('spatial.households.update');

    Route::post('/spatial-visualization/households/{household}/confirm-location', [\App\Http\Controllers\MapHouseholdController::class, 'confirmLocation'])
        ->middleware('role:'.User::ROLE_MUNICIPAL_LGU.','.User::ROLE_BARANGAY)
        ->name('spatial.households.confirm');

    Route::get('/resident/payment-history', [\App\Http\Controllers\DocumentPaymentHistoryController::class, 'index'])
        ->middleware(['role:'.User::ROLE_RESIDENT, 'resident.approved'])
        ->name('resident.document-payments.history');

    Route::get('/barangay/payment-history', [\App\Http\Controllers\DocumentPaymentHistoryController::class, 'index'])
        ->middleware('role:'.User::ROLE_BARANGAY)
        ->name('barangay.document-payments.history');

    Route::get('/payment-history/{paymentHistory}/proof', [\App\Http\Controllers\DocumentPaymentHistoryController::class, 'proof'])
        ->middleware('role:'.User::ROLE_RESIDENT.','.User::ROLE_BARANGAY)
        ->name('document-payments.history.proof');

    Route::post('/resident/document-requests', [DocumentRequestController::class, 'store'])
        ->middleware('role:'.User::ROLE_RESIDENT)
        ->middleware('resident.approved')
        ->name('resident.document-requests.store');

    Route::post('/resident/document-requests/{documentRequest}/gcash-payment', [DocumentPaymentController::class, 'submit'])
        ->middleware('role:'.User::ROLE_RESIDENT)
        ->middleware('resident.approved')
        ->name('resident.document-payments.submit');

    Route::post('/resident/document-requests/{documentRequest}/in-person-payment', [DocumentPaymentController::class, 'inPerson'])
        ->middleware(['role:'.User::ROLE_RESIDENT, 'resident.approved'])
        ->name('resident.document-payments.in-person');

    Route::post('/barangay/document-requests/{documentRequest}/fee', [DocumentPaymentController::class, 'assess'])
        ->middleware('role:'.User::ROLE_BARANGAY)
        ->name('barangay.document-payments.assess');

    Route::post('/barangay/document-requests/{documentRequest}/in-person-payment/receive', [DocumentPaymentController::class, 'receiveInPerson'])
        ->middleware('role:'.User::ROLE_BARANGAY)
        ->name('barangay.document-payments.receive-in-person');

    Route::post('/barangay/document-requests/{documentRequest}/gcash-payment/verify', [DocumentPaymentController::class, 'verify'])
        ->middleware('role:'.User::ROLE_BARANGAY)
        ->name('barangay.document-payments.verify');

    Route::get('/document-requests/{documentRequest}/gcash-payment/proof', [DocumentPaymentController::class, 'proof'])
        ->middleware('role:'.User::ROLE_RESIDENT.','.User::ROLE_BARANGAY)
        ->name('document-payments.proof');

});
