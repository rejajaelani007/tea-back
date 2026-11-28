<?php

namespace App\Core\Authorization;

use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Data scope of a menu for the current account.
 * own = the account's employee, team = own plus direct reports, department = employees of the same
 * department, all = every employee. Filters run inside SQL so pagination and counts stay correct.
 */
class Scope
{
    public static function of(Request $r,string $menu): string
    {
        if ($r->user()->is_root ?? false) return 'all';
        return $r->attributes->get('menus')[$menu]['scope'] ?? 'own';
    }

    /** Restricts $column (an employee id column) to the scope. $mine forces the account's own records. */
    public static function apply(Builder $query,string $column,Request $r,string $menu,bool $mine=false): Builder
    {
        $scope=$mine ? 'own' : self::of($r,$menu);
        if ($scope==='all') return $query;
        $me=$r->user()->employee_id;
        if (!$me) return $query->whereRaw('1 = 0');
        return match($scope){
            'team'=>$query->where(fn($q)=>$q->where($column,$me)->orWhereIn($column,DB::table('employees')->select('id')->where('manager_id',$me))),
            'department'=>self::department($query,$column,$me),
            default=>$query->where($column,$me),
        };
    }

    private static function department(Builder $query,string $column,int $me): Builder
    {
        $department=DB::table('employees')->where('id',$me)->value('department_id');
        if (!$department) return $query->where($column,$me);
        return $query->where(fn($q)=>$q->where($column,$me)->orWhereIn($column,DB::table('employees')->select('id')->where('department_id',$department)));
    }

    public static function allows(Request $r,string $menu,?int $employeeId): bool
    {
        if (!$employeeId) return false;
        return self::apply(DB::table('employees')->where('id',$employeeId),'id',$r,$menu)->exists();
    }
}
