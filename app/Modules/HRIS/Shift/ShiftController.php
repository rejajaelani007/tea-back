<?php

namespace App\Modules\HRIS\Shift;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Shared\EmployeeRecords;

class ShiftController
{
    public function index(Request $r)
    {
        $today=\Carbon\CarbonImmutable::today(config('hris.timezone'));
        $scope=DB::table('employees')->where(function($q) use($today){
            $q->whereNotNull('shift_template_id')->orWhereIn('id',DB::table('shifts')->select('employee_id')
                ->where('office_default',true)->whereBetween('work_date',[$today->toDateString(),$today->addDays(6)->toDateString()]));
        });
        \App\Core\Authorization\Scope::apply($scope,'id',$r,'shifts',$r->boolean('mine'));
        foreach($scope->pluck('id') as $employeeId){
            DB::transaction(function() use($employeeId,$today){
                $employee=DB::table('employees')->where('id',$employeeId)->lockForUpdate()->first();
                if(!$employee) return;
                $template=DB::table('shift_templates')->find($employee->shift_template_id);
                for($i=0;$i<7;$i++) \App\Modules\HRIS\Offices\OfficeSchedule::ensureDefaultShift($employee,$template,$today->addDays($i));
            },3);
        }
        return EmployeeRecords::visible('shifts',$r)->orderByDesc('work_date')->orderBy('employee_name')->get();
    }

    public function store(Request $r,?int $id=null)
    {
        if($r->filled('shift_template_id')){
            $r->validate(['shift_template_id'=>'required|integer|exists:shift_templates,id']);
            $template=DB::table('shift_templates')->find($r->integer('shift_template_id'));
            $r->merge(ShiftTemplates::snapshot($template));
        }
        $data = $r->validate(['employee_id'=>'required|integer|exists:employees,id','work_date'=>'required|date_format:Y-m-d',
            'label'=>'required|string|max:60','start_time'=>'required|date_format:H:i','end_time'=>'required|date_format:H:i|different:start_time']);
        if(isset($template)) $data+=ShiftTemplates::snapshot($template);
        EmployeeRecords::authorizeEmployee($r,'shifts',$data['employee_id']);
        return DB::transaction(function () use ($data,$r,$id) {
            $employee=DB::table('employees')->where('id',$data['employee_id'])->lockForUpdate()->first();
            if(!isset($data['shift_template_id']) && $employee->shift_template_id){
                $policy=DB::table('shift_templates')->find($employee->shift_template_id);
                $data+=array_intersect_key(ShiftTemplates::snapshot($policy),array_flip(['radius_m','clock_in_early','clock_out_late']));
            }
            $shifts = DB::table('shifts')->where('employee_id',$data['employee_id']);
            $existing = (clone $shifts)->where('work_date',$data['work_date'])->first();
            \App\Core\Authorization\Access::check($r,'shifts',$existing?'edit':'create');
            abort_if($id && (!$existing || $existing->id!==$id),422,'Karyawan dan tanggal penugasan bersifat tetap.');
            abort_if($existing && (DB::table('punches')->where('shift_id',$existing->id)->exists() || DB::table('corrections')->where('shift_id',$existing->id)->exists()),409,'Shift sudah memiliki presensi.');
            [$start,$end] = ShiftTime::bounds((object)$data);
            $nearby = $shifts->whereBetween('work_date',[$start->subDay()->toDateString(),$start->addDay()->toDateString()])->get();
            foreach ($nearby as $other) {
                if ($other->work_date === $data['work_date']) continue;
                [$from,$until] = ShiftTime::bounds($other);
                abort_if($start < $until && $from < $end,422,'Jadwal bertabrakan dengan shift lain.');
            }
            $key = ['employee_id'=>$data['employee_id'],'work_date'=>$data['work_date']];
            $data['office_default'] = false;
            DB::table('shifts')->updateOrInsert($key,$data);
            return DB::table('shifts')->where($key)->first();
        });
    }
}
