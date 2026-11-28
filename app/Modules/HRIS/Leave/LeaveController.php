<?php

namespace App\Modules\HRIS\Leave;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Shared\EmployeeRecords;

class LeaveController
{
    public function index(Request $r)
    {
        return EmployeeRecords::visible('leave_requests',$r)->orderByDesc('leave_requests.id')->get();
    }

    public function store(Request $r)
    {
        $data = $r->validate(['type'=>'required|string|exists:leave_types,name','start_date'=>'required|date_format:Y-m-d',
            'end_date'=>'required|date_format:Y-m-d|after_or_equal:start_date','reason'=>'required|string|max:500']);
        return DB::transaction(function () use ($r,$data) {
            $employee = DB::table('employees')->where('id',$r->user()->employee_id)->lockForUpdate()->first();
            abort_unless($employee,422,'Hubungkan akun dengan karyawan terlebih dahulu.');
            $overlaps = DB::table('leave_requests')->where('employee_id',$employee->id)->where('status','!=','Ditolak')
                ->where('start_date','<=',$data['end_date'])->where('end_date','>=',$data['start_date'])->exists();
            abort_if($overlaps,409,'Sudah ada pengajuan pada periode tersebut.');
            $id = DB::table('leave_requests')->insertGetId($data+['employee_id'=>$employee->id,'approver_id'=>$employee->manager_id]);
            \App\Core\Approval\Process::begin('leave',$id,$r->user());
            return DB::table('leave_requests')->find($id);
        });
    }

    public function decide(Request $r, int $id)
    {
        $data = $r->validate(['status'=>'required|in:Disetujui,Ditolak']);
        $tx=DB::table('approval_transactions')->where(['type'=>'leave','record_id'=>$id])->value('id');
        abort_unless($tx,404);
        \App\Core\Approval\Process::decide($r,$tx);
        return DB::table('leave_requests')->find($id);
    }
}
