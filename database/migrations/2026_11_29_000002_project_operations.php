<?php

use App\Core\Authorization\Catalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tea\ERP\ProjectCatalog;

return new class extends Migration {
    public function up(): void
    {
        foreach(ProjectCatalog::FORMS as $key=>$fields){
            Schema::create(str_replace('-','_',$key),function(Blueprint $t) use($fields,$key){
                $t->id();
                foreach($fields as $field=>$type){
                    if(str_starts_with($type,'ref:')) $t->foreignId($field)->constrained(str_replace('-','_',substr($type,4)));
                    elseif(in_array($type,['positive','signed','money','percent'])) $t->bigInteger($field);
                    elseif($type==='date') $t->date($field);
                    elseif($type==='bool') $t->boolean($field);
                    else $t->string($field);
                    if($type==='code') $t->unique($field);
                }
                foreach(['bom-lines'=>['finished_id','revision','product_id'],'projects'=>['sales_order_id'],'project-orders'=>['purchase_order_id'],
                    'stages'=>['project_id','name'],'completions'=>['stage_id']] as $resource=>$unique)
                    if($key===$resource) $t->unique($unique);
            });
        }
        Schema::table('purchase_orders',function(Blueprint $t){
            $t->foreignId('offer_id')->nullable()->constrained('offers');
            $t->string('purchase_unit')->nullable(); $t->unsignedInteger('conversion')->default(1);
            $t->bigInteger('pack_price')->nullable(); $t->unsignedInteger('lead_days')->nullable();
        });
        Schema::table('issues',fn(Blueprint $t)=>$t->bigInteger('material_cost')->default(0));
        Schema::create('field_claims',function(Blueprint $t){
            $t->id(); $t->foreignId('assignment_id')->unique()->constrained('assignments'); $t->string('status')->default('Diajukan');
            $t->bigInteger('approved')->nullable(); $t->string('notes',500)->nullable(); $t->date('paid_on')->nullable();
        });
        Schema::create('claim_lines',function(Blueprint $t){
            $t->id(); $t->foreignId('claim_id')->constrained('field_claims'); $t->foreignId('policy_id')->constrained('expense_policies');
            $t->date('work_date'); $t->string('category'); $t->string('mode'); $t->bigInteger('amount'); $t->string('description'); $t->string('route')->nullable();
            $t->longText('photo')->nullable();
        });
        foreach(ProjectCatalog::GROUPS as $group=>$entries){
            foreach($entries as $code=>$name){
                $menu=DB::table('menus')->insertGetId(['code'=>$code,'name'=>$name,'section'=>'ERP','group_name'=>$group,'sort_order'=>100]);
                foreach(Catalog::ACTIONS as $action) DB::table('permissions')->insert(['menu_id'=>$menu,'action'=>$action]);
            }
        }
        foreach(['Produk jadi','Bahan baku','Komponen','Bahan habis pakai','Alat kerja'] as $name)
            DB::table('categories')->insertOrIgnore(['name'=>$name]);
        $claimMenu=DB::table('menus')->where('code','claims')->value('id');
        foreach(['employee'=>['view','create'],'supervisor'=>['view','create','approve','reject'],'manager'=>['view','create','approve','reject'],
            'finance-manager'=>['view','edit'],'finance-staff'=>['view','edit']] as $role=>$actions){
            $roleId=DB::table('roles')->where('code',$role)->value('id');
            if(!$roleId) continue;
            DB::table('role_menu_access')->insert(['role_id'=>$roleId,'menu_id'=>$claimMenu,'all_records'=>str_starts_with($role,'finance-')]);
            foreach(DB::table('permissions')->where('menu_id',$claimMenu)->whereIn('action',$actions)->pluck('id') as $pid)
                DB::table('role_permissions')->insert(['role_id'=>$roleId,'permission_id'=>$pid]);
        }
        foreach(['Transportasi','Tol','Parkir','Makan','Penginapan','Kebutuhan proyek'] as $name)
            DB::table('expense_policies')->insert(['name'=>$name,'mode'=>'Aktual','rate'=>0,'ceiling'=>1000000,'proof_required'=>true]);
    }
    public function down(): void
    {
        foreach(ProjectCatalog::GROUPS as $entries) DB::table('menus')->whereIn('code',array_keys($entries))->delete();
        Schema::table('purchase_orders',function(Blueprint $t){
            $t->dropConstrainedForeignId('offer_id'); $t->dropColumn(['purchase_unit','conversion','pack_price','lead_days']);
        });
        Schema::dropIfExists('claim_lines'); Schema::dropIfExists('field_claims');
        foreach(array_reverse(array_keys(ProjectCatalog::FORMS)) as $key) Schema::dropIfExists(str_replace('-','_',$key));
    }
};
