<?php

use App\Core\Authorization\Catalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('roles',function(Blueprint $t){
            $t->id(); $t->string('code')->unique(); $t->string('name')->unique();
            $t->boolean('is_root')->default(false);
        });
        $roles = ['superadmin'=>'Superadmin','administrator'=>'Administrator','manager'=>'HR Manager','hr-staff'=>'HR Staff',
            'finance-manager'=>'Finance Manager','finance-staff'=>'Finance Staff','warehouse-manager'=>'Warehouse Manager',
            'warehouse-staff'=>'Warehouse Staff','supervisor'=>'Supervisor','employee'=>'Employee'];
        foreach ($roles as $code=>$name) DB::table('roles')->insert(['code'=>$code,'name'=>$name,'is_root'=>$code==='superadmin']);
        Schema::table('accounts',function(Blueprint $t){
            $t->foreignId('employee_id')->nullable()->change();
            $t->foreignId('role_id')->nullable()->constrained('roles');
            $t->string('name')->nullable(); $t->string('department')->nullable();
            $t->boolean('active')->default(true); $t->timestamp('last_login_at')->nullable(); $t->softDeletes();
        });
        foreach(DB::table('roles')->get() as $role) DB::table('accounts')->where('role',$role->code)->update(['role_id'=>$role->id]);
        Schema::create('menus',function(Blueprint $t){
            $t->id(); $t->string('code')->unique(); $t->string('section'); $t->string('group_name'); $t->string('name');
            $t->unsignedInteger('sort_order'); $t->boolean('enabled')->default(true);
        });
        Schema::create('permissions',function(Blueprint $t){
            $t->id(); $t->foreignId('menu_id')->constrained()->cascadeOnDelete(); $t->string('action'); $t->unique(['menu_id','action']);
        });
        Schema::create('role_menu_access',function(Blueprint $t){
            $t->foreignId('role_id')->constrained()->cascadeOnDelete(); $t->foreignId('menu_id')->constrained()->cascadeOnDelete();
            $t->boolean('all_records')->default(false); $t->primary(['role_id','menu_id']);
        });
        Schema::create('role_permissions',function(Blueprint $t){
            $t->foreignId('role_id')->constrained()->cascadeOnDelete(); $t->foreignId('permission_id')->constrained()->cascadeOnDelete();
            $t->primary(['role_id','permission_id']);
        });
        $order=0;
        foreach(Catalog::GROUPS as $section=>$groups) foreach($groups as $group=>$leaves) foreach($leaves as $code=>$name){
            $menu=DB::table('menus')->insertGetId(['code'=>$code,'section'=>$section,'group_name'=>$group,'name'=>$name,'sort_order'=>++$order]);
            foreach(Catalog::ACTIONS as $action) DB::table('permissions')->insert(['menu_id'=>$menu,'action'=>$action]);
            foreach($roles as $key=>$unused){
                if($key==='superadmin') continue;
                $staff=in_array($key,['administrator','manager','hr-staff']);
                $warehouse=str_starts_with($key,'warehouse');
                $finance=str_starts_with($key,'finance');
                $own=in_array($code,['personal','activity','attendance','shifts','leave','payroll','performance','corrections','inbox']);
                $full=($key==='administrator' && $section!=='Sistem') || ($staff && $section==='HRIS') || ($warehouse && in_array($group,['Persediaan','Gudang','Pembelian'])) || ($finance && in_array($group,['Penggajian','Aset & keuangan','Pembelian','Penjualan']));
                if(!$full && !$own && !($staff && $code==='dashboard')) continue;
                $rid=DB::table('roles')->where('code',$key)->value('id');
                DB::table('role_menu_access')->insert(['role_id'=>$rid,'menu_id'=>$menu,'all_records'=>$full]);
                $actions=$full ? Catalog::ACTIONS : ['view'];
                if($own && in_array($code,['attendance','leave','corrections'])) $actions[]='create';
                if(($key==='supervisor' && in_array($code,['leave','corrections'])) || ($staff && $code==='inbox')) $actions=array_merge($actions,['approve','reject']);
                if(str_ends_with($key,'-staff')) $actions=array_diff($actions,['delete']);
                // Warehouse staff have no access to payroll, including personal slips.
                if($warehouse && $code==='payroll'){
                    DB::table('role_menu_access')->where(['menu_id'=>$menu,'role_id'=>$rid])->delete(); continue;
                }
                foreach(DB::table('permissions')->where('menu_id',$menu)->whereIn('action',$actions)->pluck('id') as $pid)
                    DB::table('role_permissions')->insert(['role_id'=>$rid,'permission_id'=>$pid]);
            }
        }
        Schema::create('system_settings',function(Blueprint $t){
            $t->id(); $t->string('key')->unique(); $t->text('value'); $t->boolean('enabled')->default(true);
        });
        foreach(['company_name'=>'TEA People','timezone'=>config('hris.timezone'),'date_format'=>'d/m/Y','time_format'=>'H:i','notifications'=>'1'] as $key=>$value)
            DB::table('system_settings')->insert(['key'=>$key,'value'=>$value]);
        Schema::create('audit_logs',function(Blueprint $t){
            $t->id(); $t->foreignId('account_id')->nullable()->constrained('accounts'); $t->string('action'); $t->string('resource');
            $t->string('reference')->nullable(); $t->timestamp('created_at')->index();
        });
        Schema::table('leave_requests',fn(Blueprint $t)=>$t->foreignId('approver_id')->nullable()->change());
        Schema::create('approval_workflows',function(Blueprint $t){
            $t->id(); $t->string('type')->unique(); $t->boolean('enabled')->default(true);
        });
        Schema::create('approval_workflow_steps',function(Blueprint $t){
            $t->id(); $t->foreignId('workflow_id')->constrained('approval_workflows')->cascadeOnDelete();
            $t->unsignedInteger('level'); $t->string('mode'); $t->boolean('manager')->default(false); $t->unique(['workflow_id','level']);
        });
        Schema::create('approval_targets',function(Blueprint $t){
            $t->id(); $t->foreignId('step_id')->constrained('approval_workflow_steps')->cascadeOnDelete();
            $t->foreignId('role_id')->nullable()->constrained('roles'); $t->foreignId('account_id')->nullable()->constrained('accounts');
        });
        Schema::create('approval_transactions',function(Blueprint $t){
            $t->id(); $t->string('type'); $t->unsignedBigInteger('record_id');
            $t->foreignId('requester_id')->nullable()->constrained('accounts'); $t->string('status'); $t->unsignedInteger('level')->default(1);
            $t->timestamp('created_at'); $t->unique(['type','record_id']);
        });
        Schema::create('approval_tasks',function(Blueprint $t){
            $t->id(); $t->foreignId('transaction_id')->constrained('approval_transactions')->cascadeOnDelete();
            $t->unsignedInteger('level'); $t->string('mode'); $t->foreignId('account_id')->constrained('accounts');
            $t->string('status'); $t->string('notes',500)->nullable(); $t->timestamp('decided_at')->nullable();
            $t->unique(['transaction_id','level','account_id']); $t->index(['account_id','status']);
        });
        foreach(\App\Core\Authorization\Catalog::REQUESTS as $type){
            $workflow=DB::table('approval_workflows')->insertGetId(['type'=>$type]);
            $step=DB::table('approval_workflow_steps')->insertGetId(['workflow_id'=>$workflow,'level'=>1,'mode'=>'any','manager'=>$type!=='purchase-requests']);
            if($type==='purchase-requests') DB::table('approval_targets')->insert(['step_id'=>$step,'role_id'=>DB::table('roles')->where('code','warehouse-manager')->value('id')]);
        }
        foreach(DB::table('leave_requests')->get() as $row){
            $owner=DB::table('accounts')->where('employee_id',$row->employee_id)->value('id');
            $approver=DB::table('accounts')->where('employee_id',$row->approver_id)->value('id');
            $tx=DB::table('approval_transactions')->insertGetId(['type'=>'leave','record_id'=>$row->id,'requester_id'=>$owner,'status'=>$row->status,'created_at'=>$row->decided_at ?? now()]);
            if($approver) DB::table('approval_tasks')->insert(['transaction_id'=>$tx,'level'=>1,'mode'=>'any','account_id'=>$approver,'status'=>$row->status,'decided_at'=>$row->decided_at]);
        }
    }
};

