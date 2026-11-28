<?php

namespace App\Shared;

use App\Core\Authorization\Scope;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class EmployeeRecords
{
    public static function authorizeEmployee(Request $request,string $menu,?int $employeeId): void
    {
        abort_unless(Scope::allows($request,$menu,$employeeId),403,'Karyawan berada di luar cakupan akses.');
    }

    public static function visible(string $table, Request $request): Builder
    {
        $query = DB::table($table)->join('employees','employees.id','=',"$table.employee_id")
            ->select("$table.*",'employees.name as employee_name');
        $menu=['punches'=>'attendance','shifts'=>'shifts','leave_requests'=>'leave','payslips'=>'payroll','evaluations'=>'performance'][$table];
        return Scope::apply($query,"$table.employee_id",$request,$menu,$request->boolean('mine'));
    }
}
