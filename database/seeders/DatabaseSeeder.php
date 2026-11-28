<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $password = env('HRIS_DEMO_PASSWORD');
        if (!app()->environment(['local','testing']) || !is_string($password) || strlen($password) < 12) {
            throw new \RuntimeException('Gunakan lingkungan local/testing dan isi HRIS_DEMO_PASSWORD minimal 12 karakter.');
        }
        DB::transaction(function () use ($password) {
            $manager = null;
            $office = DB::table('offices')->orderBy('id')->value('id');
            foreach ([['HR-001','Raka Pratama','People','HR Manager','manager'],['HR-002','Nadia Putri','Operasional','Koordinator','employee']] as [$code,$name,$dept,$position,$role]) {
                $id = DB::table('employees')->where('code',$code)->value('id');
                if (!$id) {
                    foreach (['departments'=>$dept,'positions'=>$position] as $table=>$value) DB::table($table)->insertOrIgnore(['name'=>$value]);
                    $id = DB::table('employees')->insertGetId(['code'=>$code,'name'=>$name,'department'=>$dept,'position'=>$position,'contract_type'=>'Tetap','contract_start'=>'2026-01-01','manager_id'=>$manager,'office_id'=>$office,
                        'department_id'=>DB::table('departments')->where('name',$dept)->value('id'),'position_id'=>DB::table('positions')->where('name',$position)->value('id')]);
                    $row = DB::table('employees')->find($id);
                    DB::table('employee_placements')->insert(['employee_id'=>$id,'department_id'=>$row->department_id,'position_id'=>$row->position_id,'manager_id'=>$manager,
                        'office_id'=>$office,'effective_from'=>'2026-01-01','legacy_department'=>$dept,'legacy_position'=>$position,'source'=>'seed','created_at'=>now()]);
                }
                if ($role === 'manager') {
                    $manager = $id;
                }
                DB::table('accounts')->insertOrIgnore(['employee_id'=>$id,'email'=>$role.'@tea.test','role'=>$role,'role_id'=>DB::table('roles')->where('code',$role)->value('id'),'password'=>Hash::make($password)]);
                for ($offset = -1; $offset <= 7; $offset++) {
                    DB::table('shifts')->insertOrIgnore(['employee_id'=>$id,'work_date'=>now(config('hris.timezone'))->addDays($offset)->toDateString(),'label'=>'Pagi','start_time'=>'07:00','end_time'=>'15:00']);
                }
            }
        });
        $this->call(SuperadminSeeder::class);
    }
}
