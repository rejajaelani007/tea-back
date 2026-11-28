<?php

use App\Core\Authentication\SessionController;
use Illuminate\Support\Facades\Route;

Route::post('login',[SessionController::class,'login'])->middleware('throttle:10,1');
Route::middleware('hris.user')->group(function () {
    Route::put('me',[SessionController::class,'update']);
    Route::get('me',[SessionController::class,'me']);
    Route::post('logout',[SessionController::class,'logout']);
});
