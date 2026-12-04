<?php

use App\Http\Controllers\WorkflowStreamController;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
})->middleware('auth');

Route::middleware('auth')
    ->withoutMiddleware([ValidateCsrfToken::class])
    ->prefix('api/workflows')
    ->group(function () {
        Route::post('/{workflowRun}/start', [WorkflowStreamController::class, 'start'])->name('workflows.start');
        Route::get('/{workflowRun}/stream', [WorkflowStreamController::class, 'stream'])->name('workflows.stream');
        Route::post('/{workflowRun}/cancel', [WorkflowStreamController::class, 'cancel'])->name('workflows.cancel');
    });
