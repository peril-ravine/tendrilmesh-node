<?php

use App\Http\Controllers\NodeBridgeController;
use Illuminate\Support\Facades\Route;

Route::get('/user', function (\Illuminate\Http\Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

// Everything else under /api/* belongs to the node kernel.
Route::any('/{any?}', NodeBridgeController::class)->where('any', '.*');
