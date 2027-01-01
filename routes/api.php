<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\AiConfigController;

Route::middleware(['auth:sanctum', 'account.active', 'verified'])->get('/user', function (Request $request) {
    return $request->user();
});

Route::middleware(['auth:sanctum', 'account.active', 'verified', 'throttle:push'])->post('/push-subscriptions', [\App\Http\Controllers\PushSubscriptionController::class, 'store']);



/*
|--------------------------------------------------------------------------
| Workspace File I/O API (Phase 2)
|--------------------------------------------------------------------------
*/
Route::middleware(['auth:sanctum', 'account.active', 'verified', 'throttle:file-api'])
    ->prefix('workspace/{slug}')->name('api.workspace.')->group(function () {
    Route::get('/files',       [\App\Http\Controllers\WorkspaceFileController::class, 'list'])
        ->name('files');
    Route::get('/read-file',   [\App\Http\Controllers\WorkspaceFileController::class, 'read'])
        ->name('read-file');
    Route::post('/write-file', [\App\Http\Controllers\WorkspaceFileController::class, 'write'])
        ->name('write-file');
    Route::post('/create-file',[\App\Http\Controllers\WorkspaceFileController::class, 'create'])
        ->name('create-file');
    Route::post('/delete-file',[\App\Http\Controllers\WorkspaceFileController::class, 'delete'])
        ->name('delete-file');
    Route::post('/rename-file',[\App\Http\Controllers\WorkspaceFileController::class, 'rename'])
        ->name('rename-file');
    
    // Phase 9: VisionGuard Forensics
    Route::post('/forensics/sync', [\App\Http\Controllers\Api\ForensicsController::class, 'sync'])
        ->name('forensics.sync');
});

// Trigger Rebuild from IDE Extension (Uses Workspace Token instead of Sanctum)
Route::post('/workspace/{slug}/trigger-rebuild', function(Request $request, $slug) {
    $workspace = \App\Models\Workspace::where('slug', $slug)->firstOrFail();
    if (!$workspace->token || !hash_equals($workspace->token, (string) $request->bearerToken())) {
        abort(401, 'Unauthorized access from extension.');
    }
    abort_unless($workspace->isRunning(), 409);
    $workspace->update(['rebuild_requested_at' => now()]);
    return response()->json(['status' => 'requested'], 202);
})->name('api.workspace.trigger-rebuild');



/*
|--------------------------------------------------------------------------
| AI Agent API (Phase 4 - Continue Integration)
|--------------------------------------------------------------------------
*/
Route::middleware(['auth:sanctum', 'account.active', 'verified', 'throttle:ai'])
    ->prefix('ai/v1')->name('api.ai.')->group(function () {
    Route::post('/chat/completions', [\App\Http\Controllers\Api\AiController::class, 'chatCompletions'])
        ->name('chat.completions');
});

Route::middleware(['auth:sanctum', 'account.active', 'verified', 'throttle:ai'])
    ->prefix('ai/patches')->name('api.ai.patches.')->group(function () {
    Route::get('/pending', [\App\Http\Controllers\Api\AiController::class, 'pendingPatches'])
        ->name('pending');
    Route::post('/{patch}/approve', [\App\Http\Controllers\Api\AiController::class, 'approvePatch'])
        ->name('approve');
    Route::post('/{patch}/reject', [\App\Http\Controllers\Api\AiController::class, 'rejectPatch'])
        ->name('reject');
    Route::get('/plans/{session}', [\App\Http\Controllers\Api\AiController::class, 'planStatus'])->name('plans.status');
    Route::post('/execute-plan', [\App\Http\Controllers\Api\AiController::class, 'executePlan'])
        ->name('execute-plan');
});

Route::middleware(['auth:sanctum', 'account.active', 'verified'])->post('/ai/execute', function (Illuminate\Http\Request $request) {
    return response()->json(['error' => 'Direct writing/execution is forbidden.'], 403);
});




/*
|--------------------------------------------------------------------------
| Health Check (Phase 9)
|--------------------------------------------------------------------------
*/
Route::get('/health', [\App\Http\Controllers\HealthController::class, 'check']);

/*
|--------------------------------------------------------------------------
| VisionGuard Telemetry API (Phase 9)
|--------------------------------------------------------------------------
*/
Route::middleware(['auth:sanctum', 'account.active', 'verified'])->prefix('visionguard')->name('api.visionguard.')->group(function () {
    Route::post('/log', [\App\Http\Controllers\VisionGuardController::class, 'logEvent'])->name('log');
    Route::get('/forensics', [\App\Http\Controllers\VisionGuardController::class, 'getForensics'])->name('forensics');
});

Route::post('/webhook/deploy', [\App\Http\Controllers\WebhookController::class, 'deploy']);

/*
|--------------------------------------------------------------------------
| Extension Registry API (Phase 4)
|--------------------------------------------------------------------------
*/
Route::middleware(['auth:sanctum', 'account.active', 'verified'])->prefix('extensions')->name('api.extensions.')->group(function () {
    Route::get('/', function () {
        return response()->json(\App\Models\Extension::where('is_active', true)->get()->map(function ($ext) {
            return [
                'id' => $ext->id,
                'name' => $ext->name,
                'identifier' => $ext->package_identifier,
                'version' => $ext->version,
                'sha256_checksum' => $ext->checksum,
                'is_global' => $ext->is_global,
                'is_builtin' => $ext->is_builtin,
                'is_active' => $ext->is_active,
            ];
        }));
    })->name('index');

    Route::get('/{packageIdentifier}/download', [\App\Http\Controllers\ExtensionRegistryController::class, 'download'])
        ->name('download');
        
    Route::get('/{packageIdentifier}/metadata', [\App\Http\Controllers\ExtensionRegistryController::class, 'metadata'])
        ->name('metadata');
});

Route::middleware(['auth:sanctum', 'account.active', 'verified', 'throttle:30,1'])
    ->prefix('workspace/{workspace:slug}/video')
    ->controller(\App\Http\Controllers\WorkspaceCallController::class)->group(function () {
        Route::get('/status', 'status');
        Route::post('/start', 'start');
        Route::post('/end', 'end');
    });

Route::middleware(['auth:sanctum', 'account.active', 'verified', 'throttle:30,1'])
    ->prefix('workspace/{workspace:slug}/chat')
    ->controller(\App\Http\Controllers\WorkspaceChatController::class)->group(function () {
        Route::get('/', 'index');
        Route::post('/', 'store');
    });
