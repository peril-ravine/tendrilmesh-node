<?php

use App\Http\Controllers\NodeBridgeController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| TendrilMesh node catch-all
|--------------------------------------------------------------------------
|
| Every request that isn't a Laravel-native route is handed to the node
| kernel: site shells, /api/site-config + /api/page-config, content,
| auth, dashboard, observability, site-admin, reputation/trust, digital
| commons, and P2P gossip/resource routes.
|
*/
Route::any('/{any?}', NodeBridgeController::class)->where('any', '.*')->name('node.bridge');
