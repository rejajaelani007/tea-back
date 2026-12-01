<?php

namespace App\Modules\HRIS\Offices;

use App\Modules\HRIS\Shift\ShiftTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class OfficeSchedule
{
    public static function forEmployee(?object $employee): ?object
    {
        return $employee && $employee->office_id ? DB::table('offices')->find($employee->office_id) : null;
    }

    public static function present(?object $office, ?object $policy=null): ?array
    {
        if(!$office) return null;
        return ['id'=>$office->id,'code'=>$office->code,'name'=>$office->name,'address'=>$office->address,
            'latitude'=>(float)$office->latitude,'longitude'=>(float)$office->longitude,'active'=>(bool)$office->active,
            'radius_m'=>$policy->radius_m ?? 100,'start_time'=>$policy->start_time ?? null,'end_time'=>$policy->end_time ?? null,
            'work_days'=>isset($policy->work_days)?array_map('intval',explode(',',$policy->work_days)):[],
            'clock_in_early'=>$policy->clock_in_early ?? null,'clock_out_late'=>$policy->clock_out_late ?? null];
    }

    public static function ensureDefaultShift(object $employee,?object $template,CarbonImmutable $local): void
    {
        $date=$local->toDateString();
        $existing=DB::table('shifts')->where(['employee_id'=>$employee->id,'work_date'=>$date])->first();
        $pinned=$existing && $existing->office_default && (DB::table('punches')->where('shift_id',$existing->id)->exists()
            || DB::table('corrections')->where('shift_id',$existing->id)->exists());
        $change=self::defaultShiftChange($employee,$template,$local,$existing,$pinned,
            fn()=>DB::table('shifts')->where(['employee_id'=>$employee->id,'work_date'=>$local->subDay()->toDateString()])->first(),
            (bool)\App\Modules\HRIS\Holidays\Holidays::on($employee,$date));
        self::applyDefaultShiftChange($change,$employee,$template,$date,$existing);
    }

    /** Carries out a defaultShiftChange() result and returns the day's shift as it now stands. */
    public static function applyDefaultShiftChange(?string $change,object $employee,?object $template,string $date,?object $existing): ?object
    {
        if(!$change) return $existing;
        if($change==='delete'){
            DB::table('shifts')->where('id',$existing->id)->delete();
            return null;
        }
        $times=\App\Modules\HRIS\Shift\ShiftTemplates::snapshot($template);
        if($change==='update'){
            DB::table('shifts')->where('id',$existing->id)->update($times);
            return (object)($times+(array)$existing);
        }
        $row=['employee_id'=>$employee->id,'work_date'=>$date,'office_default'=>true]+$times;
        DB::table('shifts')->insertOrIgnore($row);
        return (object)$row;
    }

    /**
     * What ensureDefaultShift() has to do on $local: null (nothing), 'delete', 'update' or 'insert'.
     * Pure decision over rows the caller already has, so a whole roster can be checked without a query per day.
     * $previous lazily returns the shift of the day before, needed only when the master applies.
     */
    public static function defaultShiftChange(object $employee,?object $template,CarbonImmutable $local,?object $existing,bool $pinned,callable $previous,bool $holiday=false): ?string
    {
        $date=$local->toDateString();
        // Punches and correction requests pin a shift to the hours they were made against.
        if($existing && (!$existing->office_default || $pinned)) return null;
        // A company holiday (cuti bersama / libur nasional) has no routine shift, so nothing is expected to be clocked.
        $applies=$template && !$holiday
            && in_array($local->isoWeekday(),array_map('intval',explode(',',$template->work_days)),true)
            && $employee->contract_start<=$date && (!$employee->contract_end || $employee->contract_end>=$date);
        if($applies){
            [$start]=ShiftTime::bounds((object)['work_date'=>$date,'start_time'=>$template->start_time,'end_time'=>$template->end_time]);
            $before=$previous();
            if($before && ShiftTime::bounds($before)[1]>$start) $applies=false;
        }
        if(!$applies) return $existing ? 'delete' : null;
        if(!$existing) return 'insert';
        foreach(\App\Modules\HRIS\Shift\ShiftTemplates::snapshot($template) as $field=>$value){
            if($existing->$field!==$value) return 'update';
        }
        return null;
    }

    /** Reason the next punch is unavailable at $local, or null when the window is open. */
    public static function closedReason(object $shift,string $kind,CarbonImmutable $local): ?string
    {
        [$start,$end]=ShiftTime::bounds($shift);
        if($kind==='in' && $shift->clock_in_early!==null){
            $opens=$start->subMinutes((int)$shift->clock_in_early);
            if($local<$opens) return 'Presensi masuk dibuka pukul '.$opens->format('H:i').'.';
            if($local>$end) return 'Waktu presensi masuk sudah berakhir pada '.$end->format('H:i').'. Ajukan koreksi presensi.';
        }
        if($kind==='out' && $shift->clock_out_late!==null){
            $closes=$end->addMinutes((int)$shift->clock_out_late);
            if($local>$closes) return 'Batas presensi pulang pukul '.$closes->format('H:i').' sudah lewat. Ajukan koreksi presensi.';
        }
        return null;
    }

    /** How long an overnight shift from yesterday stays open for Clock Out. */
    public static function overnightGraceMinutes(object $shift): int
    {
        return $shift->clock_out_late!==null ? (int)$shift->clock_out_late : 360;
    }
}
