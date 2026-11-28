<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        DB::transaction(function(){
            $menu=DB::table('menus')->insertGetId(['code'=>'erp-overview','section'=>'ERP','group_name'=>'Dashboard ERP','name'=>'Ringkasan ERP',
                'sort_order'=>DB::table('menus')->where('section','ERP')->min('sort_order')-1]);
            $pid=DB::table('permissions')->insertGetId(['menu_id'=>$menu,'action'=>'view']);
            $roles=DB::table('role_menu_access as a')->join('menus as m','m.id','=','a.menu_id')->where('m.section','ERP')->distinct()->pluck('role_id');
            foreach($roles as $role){
                DB::table('role_menu_access')->insert(['menu_id'=>$menu,'role_id'=>$role]);
                DB::table('role_permissions')->insert(['role_id'=>$role,'permission_id'=>$pid]);
            }
        });
    }
    public function down(): void { DB::table('menus')->where('code','erp-overview')->delete(); }
};

