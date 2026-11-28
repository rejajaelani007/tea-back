<?php

use App\Core\Authorization\Catalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Offices become attendance points. The office from config/hris.php seeds the first record.
return new class extends Migration {
    public function up(): void
    {
        Schema::create('offices',function(Blueprint $t){
            $t->id(); $t->string('code')->unique(); $t->string('name'); $t->string('address')->nullable();
            $t->double('latitude'); $t->double('longitude'); $t->unsignedInteger('radius_m');
            // Default working hours. Employees without a roster entry follow them on work days.
            $t->string('start_time',5)->nullable(); $t->string('end_time',5)->nullable(); $t->string('work_days',20)->nullable();
            // Attendance windows in minutes. Null keeps the window open.
            $t->unsignedInteger('clock_in_early')->nullable(); $t->unsignedInteger('clock_out_late')->nullable();
            $t->boolean('active')->default(true);
        });
        $office=config('hris.office');
        $id=DB::table('offices')->insertGetId(['code'=>'KTR-001','name'=>$office['name'],'latitude'=>$office['latitude'],
            'longitude'=>$office['longitude'],'radius_m'=>max(1,(int)round($office['radius_m']))]);
        Schema::table('employees',fn(Blueprint $t)=>$t->foreignId('office_id')->nullable()->constrained('offices'));
        Schema::table('punches',fn(Blueprint $t)=>$t->foreignId('office_id')->nullable()->constrained('offices'));
        // Marks shifts generated from office hours. They follow later changes until a punch or an HR edit fixes them.
        Schema::table('shifts',fn(Blueprint $t)=>$t->boolean('office_default')->default(false));
        DB::table('employees')->update(['office_id'=>$id]);
        // Earlier punches were validated against this office.
        DB::table('punches')->update(['office_id'=>$id]);

        DB::transaction(function(){
            $shifts=DB::table('menus')->where('code','shifts')->first();
            $menu=DB::table('menus')->insertGetId(['code'=>'offices','section'=>'HRIS','group_name'=>'Kehadiran','name'=>'Kantor & lokasi presensi',
                'sort_order'=>DB::table('menus')->where('group_name','Kehadiran')->max('sort_order') ?? 0]);
            foreach(Catalog::ACTIONS as $action) DB::table('permissions')->insert(['menu_id'=>$menu,'action'=>$action]);
            // Roles that manage every employee's schedule also manage offices, with the same actions.
            foreach(DB::table('role_menu_access')->where(['menu_id'=>$shifts->id,'all_records'=>true])->pluck('role_id') as $role){
                DB::table('role_menu_access')->insert(['role_id'=>$role,'menu_id'=>$menu,'all_records'=>true]);
                $actions=DB::table('role_permissions as rp')->join('permissions as p','p.id','=','rp.permission_id')
                    ->where(['rp.role_id'=>$role,'p.menu_id'=>$shifts->id])->pluck('p.action');
                foreach(DB::table('permissions')->where('menu_id',$menu)->whereIn('action',$actions)->pluck('id') as $pid)
                    DB::table('role_permissions')->insert(['role_id'=>$role,'permission_id'=>$pid]);
            }
        });
    }

    public function down(): void
    {
        DB::table('menus')->where('code','offices')->delete();
        Schema::table('shifts',fn(Blueprint $t)=>$t->dropColumn('office_default'));
        Schema::table('punches',function(Blueprint $t){ $t->dropForeign(['office_id']); $t->dropColumn('office_id'); });
        Schema::table('employees',function(Blueprint $t){ $t->dropForeign(['office_id']); $t->dropColumn('office_id'); });
        Schema::dropIfExists('offices');
    }
};
