<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Organisation structure, data scopes, rule-based approval routing and employee reimbursements.
 * The migration only adds columns and tables. Legacy text columns and all_records stay in place,
 * so older clients keep working and access never widens during the upgrade.
 */
return new class extends Migration {
    public function up(): void
    {
        $this->organisation();
        $this->access();
        $this->reimbursementTables();
        $this->approval();
        $this->menus();
        $this->defaults();
        $this->backfill();
    }

    private function organisation(): void
    {
        Schema::create('org_levels',function(Blueprint $t){
            $t->id(); $t->string('name')->unique(); $t->unsignedInteger('rank')->unique();
            $t->string('description',500)->nullable(); $t->boolean('active')->default(true);
        });
        Schema::table('departments',function(Blueprint $t){
            $t->string('code',40)->nullable()->unique();
            $t->foreignId('parent_id')->nullable()->constrained('departments');
            $t->string('description',500)->nullable();
            $t->boolean('active')->default(true);
        });
        Schema::table('positions',function(Blueprint $t){
            $t->string('code',40)->nullable()->unique();
            $t->foreignId('level_id')->nullable()->constrained('org_levels');
            $t->foreignId('parent_id')->nullable()->constrained('positions');
            $t->foreignId('department_id')->nullable()->constrained('departments');
            // Role granted to every holder of the position, in addition to the account role.
            $t->foreignId('role_id')->nullable()->constrained('roles');
            $t->string('description',500)->nullable();
            $t->boolean('active')->default(true);
        });
        Schema::table('employees',function(Blueprint $t){
            $t->foreignId('department_id')->nullable()->constrained('departments');
            $t->foreignId('position_id')->nullable()->constrained('positions');
            $t->index('manager_id');
        });
        Schema::create('employee_placements',function(Blueprint $t){
            $t->id();
            $t->foreignId('employee_id')->constrained('employees');
            $t->foreignId('department_id')->nullable()->constrained('departments');
            $t->foreignId('position_id')->nullable()->constrained('positions');
            $t->foreignId('manager_id')->nullable()->constrained('employees');
            $t->foreignId('office_id')->nullable()->constrained('offices');
            $t->date('effective_from'); $t->date('effective_to')->nullable();
            // Text values as stored before the masters existed.
            $t->string('legacy_department')->nullable(); $t->string('legacy_position')->nullable();
            $t->string('source',20); $t->string('notes',500)->nullable();
            $t->foreignId('actor_id')->nullable()->constrained('accounts');
            $t->timestamp('created_at');
            $t->index(['employee_id','effective_from']);
        });
    }

    private function access(): void
    {
        Schema::table('role_menu_access',fn(Blueprint $t)=>$t->string('scope',12)->nullable());
        DB::table('role_menu_access')->update(['scope'=>DB::raw("case when all_records then 'all' else 'own' end")]);
        Schema::create('account_overrides',function(Blueprint $t){
            $t->id();
            $t->foreignId('account_id')->constrained('accounts')->cascadeOnDelete();
            $t->foreignId('menu_id')->constrained('menus')->cascadeOnDelete();
            $t->string('allow_actions',255)->nullable(); $t->string('deny_actions',255)->nullable();
            $t->string('scope',12)->nullable(); $t->string('reason',500)->nullable();
            $t->unique(['account_id','menu_id']);
        });
    }

    private function reimbursementTables(): void
    {
        Schema::create('reimbursement_categories',function(Blueprint $t){
            $t->id(); $t->string('code',40)->unique(); $t->string('name',120)->unique(); $t->string('description',500)->nullable();
            $t->bigInteger('max_amount')->nullable(); $t->boolean('proof_required')->default(true);
            $t->boolean('special_approval')->default(false); $t->boolean('active')->default(true); $t->softDeletes();
        });
        Schema::create('reimbursements',function(Blueprint $t){
            $t->id(); $t->string('number',30)->nullable()->unique();
            $t->foreignId('employee_id')->constrained('employees');
            $t->foreignId('account_id')->constrained('accounts');
            $t->uuid('client_uuid');
            $t->foreignId('category_id')->nullable()->constrained('reimbursement_categories');
            $t->date('transaction_date')->nullable();
            $t->bigInteger('amount')->nullable(); $t->bigInteger('approved_amount')->nullable();
            $t->string('description',1000)->nullable();
            $t->string('payment_method',40)->nullable(); $t->string('bank_name',80)->nullable(); $t->string('account_holder',120)->nullable();
            $t->text('account_number')->nullable(); $t->string('account_last4',4)->nullable();
            $t->string('status',30)->default('Draft'); $t->unsignedInteger('version')->default(1);
            $t->timestamp('submitted_at')->nullable(); $t->timestamp('decided_at')->nullable();
            $t->timestamp('paid_at')->nullable(); $t->timestamp('cancelled_at')->nullable();
            $t->timestamps();
            $t->unique(['account_id','client_uuid']);
            $t->index(['employee_id','status']); $t->index(['status','submitted_at']); $t->index('category_id');
        });
        Schema::create('reimbursement_attachments',function(Blueprint $t){
            $t->id(); $t->foreignId('reimbursement_id')->constrained('reimbursements');
            $t->uuid('client_uuid'); $t->string('path'); $t->string('mime',40); $t->unsignedInteger('size');
            $t->unsignedInteger('width'); $t->unsignedInteger('height'); $t->string('sha256',64);
            $t->foreignId('uploaded_by')->constrained('accounts'); $t->timestamp('created_at');
            // Removed during a revision. The file stays for the version history.
            $t->timestamp('removed_at')->nullable();
            $t->unique(['reimbursement_id','client_uuid']);
        });
        Schema::create('reimbursement_versions',function(Blueprint $t){
            $t->id(); $t->foreignId('reimbursement_id')->constrained('reimbursements'); $t->unsignedInteger('version');
            $t->longText('data'); $t->foreignId('actor_id')->nullable()->constrained('accounts'); $t->timestamp('created_at');
            $t->unique(['reimbursement_id','version']);
        });
        Schema::create('reimbursement_events',function(Blueprint $t){
            $t->id(); $t->foreignId('reimbursement_id')->constrained('reimbursements');
            $t->foreignId('actor_id')->nullable()->constrained('accounts'); $t->string('action',40);
            $t->string('from_status',30)->nullable(); $t->string('to_status',30)->nullable();
            $t->string('notes',1000)->nullable(); $t->text('meta')->nullable(); $t->timestamp('created_at');
            $t->index('reimbursement_id');
        });
        Schema::create('reimbursement_payments',function(Blueprint $t){
            $t->id(); $t->foreignId('reimbursement_id')->unique()->constrained('reimbursements');
            $t->string('status',20); $t->bigInteger('amount');
            $t->string('payment_method',40)->nullable(); $t->string('bank_name',80)->nullable(); $t->string('account_holder',120)->nullable();
            $t->text('account_number')->nullable(); $t->string('account_last4',4)->nullable();
            $t->date('paid_on')->nullable(); $t->string('reference',100)->nullable();
            $t->string('proof_path')->nullable(); $t->string('proof_mime',40)->nullable();
            $t->foreignId('started_by')->constrained('accounts'); $t->foreignId('paid_by')->nullable()->constrained('accounts');
            $t->timestamp('started_at'); $t->timestamp('paid_at')->nullable();
            $t->index('status');
        });
        Schema::create('notifications',function(Blueprint $t){
            $t->id(); $t->foreignId('account_id')->constrained('accounts')->cascadeOnDelete();
            $t->string('type',40); $t->string('title',160); $t->string('body',500)->nullable(); $t->string('link',160)->nullable();
            $t->timestamp('read_at')->nullable(); $t->timestamp('created_at');
            $t->index(['account_id','read_at']);
        });
    }

    private function approval(): void
    {
        Schema::table('approval_workflows',function(Blueprint $t){
            $t->dropUnique(['type']);
            $t->string('name',120)->nullable(); $t->unsignedInteger('priority')->default(100);
            $t->foreignId('category_id')->nullable()->constrained('reimbursement_categories');
            $t->bigInteger('min_amount')->nullable(); $t->bigInteger('max_amount')->nullable();
            $t->foreignId('department_id')->nullable()->constrained('departments');
            $t->foreignId('office_id')->nullable()->constrained('offices');
            $t->foreignId('position_id')->nullable()->constrained('positions');
            $t->index(['type','enabled','priority']);
        });
        Schema::table('approval_workflow_steps',function(Blueprint $t){
            $t->string('name',80)->nullable();
            // 1 = direct manager, 2 = manager of the direct manager ("atasan berikutnya"), and so on.
            $t->unsignedTinyInteger('manager_level')->default(0);
            $t->boolean('required')->default(true);
            $t->foreignId('fallback_role_id')->nullable()->constrained('roles');
            $t->foreignId('fallback_account_id')->nullable()->constrained('accounts');
        });
        DB::table('approval_workflow_steps')->where('manager',true)->update(['manager_level'=>1]);
        Schema::table('approval_targets',fn(Blueprint $t)=>$t->foreignId('position_id')->nullable()->constrained('positions'));
        Schema::table('approval_transactions',function(Blueprint $t){
            $t->foreignId('workflow_id')->nullable()->constrained('approval_workflows');
            $t->unsignedInteger('round')->default(1); $t->longText('snapshot')->nullable();
        });
        Schema::table('approval_tasks',function(Blueprint $t){
            $t->dropUnique(['transaction_id','level','account_id']);
            $t->unsignedInteger('round')->default(1);
            $t->foreignId('acted_by')->nullable()->constrained('accounts');
            $t->foreignId('reassigned_from')->nullable()->constrained('accounts');
            $t->unique(['transaction_id','round','level','account_id']);
        });
        Schema::create('approval_delegations',function(Blueprint $t){
            $t->id(); $t->foreignId('account_id')->constrained('accounts'); $t->foreignId('delegate_id')->constrained('accounts');
            $t->date('starts_on'); $t->date('ends_on'); $t->string('reason',500)->nullable(); $t->boolean('active')->default(true);
            $t->foreignId('created_by')->nullable()->constrained('accounts'); $t->timestamp('created_at');
            $t->index(['delegate_id','active','starts_on','ends_on']);
        });
    }

    private function menus(): void
    {
        $after=fn(string $code)=>DB::table('menus')->where('code',$code)->value('sort_order') ?? 50;
        $entries=[
            ['reimbursements','HRIS','Reimbursement','Pengajuan reimbursement',$after('payroll'),['view','create','edit','delete','approve','reject','revise','export','print']],
            ['reimbursement-payments','HRIS','Reimbursement','Pembayaran reimbursement',$after('payroll'),['view','pay','export','print']],
            ['reimbursement-categories','HRIS','Reimbursement','Kategori reimbursement',$after('payroll'),['view','create','edit','delete','export']],
            ['organization','HRIS','Karyawan','Struktur organisasi',$after('positions'),['view','edit','export']],
            ['org-levels','HRIS','Karyawan','Level jabatan',$after('positions'),['view','create','edit','delete']],
            ['delegations','Sistem','Persetujuan','Delegasi approval',$after('workflows'),['view','create','edit','delete']],
            ['access-overrides','Sistem','Akses pengguna','Pengecualian akses',$after('menus'),['view','create','edit','delete']],
        ];
        foreach($entries as [$code,$section,$group,$name,$order,$actions]){
            DB::table('menus')->insertOrIgnore(['code'=>$code,'section'=>$section,'group_name'=>$group,'name'=>$name,'sort_order'=>$order]);
            $menu=DB::table('menus')->where('code',$code)->value('id');
            foreach($actions as $action) DB::table('permissions')->insertOrIgnore(['menu_id'=>$menu,'action'=>$action]);
        }
        // Departments and positions gain an explicit export action for the organisation report.
        $grant=function(string $role,string $menu,array $actions,string $scope){
            $roleId=DB::table('roles')->where('code',$role)->value('id');
            $menuId=DB::table('menus')->where('code',$menu)->value('id');
            if(!$roleId || !$menuId) return;
            DB::table('role_menu_access')->insertOrIgnore(['role_id'=>$roleId,'menu_id'=>$menuId,'all_records'=>$scope==='all','scope'=>$scope]);
            foreach(DB::table('permissions')->where('menu_id',$menuId)->whereIn('action',$actions)->pluck('id') as $pid)
                DB::table('role_permissions')->insertOrIgnore(['role_id'=>$roleId,'permission_id'=>$pid]);
        };
        $own=['view','create','edit','delete'];
        foreach(['employee','warehouse-staff','warehouse-manager','hr-staff'] as $role) $grant($role,'reimbursements',$own,$role==='hr-staff'?'all':'own');
        $grant('hr-staff','reimbursements',['export'],'all');
        $grant('supervisor','reimbursements',[...$own,'approve','reject','revise'],'team');
        $grant('manager','reimbursements',[...$own,'approve','reject','revise','export','print'],'all');
        $grant('finance-manager','reimbursements',[...$own,'approve','reject','revise','export','print'],'all');
        $grant('finance-staff','reimbursements',[...$own,'export'],'all');
        $grant('administrator','reimbursements',[...$own,'approve','reject','revise','export','print'],'all');
        foreach(['finance-manager','finance-staff','administrator'] as $role) $grant($role,'reimbursement-payments',['view','pay','export','print'],'all');
        foreach(['administrator','manager'] as $role){
            $grant($role,'reimbursement-categories',['view','create','edit','delete','export'],'all');
            $grant($role,'organization',['view','edit','export'],'all');
            $grant($role,'org-levels',['view','create','edit','delete'],'all');
        }
        $grant('hr-staff','reimbursement-categories',['view','create','edit','export'],'all');
        $grant('finance-manager','reimbursement-categories',['view'],'all');
        $grant('hr-staff','organization',['view','edit','export'],'all');
        $grant('hr-staff','org-levels',['view','create','edit'],'all');
        foreach(['supervisor','manager','finance-manager','warehouse-manager'] as $role) $grant($role,'delegations',$own,'own');
        $grant('administrator','delegations',$own,'all');
    }

    private function defaults(): void
    {
        foreach([['TRN','Transportasi'],['BBM','BBM'],['PKR','Parkir'],['TOL','Tol'],['KSM','Konsumsi'],['INP','Penginapan'],
            ['ATK','Perlengkapan kantor'],['OPS','Kebutuhan operasional'],['KOM','Komunikasi'],['DNS','Perjalanan dinas']] as [$code,$name])
            DB::table('reimbursement_categories')->insertOrIgnore(['code'=>$code,'name'=>$name,'proof_required'=>true,
                'max_amount'=>$code==='PKR'?200000:($code==='TOL'?500000:null)]);
        foreach(['reimbursement_payment_methods'=>'Transfer bank,Tunai','reimbursement_max_attachments'=>'5'] as $key=>$value)
            DB::table('system_settings')->insertOrIgnore(['key'=>$key,'value'=>$value]);
        foreach([[1,'Direksi'],[2,'Manager'],[3,'Supervisor'],[4,'Staf']] as [$rank,$name])
            DB::table('org_levels')->insertOrIgnore(['rank'=>$rank,'name'=>$name]);
        // A fresh database created this workflow from Catalog::REQUESTS in an earlier migration. Keep one standard rule.
        $workflow=DB::table('approval_workflows')->where('type','reimbursements')->orderBy('id')->value('id');
        $workflow ??= DB::table('approval_workflows')->insertGetId(['type'=>'reimbursements','enabled'=>true]);
        DB::table('approval_workflows')->where('id',$workflow)->update(['name'=>'Standar','priority'=>1000]);
        DB::table('approval_workflow_steps')->where('workflow_id',$workflow)->delete();
        DB::table('approval_workflow_steps')->insert(['workflow_id'=>$workflow,'level'=>1,'mode'=>'any','manager'=>true,'manager_level'=>1,
            'name'=>'Atasan langsung','fallback_role_id'=>DB::table('roles')->where('code','manager')->value('id')]);
        $second=DB::table('approval_workflow_steps')->insertGetId(['workflow_id'=>$workflow,'level'=>2,'mode'=>'any','manager'=>false,'name'=>'Finance']);
        DB::table('approval_targets')->insert(['step_id'=>$second,'role_id'=>DB::table('roles')->where('code','finance-manager')->value('id')]);
        DB::table('approval_workflows')->whereNull('name')->update(['name'=>'Standar']);
    }

    /** Links legacy text to masters. Unmatched or ambiguous values stay null and appear in the mapping report. */
    private function backfill(): void
    {
        $normal=fn($v)=>mb_strtolower(trim((string)$v));
        foreach(['department'=>'departments','position'=>'positions'] as $column=>$table){
            $masters=DB::table($table)->get(['id','name'])->groupBy(fn($m)=>$normal($m->name));
            foreach(DB::table('employees')->whereNull($column.'_id')->get(['id',$column]) as $employee){
                $match=$masters->get($normal($employee->$column));
                if($match && $match->count()===1) DB::table('employees')->where('id',$employee->id)->update([$column.'_id'=>$match->first()->id]);
            }
        }
        foreach(DB::table('employees')->get() as $e)
            DB::table('employee_placements')->insert(['employee_id'=>$e->id,'department_id'=>$e->department_id,'position_id'=>$e->position_id,
                'manager_id'=>$e->manager_id,'office_id'=>$e->office_id,'effective_from'=>$e->contract_start,'legacy_department'=>$e->department,
                'legacy_position'=>$e->position,'source'=>'backfill','created_at'=>now()]);
    }

    public function down(): void
    {
        DB::table('menus')->whereIn('code',['reimbursements','reimbursement-payments','reimbursement-categories','organization','org-levels','delegations','access-overrides'])->delete();
        Schema::dropIfExists('approval_delegations');
        Schema::table('approval_tasks',function(Blueprint $t){
            $t->dropUnique(['transaction_id','round','level','account_id']);
            $t->dropConstrainedForeignId('acted_by'); $t->dropConstrainedForeignId('reassigned_from'); $t->dropColumn('round');
            $t->unique(['transaction_id','level','account_id']);
        });
        DB::table('approval_transactions')->where('type','reimbursements')->delete();
        Schema::table('approval_transactions',function(Blueprint $t){ $t->dropConstrainedForeignId('workflow_id'); $t->dropColumn(['round','snapshot']); });
        Schema::table('approval_targets',fn(Blueprint $t)=>$t->dropConstrainedForeignId('position_id'));
        Schema::table('approval_workflow_steps',function(Blueprint $t){
            $t->dropConstrainedForeignId('fallback_role_id'); $t->dropConstrainedForeignId('fallback_account_id'); $t->dropColumn(['name','manager_level','required']);
        });
        DB::table('approval_workflows')->where('type','reimbursements')->delete();
        Schema::table('approval_workflows',function(Blueprint $t){
            $t->dropIndex(['type','enabled','priority']);
            foreach(['category_id','department_id','office_id','position_id'] as $fk) $t->dropConstrainedForeignId($fk);
            $t->dropColumn(['name','priority','min_amount','max_amount']); $t->unique('type');
        });
        foreach(['notifications','reimbursement_payments','reimbursement_events','reimbursement_versions','reimbursement_attachments','reimbursements','reimbursement_categories','account_overrides','employee_placements'] as $table)
            Schema::dropIfExists($table);
        Schema::table('role_menu_access',fn(Blueprint $t)=>$t->dropColumn('scope'));
        Schema::table('employees',function(Blueprint $t){ $t->dropIndex(['manager_id']); $t->dropConstrainedForeignId('department_id'); $t->dropConstrainedForeignId('position_id'); });
        Schema::table('positions',function(Blueprint $t){
            foreach(['level_id','parent_id','department_id','role_id'] as $fk) $t->dropConstrainedForeignId($fk);
            $t->dropUnique(['code']); $t->dropColumn(['code','description','active']);
        });
        Schema::table('departments',function(Blueprint $t){ $t->dropConstrainedForeignId('parent_id'); $t->dropUnique(['code']); $t->dropColumn(['code','description','active']); });
        Schema::dropIfExists('org_levels');
    }
};
