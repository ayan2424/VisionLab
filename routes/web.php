<?php

use App\Http\Controllers\ProfileController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\CourseController;
use App\Http\Controllers\EnrollmentController;
use App\Http\Controllers\AssignmentController;
use App\Http\Controllers\SubmissionController;
use App\Http\Controllers\AnnouncementController;
use App\Http\Controllers\ProgressController;
use App\Http\Controllers\Admin\AdminController;
use App\Http\Controllers\Admin\AdminUserController;
use App\Http\Controllers\Admin\ExtensionController;
use App\Http\Controllers\Admin\AdminAnalyticsController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

/*
|--------------------------------------------------------------------------
| Public Routes
|--------------------------------------------------------------------------
*/
Route::match(['get', 'post'], '/setup/{invitation}/{revision}', [\App\Http\Controllers\InvitationController::class, 'setup'])
    ->middleware(['signed', 'throttle:20,1'])->name('invitation.setup');

Route::get('/', fn () => Inertia::render('Public/Home'))->name('home');

Route::get('/healthz', [\App\Http\Controllers\HealthController::class, 'check'])->name('health');

Route::get('/offline', fn () => Inertia::render('Public/Offline'))->name('offline');

// ── SEO Public Pages ──────────────────────────────────────────────────
Route::get('/about', fn () => Inertia::render('Public/About'))->name('about');
Route::get('/features', fn () => Inertia::render('Public/Features'))->name('features');
Route::get('/contact', fn () => Inertia::render('Public/Contact'))->name('contact');
Route::post('/contact', [\App\Http\Controllers\ContactController::class, 'submit'])
    ->middleware('throttle:5,1')
    ->name('contact.submit');
Route::get('/docs', fn () => Inertia::render('Public/Docs'))->name('docs');

// ── Student Portfolio ─────────────────────────────────────────────────
Route::get('/u/{key}', [\App\Http\Controllers\PublicProfileController::class, 'show'])->whereUuid('key')->name('portfolio.show');

