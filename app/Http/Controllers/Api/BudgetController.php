<?php

namespace App\Http\Controllers\Api;

use App\Application\Copilot\Budget\BudgetService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BudgetController extends Controller
{
    public function summary(Request $request, BudgetService $budget): JsonResponse
    {
        return response()->json($budget->getSummary($request->user()->id));
    }
}
