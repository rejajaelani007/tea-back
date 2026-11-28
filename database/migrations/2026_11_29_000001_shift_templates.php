<?php

use App\Core\Authorization\Catalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('shift_templates', function (Blueprint $t) {
            $t->id();
            $t->string('name')->unique();
            $t->string('start_time',5);
            $t->string('end_time',5);
            $t->string('work_days',20);
            $t->unsignedInteger('radius_m');
            $t->unsignedInteger('clock_in_early')->nullable();
            $t->unsignedInteger('clock_out_late')->nullable();
        });
        Schema::table('employees',fn(Blueprint $t)=>$t->foreignId('shift_template_id')->nullable()->constrained('shift_templates'));
        Schema::table('shifts',function(Blueprint $t){
            $t->foreignId('shift_template_id')->nullable()->constrained('shift_templates');
            $t->unsignedInteger('radius_m')->default(100);
            $t->unsignedInteger('clock_in_early')->nullable();
            $t->unsignedInteger('clock_out_late')->nullable();
        });
        foreach(DB::table('offices')->get() as $office){
            $employees=DB::table('employees')->where('office_id',$office->id);
            $policy=['radius_m'=>$office->radius_m,'clock_in_early'=>$office->clock_in_early,'clock_out_late'=>$office->clock_out_late];
            DB::table('shifts')->whereIn('employee_id',(clone $employees)->select('id'))->update($policy);
            if($office->start_time && $office->end_time && $office->work_days){
                $id=DB::table('shift_templates')->insertGetId($policy+['name'=>'Jam kantor · '.$office->code,
                    'start_time'=>$office->start_time,'end_time'=>$office->end_time,'work_days'=>$office->work_days]);
                $employees->update(['shift_template_id'=>$id]);
            }
        }
        $menu=DB::table('menus')->insertGetId(['code'=>'shift-templates','section'=>'HRIS','group_name'=>'Kehadiran','name'=>'Master shift & jadwal kerja','sort_order'=>31]);
        $source=DB::table('menus')->where('code','shifts')->value('id');
        foreach(Catalog::ACTIONS as $action){
            $id=DB::table('permissions')->insertGetId(['menu_id'=>$menu,'action'=>$action]);
            foreach(DB::table('role_permissions as rp')->join('permissions as p','rp.permission_id','=','p.id')
                ->join('role_menu_access as a','a.role_id','=','rp.role_id')->where(['p.menu_id'=>$source,'p.action'=>$action,'a.menu_id'=>$source,'a.all_records'=>true])->pluck('rp.role_id') as $role){
                DB::table('role_menu_access')->insertOrIgnore(['menu_id'=>$menu,'role_id'=>$role,'all_records'=>true]);
                DB::table('role_permissions')->insert(['permission_id'=>$id,'role_id'=>$role]);
            }
        }
    }
    public function down(): void
    {
        DB::table('menus')->where('code','shift-templates')->delete();
        Schema::table('employees',fn(Blueprint $t)=>$t->dropConstrainedForeignId('shift_template_id'));
        Schema::table('shifts',function(Blueprint $t){$t->dropConstrainedForeignId('shift_template_id'); $t->dropColumn(['radius_m','clock_in_early','clock_out_late']);});
        Schema::dropIfExists('shift_templates');
    }
};
