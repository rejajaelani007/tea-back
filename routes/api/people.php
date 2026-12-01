<?php

use App\Core\Approval\Delegations;
use App\Core\Approval\Process;
use App\Core\Authorization\Administration;
use App\Core\Authorization\Overrides;
use App\Core\Notifications\Notify;
use App\Modules\HRIS\Organization\Masters;
use App\Modules\HRIS\Organization\OrganizationController;
use App\Modules\HRIS\Reimbursement\Categories;
use App\Modules\HRIS\Reimbursement\Payments;
use App\Modules\HRIS\Reimbursement\Reimbursements;
use Illuminate\Support\Facades\Route;

// Registered before the generic records/system routes so these handlers take precedence.

Route::get('notifications',[Notify::class,'index']);
Route::post('notifications/read',[Notify::class,'read']);
Route::post('notifications/{id}/read',[Notify::class,'read'])->whereNumber('id');

// Visibility of a single request is decided per record (requester, scope, approver, Finance).
Route::get('reimbursements/options',[Reimbursements::class,'options'])->middleware('can.menu:reimbursements,view');
Route::get('reimbursements',[Reimbursements::class,'index']);
Route::post('reimbursements',[Reimbursements::class,'store'])->middleware(['can.menu:reimbursements,create','throttle:30,1']);
Route::get('reimbursements/{id}',[Reimbursements::class,'show'])->whereNumber('id');
Route::put('reimbursements/{id}',[Reimbursements::class,'update'])->whereNumber('id')->middleware('can.menu:reimbursements,edit');
Route::delete('reimbursements/{id}',[Reimbursements::class,'destroy'])->whereNumber('id');
Route::post('reimbursements/{id}/attachments',[Reimbursements::class,'attach'])->whereNumber('id')->middleware(['can.menu:reimbursements,create','throttle:60,1']);
Route::delete('reimbursements/{id}/attachments/{attachment}',[Reimbursements::class,'detach'])->whereNumber(['id','attachment'])->middleware('can.menu:reimbursements,create');
Route::get('reimbursements/{id}/attachments/{attachment}',[Reimbursements::class,'file'])->whereNumber(['id','attachment']);
Route::post('reimbursements/{id}/submit',[Reimbursements::class,'submit'])->whereNumber('id')->middleware('throttle:30,1');
Route::post('reimbursements/{id}/cancel',[Reimbursements::class,'cancel'])->whereNumber('id')->middleware('can.menu:reimbursements,view');
Route::put('reimbursements/{id}/decision',[Reimbursements::class,'decide'])->whereNumber('id')->middleware('can.menu:reimbursements,view');
Route::post('reimbursements/{id}/payment/start',[Payments::class,'start'])->whereNumber('id');
Route::post('reimbursements/{id}/payment/complete',[Payments::class,'complete'])->whereNumber('id');
Route::get('reimbursements/{id}/payment/proof',[Payments::class,'proof'])->whereNumber('id');

Route::get('records/reimbursement-categories',[Categories::class,'index']);
Route::post('records/reimbursement-categories',[Categories::class,'save']);
Route::put('records/reimbursement-categories/{id}',[Categories::class,'save'])->whereNumber('id');
Route::delete('records/reimbursement-categories/{id}',[Categories::class,'remove'])->whereNumber('id');

Route::get('organization/tree',[OrganizationController::class,'tree']);
Route::get('organization/search',[OrganizationController::class,'search']);
Route::get('organization/mapping',[OrganizationController::class,'mapping']);
Route::get('organization/nodes/{id}',[OrganizationController::class,'show'])->whereNumber('id');
Route::put('organization/employees/{id}',[OrganizationController::class,'place'])->whereNumber('id');
// Literal URIs: a second records/{key} route would replace the generic one instead of preceding it.
foreach(['departments','positions','org-levels'] as $key){
    Route::get("records/$key",fn(\Illuminate\Http\Request $r)=>app(Masters::class)->index($r,$key));
    Route::post("records/$key",fn(\Illuminate\Http\Request $r)=>app(Masters::class)->save($r,$key));
    Route::put("records/$key/{id}",fn(\Illuminate\Http\Request $r,int $id)=>app(Masters::class)->save($r,$key,$id))->whereNumber('id');
    Route::delete("records/$key/{id}",fn(\Illuminate\Http\Request $r,int $id)=>app(Masters::class)->remove($r,$key,$id))->whereNumber('id');
}

Route::get('records/delegations',[Delegations::class,'index']);
Route::post('records/delegations',[Delegations::class,'save']);
Route::put('records/delegations/{id}',[Delegations::class,'save'])->whereNumber('id');
Route::delete('records/delegations/{id}',[Delegations::class,'remove'])->whereNumber('id');

Route::get('system/access-overrides',[Overrides::class,'index']);
Route::post('system/access-overrides',[Overrides::class,'save']);
Route::put('system/access-overrides/{id}',[Overrides::class,'save'])->whereNumber('id');
Route::delete('system/access-overrides/{id}',[Overrides::class,'remove'])->whereNumber('id');
Route::get('system/effective-access/{account}',[Overrides::class,'effective'])->whereNumber('account');
Route::get('system/workflows/simulate',[Administration::class,'simulate']);
Route::post('approval/{txId}/reassign',[Process::class,'reassign'])->whereNumber('txId');