/*
|--------------------------------------------------------------------------
| Authenticated Routes
|--------------------------------------------------------------------------
*/
Route::middleware(['auth', 'verified'])->group(function () {

    Route::get('/lab-room', [\App\Http\Controllers\LabRoomController::class, 'index'])->middleware('throttle:30,1');
    Route::post('/lab-room/{slug}/ask', [\App\Http\Controllers\LabRoomController::class, 'ask'])->middleware('throttle:ai');

    Route::controller(\App\Http\Controllers\PushSubscriptionController::class)->group(function () {
        Route::get('/inbox', 'index');
        Route::post('/inbox/{id}/read', 'read');
        Route::post('/push-subscriptions', 'store')->middleware('throttle:push');
        Route::delete('/push-subscriptions', 'revoke');
    });

    Route::controller(\App\Http\Controllers\RecordingController::class)->group(function () {
        Route::get('/admin/recordings/{recording}', 'review');
        Route::post('/admin/recordings/{recording}', 'decide');
        Route::get('/recordings/{recording}/playback', 'play');
    });

    // Dashboard
    Route::get('/editor-access/{port}', [\App\Http\Controllers\WorkspaceController::class, 'editorAccess'])->whereNumber('port');
    Route::get('/dashboard', [DashboardController::class, 'index'])->middleware(['auth', 'verified'])->name('dashboard');

    // The native workbench uses the portal session and CSRF middleware. Never
    // provision an API token or a provider credential in a project container.
    Route::prefix('editor-ai')->middleware('throttle:ai')
        ->controller(\App\Http\Controllers\Api\AiController::class)->group(function () {
            Route::post('/chat', 'chatCompletions');
            Route::get('/pending', 'pendingPatches');
            Route::post('/{patch}/approve', 'approvePatch')->whereNumber('patch');
            Route::post('/{patch}/reject', 'rejectPatch')->whereNumber('patch');
        });

    // ── Portal-Wide Vision AI Copilot ──────────────────────────────────
    Route::post('/api/portal-ai/chat', [\App\Http\Controllers\PortalAiController::class, 'chat'])
        ->middleware('throttle:30,1')
        ->name('portal.ai.chat');

    // ── Workspace ──────────────────────────────────────────────────────
    Route::get('/workspace/{workspace}/chat', [\App\Http\Controllers\WorkspaceChatController::class, 'index']);
    Route::post('/workspace/{workspace}/chat', [\App\Http\Controllers\WorkspaceChatController::class, 'store'])->middleware('throttle:30,1');
    Route::prefix('workspace/{workspace:slug}/video')->middleware('throttle:30,1')
        ->controller(\App\Http\Controllers\WorkspaceCallController::class)->group(function () {
            Route::get('/status', 'status');
            Route::post('/start', 'start');
            Route::post('/end', 'end');
        });
    Route::get('/workspace', [\App\Http\Controllers\WorkspaceController::class, 'index'])->name('workspace.index');
    Route::get('/workspace/create', [\App\Http\Controllers\WorkspaceController::class, 'create'])->name('workspace.create');
    Route::post('/workspace', [\App\Http\Controllers\WorkspaceController::class, 'store'])->name('workspace.store');
    Route::get('/workspace/{workspace:slug}/rebuild', [\App\Http\Controllers\WorkspaceController::class, 'rebuildView'])->name('workspace.rebuild');
    Route::post('/workspace/{workspace:slug}/rebuild/process', [\App\Http\Controllers\WorkspaceController::class, 'processRebuild'])->name('workspace.process_rebuild');
    Route::get('/workspace/{workspace:slug}/restart', [\App\Http\Controllers\WorkspaceController::class, 'restartView'])->name('workspace.restart');
    Route::post('/workspace/{workspace:slug}/restart/process', [\App\Http\Controllers\WorkspaceController::class, 'processRestart'])->name('workspace.process_restart');
    Route::get('/workspace/{workspace}', [\App\Http\Controllers\WorkspaceController::class, 'show'])->name('workspace.show');
    Route::post('/workspace/{workspace}/start', [\App\Http\Controllers\WorkspaceController::class, 'start'])->name('workspace.start');
    Route::post('/workspace/{workspace}/stop', [\App\Http\Controllers\WorkspaceController::class, 'stop'])->name('workspace.stop');

    Route::delete('/workspace/{workspace}', [\App\Http\Controllers\WorkspaceController::class, 'destroy'])->name('workspace.destroy');
    Route::post('/workspace/{workspace}/heartbeat', [\App\Http\Controllers\WorkspaceController::class, 'heartbeat'])->name('workspace.heartbeat');
    Route::get('/workspace/{workspace}/status', [\App\Http\Controllers\WorkspaceController::class, 'status'])->name('workspace.status');
    Route::get('/workspace/{workspace}/ping', [\App\Http\Controllers\WorkspaceController::class, 'ping'])->name('workspace.ping');

    // ── Workspace File I/O ──────────────────────────────────────────────
    Route::get('/workspace/{workspace}/files', [\App\Http\Controllers\WorkspaceController::class, 'files'])->name('workspace.files');
    Route::get('/workspace/{workspace}/read-file', [\App\Http\Controllers\WorkspaceController::class, 'readFile'])->name('workspace.readFile');
    Route::get('/workspace/{workspace}/download-file', [\App\Http\Controllers\WorkspaceController::class, 'downloadFile'])->name('workspace.downloadFile');
    Route::post('/workspace/{workspace}/write-file', [\App\Http\Controllers\WorkspaceController::class, 'writeFile'])->name('workspace.writeFile');
    Route::post('/workspace/{workspace}/create-file', [\App\Http\Controllers\WorkspaceController::class, 'createFile'])->name('workspace.createFile');
    Route::delete('/workspace/{workspace}/delete-file', [\App\Http\Controllers\WorkspaceController::class, 'deleteFile'])->name('workspace.deleteFile');
    Route::post('/workspace/{workspace}/rename-file', [\App\Http\Controllers\WorkspaceController::class, 'renameFile'])->name('workspace.renameFile');

    // ── Workspace Extension Manager ────────────────────────────────────
    Route::post('/workspace/{workspace}/extensions/{extension}/install', [\App\Http\Controllers\WorkspaceExtensionManagerController::class, 'install'])->name('workspace.extensions.install');
    Route::delete('/workspace/{workspace}/extensions/{extension}/uninstall', [\App\Http\Controllers\WorkspaceExtensionManagerController::class, 'uninstall'])->name('workspace.extensions.uninstall');


    // ── Courses ────────────────────────────────────────────────────────
    Route::get('/courses', [CourseController::class, 'index'])->name('courses.index');
    Route::get('/courses/create', [CourseController::class, 'create'])->name('courses.create');
    Route::post('/courses', [CourseController::class, 'store'])->name('courses.store');
    Route::get('/courses/{slug}', [CourseController::class, 'show'])->name('courses.show');
    Route::get('/courses/{slug}/edit', [CourseController::class, 'edit'])->name('courses.edit');
    Route::put('/courses/{slug}', [CourseController::class, 'update'])->name('courses.update');
    Route::delete('/courses/{slug}', [CourseController::class, 'destroy'])->name('courses.destroy');
    Route::get('/courses/{course:slug}/roster', [\App\Http\Controllers\CourseController::class, 'roster'])->name('courses.roster');
    Route::put('/courses/{course:slug}/extensions', [\App\Http\Controllers\CourseExtensionController::class, 'update'])->name('courses.extensions.update');

    // ── Enrollments ────────────────────────────────────────────────────
    Route::post('/invitations/{invitation}/{action}', [\App\Http\Controllers\InvitationController::class, 'respond'])
        ->whereIn('action', ['accept', 'decline', 'resend', 'revoke'])->middleware('throttle:30,1');
    Route::get('/join', [EnrollmentController::class, 'joinForm'])->name('enrollments.join');
    Route::post('/join', [EnrollmentController::class, 'joinByCode'])->name('enrollments.join.post');
    Route::post('/courses/{course:slug}/invite', [EnrollmentController::class, 'invite'])->name('enrollments.invite');
    Route::post('/courses/{course:slug}/enrollments/add', [EnrollmentController::class, 'addByStudentId'])->name('enrollments.add_by_id');
    Route::post('/courses/{course:slug}/import-csv', [EnrollmentController::class, 'importCsv'])->name('enrollments.import_csv');
    Route::delete('/courses/{course:slug}/students/{studentId}', [EnrollmentController::class, 'remove'])->name('enrollments.remove');

    // ── Assignments ────────────────────────────────────────────────────
    Route::get('/courses/{course:slug}/assignments/create', [AssignmentController::class, 'create'])->name('assignments.create');
    Route::post('/courses/{course:slug}/assignments', [AssignmentController::class, 'store'])->name('assignments.store');
    Route::get('/assignments/{assignment}', [AssignmentController::class, 'show'])->name('assignments.show');
    Route::get('/assignments/{assignment}/edit', [AssignmentController::class, 'edit'])->name('assignments.edit');
    Route::put('/assignments/{assignment}', [AssignmentController::class, 'update'])->name('assignments.update');
    Route::delete('/assignments/{assignment}', [AssignmentController::class, 'destroy'])->name('assignments.destroy');

    // ── Submissions ────────────────────────────────────────────────────
    Route::post('/assignments/{assignment}/start',          [SubmissionController::class, 'start'])->name('submissions.start');
    Route::get('/assignments/{assignment}/ide',             [SubmissionController::class, 'ide'])->name('submissions.ide');
    Route::post('/assignments/{assignment}/save-snapshot',  [SubmissionController::class, 'saveSnapshot'])->name('submissions.save');
    Route::post('/assignments/{assignment}/submit',         [SubmissionController::class, 'submit'])->name('submissions.submit');
    Route::get('/submissions',                              [SubmissionController::class, 'queue'])->name('submissions.queue');
    Route::get('/grading/queue',                            [SubmissionController::class, 'queue'])->name('grading.queue');
    Route::get('/submissions/{submission}',                 [SubmissionController::class, 'show'])->name('submissions.show');
    Route::patch('/submissions/{submission}/grade',         [SubmissionController::class, 'grade'])->name('submissions.grade');

    // ── Announcements ──────────────────────────────────────────────────
    Route::get('/announcements', [\App\Http\Controllers\GlobalAnnouncementController::class, 'index'])->name('announcements.index');
    Route::get('/announcements/create', [\App\Http\Controllers\GlobalAnnouncementController::class, 'create'])->name('announcements.create');
    Route::post('/announcements', [\App\Http\Controllers\GlobalAnnouncementController::class, 'store'])->name('announcements.store_global');
    Route::delete('/announcements/global/{announcement}', [\App\Http\Controllers\GlobalAnnouncementController::class, 'destroy'])->name('announcements.destroy_global');
    Route::post('/courses/{course:slug}/announcements', [AnnouncementController::class, 'store'])->name('announcements.store');
    Route::delete('/announcements/{announcement}', [AnnouncementController::class, 'destroy'])->name('announcements.destroy');
    Route::post('/announcements/{announcement}/read', [\App\Http\Controllers\AnnouncementReadController::class, 'markAsRead'])->name('announcements.read');

    // ── Progress ───────────────────────────────────────────────────────
    Route::get('/progress', [ProgressController::class, 'index'])->name('progress.index');

    // ── Gamification ───────────────────────────────────────────────────
    Route::get('/gamification', [\App\Http\Controllers\GamificationController::class, 'index'])->name('gamification.index');

    // ── Contributions (Heatmap) ────────────────────────────────────────
    Route::get('/api/contributions', [\App\Http\Controllers\ContributionController::class, 'heatmap'])->name('contributions.heatmap');


    // ── Profile ────────────────────────────────────────────────────────
    Route::put('/profile/reminders', [ProfileController::class, 'reminders']);
    Route::post('/profile/revoke', [\App\Http\Controllers\Auth\AccountSecurityController::class, 'revoke'])->middleware('throttle:5,1');
    Route::post('/profile/mfa/{action}', [\App\Http\Controllers\Auth\AccountSecurityController::class, 'mfa'])
        ->whereIn('action', ['start', 'confirm', 'disable'])->middleware('throttle:6,1');
    Route::put('/profile/portfolio', [\App\Http\Controllers\PublicProfileController::class, 'update']);
    Route::get('/profile/dashboard', [ProfileController::class, 'index'])  ->name('profile.index');
    Route::get('/profile',    [ProfileController::class, 'edit'])  ->name('profile.edit');
    Route::patch('/profile',  [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    // ── Admin Panel ────────────────────────────────────────────────────
    Route::middleware(['role:admin', 'throttle:admin'])->prefix('admin')->name('admin.')->group(function () {
        Route::get('/', [AdminController::class, 'index'])->name('dashboard');

        // Users
        Route::get('/users', [AdminUserController::class, 'index'])->name('users.index');
        Route::get('/users/create', [AdminUserController::class, 'create'])->name('users.create');
        Route::post('/users', [AdminUserController::class, 'store'])->name('users.store');
        Route::get('/users/{user}/impersonate', [AdminUserController::class, 'impersonate'])->name('users.impersonate');
        Route::get('/users/{user}/export', [AdminUserController::class, 'exportGdpr'])->name('users.export');
        Route::get('/users/{user}/edit', [AdminUserController::class, 'edit'])->name('users.edit');
        Route::put('/users/{user}', [AdminUserController::class, 'update'])->name('users.update');
        Route::post('/users/{user}/suspend', [AdminUserController::class, 'suspend'])->name('users.suspend');
        Route::post('/users/{user}/activate', [AdminUserController::class, 'activate'])->name('users.activate');
        Route::delete('/users/{user}', [AdminUserController::class, 'destroy'])->name('users.destroy');

        // Extensions
        Route::get('/extensions', [ExtensionController::class, 'index'])->name('extensions.index');
        Route::get('/extensions/create', [ExtensionController::class, 'create'])->name('extensions.create');
        Route::post('/extensions', [ExtensionController::class, 'store'])->name('extensions.store');
        Route::get('/extensions/{extension}/edit', [ExtensionController::class, 'edit'])->name('extensions.edit');
        Route::put('/extensions/{extension}', [ExtensionController::class, 'update'])->name('extensions.update');
        Route::patch('/extensions/{extension}/toggle', [ExtensionController::class, 'toggleGlobal'])->name('extensions.toggle');
        Route::delete('/extensions/{extension}', [ExtensionController::class, 'destroy'])->name('extensions.destroy');

        // Workspaces
        Route::get('/workspaces', [\App\Http\Controllers\Admin\AdminWorkspaceController::class, 'index'])->name('workspaces.index');
        Route::get('/workspaces/{workspace}', [\App\Http\Controllers\Admin\AdminWorkspaceController::class, 'show'])->name('workspaces.show');
        Route::post('/workspaces/{workspace}/stop', [\App\Http\Controllers\Admin\AdminWorkspaceController::class, 'stop'])->name('workspaces.stop');
        Route::post('/workspaces/{workspace}/archive', [\App\Http\Controllers\Admin\AdminWorkspaceController::class, 'archive'])->name('workspaces.archive');
        Route::delete('/workspaces/{workspace}', [\App\Http\Controllers\Admin\AdminWorkspaceController::class, 'destroy'])->name('workspaces.destroy');
        Route::patch('/workspaces/{workspace}/extensions/{extension}/toggle', [\App\Http\Controllers\Admin\AdminWorkspaceController::class, 'toggleExtension'])->name('workspaces.extensions.toggle');

        // Workspace Templates
        Route::resource('templates', \App\Http\Controllers\Admin\AdminTemplateController::class)->except(['show']);

        // Quotas
        Route::get('/quotas', [\App\Http\Controllers\Admin\AdminQuotaController::class, 'index'])->name('quotas.index');
        Route::post('/quotas', [\App\Http\Controllers\Admin\AdminQuotaController::class, 'updateGlobal'])->name('quotas.updateGlobal');

        // Institute ERP (Campus, Department, Course Batch)
        Route::resource('campuses', \App\Http\Controllers\Admin\AdminCampusController::class);
        Route::resource('departments', \App\Http\Controllers\Admin\AdminDepartmentController::class);
        Route::resource('batches', \App\Http\Controllers\Admin\AdminCourseBatchController::class);

        // Extended ERP & LMS
        Route::resource('challans', \App\Http\Controllers\Admin\AdminFeeChallanController::class);
        Route::resource('employees', \App\Http\Controllers\Admin\AdminEmployeeController::class);
        Route::resource('library', \App\Http\Controllers\Admin\AdminLibraryController::class);

        Route::get('/inquiries', [\App\Http\Controllers\ContactController::class, 'index'])->name('inquiries.index');

        // Audit Logs
        Route::get('/audits', [\App\Http\Controllers\Admin\AdminAuditController::class, 'index'])->name('audits.index');

        // Analytics
        Route::get('/analytics', [AdminAnalyticsController::class, 'index'])->name('analytics');

        // System Configs
        Route::get('/system', [\App\Http\Controllers\Admin\AdminSystemController::class, 'index'])->name('system.index');
        Route::post('/system/flags', [\App\Http\Controllers\Admin\AdminSystemController::class, 'updateFlags'])->name('system.flags.update');
        Route::post('/system/maintenance', [\App\Http\Controllers\Admin\AdminSystemController::class, 'toggleMaintenance'])->name('system.maintenance.toggle');

        // Webhooks
        Route::resource('webhooks', \App\Http\Controllers\Admin\AdminWebhookController::class)->except(['show']);

        // System Status (infrastructure probe dashboard — admin-only)
        Route::get('/status', [\App\Http\Controllers\HealthController::class, 'status'])->name('status');
    });
});

// Stop impersonation route (Needs to be inside `auth` but NOT `admin` middleware, because the impersonated user might not be an admin!)
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/stop-impersonating', [\App\Http\Controllers\Admin\AdminUserController::class, 'stopImpersonating'])->name('stop_impersonating');
});

require __DIR__.'/auth.php';
