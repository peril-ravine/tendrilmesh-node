<?php

use App\Http\Controllers\NodeBridgeController;
use Illuminate\Support\Facades\Route;

// Everything else under /api/* belongs to the node kernel.
Route::any('/{any?}', NodeBridgeController::class)->where('any', '.*');
