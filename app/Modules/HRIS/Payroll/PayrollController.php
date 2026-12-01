<?php

namespace App\Modules\HRIS\Payroll;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Shared\EmployeeRecords;

class PayrollController
{
    public function index(Request $r)
    {
        // The caller's own slips stay masked until the payslip password is entered (PayslipLocks).
        return PayslipLocks::mask($r,EmployeeRecords::visible('payslips',$r)->orderByDesc('period')->get());
    }

    public function store(Request $r)
    {
        $amount = 'required|integer|min:0|max:99999999999';
        $data = $r->validate(['employee_id'=>'required|integer|exists:employees,id','period'=>'required|date_format:Y-m',
            'base_pay'=>$amount,'allowance'=>$amount,'deduction'=>$amount]);
        EmployeeRecords::authorizeEmployee($r,'payroll',$data['employee_id']);
        $data['net_pay'] = $data['base_pay'] + $data['allowance'] - $data['deduction'];
        abort_if($data['net_pay'] < 0,422,'Potongan melebihi penghasilan.');
        DB::table('pay_periods')->insertOrIgnore(['period'=>$data['period'],'description'=>'Periode penggajian']);
        $created = DB::table('payslips')->insertOrIgnore($data);
        abort_unless($created,409,'Slip sudah diterbitkan untuk periode ini.');
        return DB::table('payslips')->where('employee_id',$data['employee_id'])->where('period',$data['period'])->first();
    }
}
