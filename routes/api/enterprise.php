<?php


use App\Core\Approval\Process;
use App\Core\Authorization\Administration;
use App\Core\Authorization\Catalog;
use App\Core\Authorization\Page;
use App\Core\Authorization\Registers;
use App\Modules\HRIS\Offices\OfficeController;
use Illuminate\Support\Facades\Route;

$adminKeys=array_merge(Catalog::CONTROL,['activity','inbox']);
$registerKeys=array_merge(array_keys(Registers::forms()),['stock','contracts']);
require base_path('erp/routes.php');
Route::get('pages/{key}',[Page::class,'show']);
Route::get('records/shift-templates',[\App\Modules\HRIS\Shift\ShiftTemplates::class,'index']);
Route::post('records/shift-templates',[\App\Modules\HRIS\Shift\ShiftTemplates::class,'save']);
Route::put('records/shift-templates/{id}',[\App\Modules\HRIS\Shift\ShiftTemplates::class,'save'])->whereNumber('id');
Route::delete('records/shift-templates/{id}',[\App\Modules\HRIS\Shift\ShiftTemplates::class,'remove'])->whereNumber('id');
Route::get('records/offices',[OfficeController::class,'index']);
Route::post('records/offices',[OfficeController::class,'save']);
Route::put('records/offices/{id}',[OfficeController::class,'save'])->whereNumber('id');
Route::delete('records/offices/{id}',[OfficeController::class,'remove'])->whereNumber('id');
Route::get('pages/{key}/output/{action}',[Page::class,'output'])->whereIn('action',['export','print']);
Route::put('approval/{txId}',[Process::class,'decide'])->whereNumber('txId')->middleware('can.menu:inbox,view');
foreach(['system'=>[Administration::class,$adminKeys],'records'=>[Registers::class,$registerKeys]] as $prefix=>[$cls,$keys]){
    Route::get("$prefix/{key}",[$cls,$prefix==='system'?'rows':'listing'])->whereIn('key',$keys);
    Route::post("$prefix/{key}",[$cls,'save'])->whereIn('key',$keys);
    Route::put("$prefix/{key}/{id}",[$cls,'save'])->whereNumber('id')->whereIn('key',$keys);
    Route::delete("$prefix/{key}/{id}",[$cls,'remove'])->whereNumber('id')->whereIn('key',$keys);
}

