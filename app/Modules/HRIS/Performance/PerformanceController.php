<?php

namespace App\Modules\HRIS\Performance;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Shared\EmployeeRecords;

class PerformanceController
{
    public function index(Request $r)
    {
        return EmployeeRecords::visible('evaluations',$r)->orderByDesc('period')->get();
    }

    public function store(Request $r,?int $id=null)
    {
        $data = $r->validate(['employee_id'=>'required|integer|exists:employees,id','period'=>'required|date_format:Y-m',
            'indicator'=>'required|string|max:120','target'=>'required|numeric|gt:0|max:9999999999',
            'actual'=>'required|numeric|min:0|max:9999999999','unit'=>'required|string|max:30','feedback'=>'required|string|max:500']);
        $key = ['employee_id'=>$data['employee_id'],'period'=>$data['period'],'indicator'=>$data['indicator']];
        EmployeeRecords::authorizeEmployee($r,'performance',$data['employee_id']);
        DB::table('employees')->where('id',$data['employee_id'])->lockForUpdate()->first();
        $existing=DB::table('evaluations')->where($key)->first();
        \App\Core\Authorization\Access::check($r,'performance',$existing?'edit':'create');
        abort_if($id && (!$existing || $existing->id!==$id),422,'Karyawan, periode dan indikator bersifat tetap.');
        DB::table('evaluations')->upsert([$data],array_keys($key),['target','actual','unit','feedback']);
        return DB::table('evaluations')->where($key)->first();
    }
}
