<?php

use Illuminate\Support\Facades\Broadcast;

/*
|--------------------------------------------------------------------------
| TendrilMesh broadcast channels
|--------------------------------------------------------------------------
|
| Channel names mirror tendrilmesh-control so the shared Dart frontend
| subscribes identically against either backend. Domain-scoped channels
| are public (the WASM client has no private-channel auth flow yet);
| admin-config stays private for future authenticated dashboard use.
|
*/

Broadcast::channel('site-updates.{domain}', function ($user, $domain) {
    return true;
});

Broadcast::channel('page-changes.{domain}', function ($user, $domain) {
    return true;
});

Broadcast::channel('content-updates.{domain}', function ($user, $domain) {
    return true;
});

Broadcast::channel('server-logs', function ($user) {
    return (bool) $user;
});

Broadcast::channel('admin-config.{domain}', function ($user, $domain) {
    return $user !== null;
});
