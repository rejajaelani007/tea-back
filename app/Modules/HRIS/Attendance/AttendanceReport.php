<?php

namespace App\Modules\HRIS\Attendance;

use App\Modules\HRIS\Shift\ShiftTime;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AttendanceReport
{
    // Captured evidence stays immutable. Effective times belong to the attendance report.
    public function rows(Request $request)
    {
        $rows=app(AttendanceController::class)->index($request)->keyBy(fn($row)=>$row->shift_id.':'.$row->kind);
        foreach($rows as $row){
            $row->effective_at=$row->captured_at;
            $row->source='Selfie';
            $row->photo_id=$row->id;
        }
        $corrections=DB::table('corrections as c')->join('shifts as s','s.id','=','c.shift_id')
            ->join('employees as e','e.id','=','s.employee_id')->where('c.status','Disetujui')
            ->select('c.id','c.shift_id','c.kind','c.requested_at','s.employee_id','s.work_date','s.start_time','s.end_time','e.name as employee_name')
            ->orderBy('c.id');
        \App\Core\Authorization\Scope::apply($corrections,'s.employee_id',$request,'attendance',$request->boolean('mine'));
        foreach($corrections->get() as $correction){
            $key=$correction->shift_id.':'.$correction->kind;
            $row=$rows->get($key) ?? (object)['id'=>-$correction->id,'shift_id'=>$correction->shift_id,'kind'=>$correction->kind,
                'employee_id'=>$correction->employee_id,'employee_name'=>$correction->employee_name,'captured_at'=>null,
                'photo_id'=>null,'office_name'=>null,'latitude'=>null,'longitude'=>null,'late_minutes'=>0,'overtime_minutes'=>0];
            $time=CarbonImmutable::parse($correction->requested_at,'UTC');
            [$start,$end]=ShiftTime::bounds($correction);
            $row->effective_at=$time->toISOString();
            $row->source='Koreksi #'.$correction->id;
            if($row->kind==='in') $row->late_minutes=max(0,(int)$start->diffInMinutes($time,false));
            else $row->overtime_minutes=max(0,(int)$end->diffInMinutes($time,false));
            $rows->put($key,$row);
        }
        return $rows->sortByDesc('effective_at')->values();
    }
}

