<?php

namespace App\Modules\HRIS\Shift;

use App\Modules\HRIS\Offices\OfficeSchedule;
use App\Shared\EmployeeRecords;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ShiftController
{
    public function index(Request $r)
    {
        $this->refreshDefaults($r);
        return EmployeeRecords::visible('shifts',$r)->orderByDesc('work_date')->orderBy('employee_name')->get();
    }

    /**
     * Keeps office-default shifts for the coming week in step with each employee's master.
     * The week is checked in a handful of queries; employees whose roster changes are then locked together and
     * rewritten in one transaction. A query per employee per day made this page time out on a remote database.
     */
    private function refreshDefaults(Request $r): void
    {
        $today=CarbonImmutable::today(config('hris.timezone'));
        $scope=DB::table('employees')->where(function($q) use($today){
            $q->whereNotNull('shift_template_id')->orWhereIn('id',DB::table('shifts')->select('employee_id')
                ->where('office_default',true)->whereBetween('work_date',[$today->toDateString(),$today->addDays(6)->toDateString()]));
        });
        \App\Core\Authorization\Scope::apply($scope,'id',$r,'shifts',$r->boolean('mine'));
        $stale=$this->syncDefaults($scope->get(),$today,false);
        // Re-read under row locks (ordered, so concurrent requests cannot deadlock or generate a day twice).
        if($stale) DB::transaction(fn()=>$this->syncDefaults(
            DB::table('employees')->whereIn('id',$stale)->orderBy('id')->lockForUpdate()->get(),$today,true),3);
    }

    /** Checks the coming week of $employees and, when $write is set, applies the changes. Returns ids that needed any. */
    private function syncDefaults(Collection $employees,CarbonImmutable $today,bool $write): array
    {
        if($employees->isEmpty()) return [];
        $range=[$today->subDay()->toDateString(),$today->addDays(6)->toDateString()];
        $templates=DB::table('shift_templates')->whereIn('id',$employees->pluck('shift_template_id')->filter()->unique()->values())->get()->keyBy('id');
        $shifts=DB::table('shifts')->whereIn('employee_id',$employees->pluck('id'))->whereBetween('work_date',$range)->get()->groupBy('employee_id');
        $defaults=fn()=>DB::table('shifts')->select('id')->where('office_default',true)->whereBetween('work_date',$range);
        $pinned=DB::table('punches')->whereIn('shift_id',$defaults())->distinct()->pluck('shift_id')
            ->merge(DB::table('corrections')->whereIn('shift_id',$defaults())->distinct()->pluck('shift_id'))->flip();
        $holidays=\App\Modules\HRIS\Holidays\Holidays::forEmployees($employees,$today->toDateString(),$range[1]);
        $stale=[];
        foreach($employees as $employee){
            $template=$templates->get($employee->shift_template_id);
            $byDate=$shifts->get($employee->id,collect())->keyBy('work_date');
            for($i=0;$i<7;$i++){
                $day=$today->addDays($i);
                $date=$day->toDateString();
                $existing=$byDate->get($date);
                $change=OfficeSchedule::defaultShiftChange($employee,$template,$day,$existing,
                    $existing && $pinned->has($existing->id),fn()=>$byDate->get($day->subDay()->toDateString()),isset($holidays[$employee->id][$date]));
                if(!$change) continue;
                $stale[]=$employee->id;
                if(!$write) break;
                // The next day's check depends on this day's result, so keep the in-memory roster current.
                $now=OfficeSchedule::applyDefaultShiftChange($change,$employee,$template,$date,$existing);
                $now ? $byDate->put($date,$now) : $byDate->forget($date);
            }
        }
        return array_values(array_unique($stale));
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
