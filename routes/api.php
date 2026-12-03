<?php

use App\Http\Controllers\Api\BudgetController;
use App\Http\Controllers\Api\CaseController;
use App\Http\Controllers\Api\DocumentController;
use App\Http\Controllers\Api\HealthController;
use App\Http\Controllers\Api\RetrievalController;
use App\Http\Controllers\Api\WorkflowRunController;
use Illuminate\Support\Facades\Route;

Route::get('/ready', [HealthController::class, 'ready']);

Route::middleware(['web', 'auth', 'throttle:api'])->group(function () {
    Route::get('/cases', [CaseController::class, 'index']);
    Route::post('/cases', [CaseController::class, 'store']);
    Route::get('/cases/{case}', [CaseController::class, 'show']);
    Route::delete('/cases/{case}', [CaseController::class, 'destroy']);

    Route::get('/workflow-runs/{run}', [WorkflowRunController::class, 'show']);
    Route::post('/workflow-runs/{run}/approve', [WorkflowRunController::class, 'approve']);
    Route::post('/workflow-runs/{run}/edit-and-approve', [WorkflowRunController::class, 'editAndApprove']);
    Route::post('/workflow-runs/{run}/reject', [WorkflowRunController::class, 'reject']);

    Route::post('/retrieval/search', [RetrievalController::class, 'search']);

    Route::get('/budget/summary', [BudgetController::class, 'summary']);

    Route::get('/documents', [DocumentController::class, 'index']);
    Route::get('/documents/{document}/status', [DocumentController::class, 'status']);
});