// Leave and permit requests: attachments, withdrawal, permit categories, company holidays and the schedule calendar.
Route::post('leave/{id}/cancel',[\App\Modules\HRIS\Leave\LeaveController::class,'cancel'])->whereNumber('id')->middleware('can.menu:leave,view');
Route::get('leave/{id}/attachments/{attachment}',[\App\Modules\HRIS\Leave\LeaveController::class,'file'])->whereNumber(['id','attachment']);
Route::get('records/permit-categories',[\App\Modules\HRIS\Leave\PermitCategories::class,'index']);
Route::post('records/permit-categories',[\App\Modules\HRIS\Leave\PermitCategories::class,'save']);
Route::put('records/permit-categories/{id}',[\App\Modules\HRIS\Leave\PermitCategories::class,'save'])->whereNumber('id');
Route::delete('records/permit-categories/{id}',[\App\Modules\HRIS\Leave\PermitCategories::class,'remove'])->whereNumber('id');
Route::get('records/holidays',[\App\Modules\HRIS\Holidays\Holidays::class,'index']);
Route::post('records/holidays',[\App\Modules\HRIS\Holidays\Holidays::class,'save']);
Route::put('records/holidays/{id}',[\App\Modules\HRIS\Holidays\Holidays::class,'save'])->whereNumber('id');
Route::delete('records/holidays/{id}',[\App\Modules\HRIS\Holidays\Holidays::class,'remove'])->whereNumber('id');
Route::get('schedule/calendar',[\App\Modules\HRIS\Holidays\Holidays::class,'calendar']);

// Own profile: contact details, photo and password.
Route::put('me/profile',[\App\Core\Authentication\Profile::class,'update']);
Route::put('me/password',[\App\Core\Authentication\Profile::class,'password'])->middleware('throttle:10,1');
Route::post('me/photo',[\App\Core\Authentication\Profile::class,'upload'])->middleware('throttle:20,1');
Route::delete('me/photo',[\App\Core\Authentication\Profile::class,'removePhoto']);
Route::get('employees/{id}/photo',[\App\Core\Authentication\Profile::class,'photo'])->whereNumber('id');

// Payslip password. Self-service for the signed-in employee; records/payslip-locks for supervisors and HR.
Route::get('payroll/lock',[\App\Modules\HRIS\Payroll\PayslipLocks::class,'status']);
Route::put('payroll/lock',[\App\Modules\HRIS\Payroll\PayslipLocks::class,'change'])->middleware('throttle:10,1');
Route::post('payroll/lock/unlock',[\App\Modules\HRIS\Payroll\PayslipLocks::class,'unlock'])->middleware('throttle:10,1');
Route::post('payroll/lock/relock',[\App\Modules\HRIS\Payroll\PayslipLocks::class,'relock']);
Route::post('payroll/lock/reset',[\App\Modules\HRIS\Payroll\PayslipLocks::class,'requestReset'])->middleware('throttle:5,1');
Route::get('records/payslip-locks',[\App\Modules\HRIS\Payroll\PayslipLocks::class,'index']);
Route::put('records/payslip-locks/{id}',[\App\Modules\HRIS\Payroll\PayslipLocks::class,'assign'])->whereNumber('id');
Route::delete('records/payslip-locks/{id}',[\App\Modules\HRIS\Payroll\PayslipLocks::class,'clear'])->whereNumber('id');

// Leave balances. Literal URIs take precedence over the generic records/{key} routes.
Route::get('leave/balances',[\App\Modules\HRIS\Leave\LeaveController::class,'balances'])->middleware('can.menu:leave,view');
Route::get('leave/preview',[\App\Modules\HRIS\Leave\LeaveController::class,'preview'])->middleware('can.menu:leave,view');
Route::get('records/leave-types',[\App\Modules\HRIS\Leave\LeaveTypes::class,'index']);
Route::post('records/leave-types',[\App\Modules\HRIS\Leave\LeaveTypes::class,'save']);
Route::put('records/leave-types/{id}',[\App\Modules\HRIS\Leave\LeaveTypes::class,'save'])->whereNumber('id');
Route::delete('records/leave-types/{id}',[\App\Modules\HRIS\Leave\LeaveTypes::class,'remove'])->whereNumber('id');
Route::get('records/balances',[\App\Modules\HRIS\Leave\BalanceAdmin::class,'index']);
Route::post('records/balances',[\App\Modules\HRIS\Leave\BalanceAdmin::class,'save']);
Route::post('records/balances/generate',[\App\Modules\HRIS\Leave\BalanceAdmin::class,'generate']);
Route::get('records/balances/{id}',[\App\Modules\HRIS\Leave\BalanceAdmin::class,'show'])->whereNumber('id');
Route::post('records/balances/{id}/adjust',[\App\Modules\HRIS\Leave\BalanceAdmin::class,'adjust'])->whereNumber('id');
Route::delete('records/balances/{id}',[\App\Modules\HRIS\Leave\BalanceAdmin::class,'remove'])->whereNumber('id');
