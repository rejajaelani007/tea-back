<?php

namespace App\Modules\HRIS\Organization;

use Illuminate\Support\Facades\DB;

/** Assigns department, position, manager and office, keeping the effective-dated placement history. */
class Placement
{
    /** Rejects self-reporting and cycles, including moving an employee below someone in their own branch. */
    public static function guardManager(int $employee,?int $manager): void
    {
        abort_if($manager && $manager==$employee,422,'Karyawan tidak dapat menjadi atasan dirinya sendiri.');
        $seen=[$employee=>true]; $next=$manager;
        while($next){
            abort_if(isset($seen[$next]),422,'Hubungan atasan membentuk siklus. Atasan baru berada di bawah karyawan ini.');
            $seen[$next]=true;
            $next=DB::table('employees')->where('id',$next)->lockForUpdate()->value('manager_id');
        }
    }

    /** Writes the new placement when anything changed. Legacy text columns follow the masters. */
    public static function apply(object $employee,array $values,?int $actor,string $source,?string $from=null,?string $notes=null): void
    {
        $changed=false;
        foreach($values as $field=>$value) if((string)($employee->$field ?? '')!==(string)($value ?? '')) $changed=true;
        $text=[];
        if(array_key_exists('department_id',$values) && $values['department_id']) $text['department']=DB::table('departments')->where('id',$values['department_id'])->value('name');
        if(array_key_exists('position_id',$values) && $values['position_id']) $text['position']=DB::table('positions')->where('id',$values['position_id'])->value('name');
        DB::table('employees')->where('id',$employee->id)->update($values+$text);
        if(!$changed) return;
        $from ??= now(config('hris.timezone'))->toDateString();
        $previous=DB::table('employee_placements')->where('employee_id',$employee->id)->whereNull('effective_to')->orderByDesc('effective_from')->orderByDesc('id')->first();
        if($previous){
            abort_if($from<$previous->effective_from,422,'Tanggal efektif tidak boleh sebelum penempatan sebelumnya ('.$previous->effective_from.').');
            DB::table('employee_placements')->where('id',$previous->id)->update(['effective_to'=>$from]);
        }
        $current=DB::table('employees')->find($employee->id);
        DB::table('employee_placements')->insert(['employee_id'=>$employee->id,'department_id'=>$current->department_id,'position_id'=>$current->position_id,
            'manager_id'=>$current->manager_id,'office_id'=>$current->office_id,'effective_from'=>$from,'legacy_department'=>$current->department,
            'legacy_position'=>$current->position,'source'=>$source,'notes'=>$notes,'actor_id'=>$actor,'created_at'=>now()]);
    }
}
