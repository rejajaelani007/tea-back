<?php

use App\Core\Authorization\Registers;
use Illuminate\Support\Facades\Route;
use Tea\ERP\Resources;

require_once __DIR__.'/src/ProjectCards.php';
require_once __DIR__.'/src/FieldClaims.php';
Route::get('erp/cards/{key}/{id}',[\Tea\ERP\ProjectCards::class,'show'])->whereIn('key',['projects','customers','suppliers'])->whereNumber('id');
Route::get('field/assignments',[\Tea\ERP\FieldClaims::class,'mobile']);
Route::post('field/claims',[\Tea\ERP\FieldClaims::class,'submit']);
Route::get('field/proofs/{id}',[\Tea\ERP\FieldClaims::class,'photo'])->whereNumber('id');
Route::post('field/claims/{id}',[\Tea\ERP\FieldClaims::class,'decide'])->whereNumber('id');

$erpMenus=array_merge(array_keys(Resources::FORMS + \Tea\ERP\ProjectCatalog::FORMS),['stock']);
Route::prefix('erp')->group(function() use($erpMenus){
    Route::get('{key}',[Registers::class,'listing'])->whereIn('key',$erpMenus);
    Route::post('{key}',[Registers::class,'save'])->whereIn('key',$erpMenus);
    Route::put('{key}/{id}',[Registers::class,'save'])->whereNumber('id')->whereIn('key',$erpMenus);
    Route::delete('{key}/{id}',[Registers::class,'remove'])->whereNumber('id')->whereIn('key',$erpMenus);
});

