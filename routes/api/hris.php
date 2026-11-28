<?php

use App\Modules\HRIS\Attendance\AttendanceController;
use App\Modules\HRIS\Employees\EmployeeController;
use App\Modules\HRIS\Leave\LeaveController;
use App\Modules\HRIS\Payroll\PayrollController;
use App\Modules\HRIS\Performance\PerformanceController;
use App\Modules\HRIS\Recruitment\RecruitmentController;
use App\Modules\HRIS\Shift\ShiftController;
use Illuminate\Support\Facades\Route;

$controllers=['attendance'=>AttendanceController::class,'shifts'=>ShiftController::class,'leave'=>LeaveController::class,
    'payroll'=>PayrollController::class,'performance'=>PerformanceController::class,'recruitment'=>RecruitmentController::class,'employees'=>EmployeeController::class];
foreach($controllers as $key=>$controller){
    Route::get($key,[$controller,'index'])->middleware("can.menu:$key,view");
    $create=Route::post($key,[$controller,$key==='employees'?'save':'store'])->middleware("can.menu:$key,".(in_array($key,['shifts','performance'])?'view':'create'));
    if(in_array($key,['shifts','performance'])) Route::put("$key/{id}",[$controller,'store'])->whereNumber('id')->middleware("can.menu:$key,edit");
    if($key==='attendance') $create->middleware('throttle:30,1');
}
Route::get('attendance/context',[AttendanceController::class,'context'])->middleware('can.menu:attendance,view');
Route::get('attendance/{id}/photo',[AttendanceController::class,'photo'])->whereNumber('id')->middleware('can.menu:attendance,view');
Route::put('employees/{id}',[EmployeeController::class,'save'])->whereNumber('id')->middleware('can.menu:employees,edit');
Route::delete('employees/{id}',[EmployeeController::class,'remove'])->whereNumber('id')->middleware('can.menu:employees,delete');
Route::patch('leave/{id}',[LeaveController::class,'decide'])->whereNumber('id')->middleware('can.menu:leave,view');
Route::patch('recruitment/{id}',[RecruitmentController::class,'advance'])->whereNumber('id')->middleware('can.menu:recruitment,edit');

require __DIR__.'/people.php';
require __DIR__.'/enterprise.php';
