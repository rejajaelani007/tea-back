<?php

use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    require __DIR__.'/api/auth.php';
    Route::middleware('hris.user')->group(__DIR__.'/api/hris.php');
});
