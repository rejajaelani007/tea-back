<?php

namespace App\Core\Authorization;

use App\Core\Approval\Process;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class Administration
{
    public function rows(Request $r,string $key)
    {
        Access::check($r,$key);
        return match($key){
            'users'=>DB::table('accounts as a')->join('roles','roles.id','=','a.role_id')->leftJoin('employees as e','e.id','=','a.employee_id')->leftJoin('offices as o','o.id','=','e.office_id')
                ->whereNull('a.deleted_at')->orderBy('a.email')->get(['a.id','a.name','a.email','a.role_id','roles.name as role_name','a.employee_id','e.name as employee_name','o.name as office_name','e.shift_template_id','a.department','a.active','a.last_login_at']),
            'roles'=>DB::table('roles')->orderBy('name')->get(),
            'menus'=>DB::table('menus')->orderBy('sort_order')->get(),
            'permissions'=>$this->matrix(),
            'workflows'=>$this->workflows(),
            'settings','company'=>DB::table('system_settings')->whereIn('key',['company_name','company_logo'],'and',$key==='settings')->orderBy('key')->get(),
            'audit','activity'=>DB::table('audit_logs as l')->leftJoin('accounts as a','a.id','=','l.account_id')
                ->when($key==='activity',fn($q)=>$q->where('account_id',$r->user()->id))->orderByDesc('l.id')
                ->get(['l.id','a.email','l.action','l.resource','l.reference','l.created_at']),
            'inbox'=>Process::listing($r),
            default=>abort(404)
        };
    }

    private function matrix()
    {
        $rows=DB::table('roles')->orderBy('name')->get();
        $access=DB::table('role_menu_access as a')->join('menus as m','m.id','=','a.menu_id')->get()->groupBy('role_id');
        $grants=DB::table('role_permissions as g')->join('permissions as p','p.id','=','g.permission_id')->get()->groupBy('role_id');
        foreach($rows as $row){
            $row->grants=[];
            foreach($access->get($row->id,collect()) as $menu){
                $scope=$menu->scope ?: ($menu->all_records ? 'all' : 'own');
                $row->grants[$menu->code]=['all'=>$scope==='all','scope'=>$scope,'actions'=>$grants->get($row->id,collect())->where('menu_id',$menu->menu_id)->pluck('action')->values()];
            }
        }
        return $rows;
    }

    private function workflows()
    {
        $rows=DB::table('approval_workflows')->orderBy('type')->orderBy('priority')->orderBy('id')->get();
        foreach($rows as $row){
            $row->steps=DB::table('approval_workflow_steps')->where('workflow_id',$row->id)->orderBy('level')->get();
            foreach($row->steps as $step){
                $targets=DB::table('approval_targets')->where('step_id',$step->id)->get();
                $step->roles=$targets->pluck('role_id')->filter()->values(); $step->users=$targets->pluck('account_id')->filter()->values();
                $step->positions=$targets->pluck('position_id')->filter()->values();
                $step->manager_level=max((int)$step->manager_level,$step->manager?1:0);
            }
            $row->summary=$row->steps->map(fn($s)=>$s->name ?: 'Level '.$s->level)->implode(' → ');
        }
        return $rows;
    }

    public function simulate(Request $r)
    {
        Access::check($r,'workflows');
        $d=$r->validate(['type'=>['nullable',Rule::in(Catalog::APPROVALS)],'employee_id'=>'nullable|integer|exists:employees,id','category_id'=>'nullable|integer|exists:reimbursement_categories,id',
            'amount'=>'nullable|integer|min:0','department_id'=>'nullable|integer|exists:departments,id','office_id'=>'nullable|integer|exists:offices,id','position_id'=>'nullable|integer|exists:positions,id']);
        $type=$d['type'] ?? 'reimbursements';
        $ctx=\App\Core\Approval\Routing::context($d['employee_id'] ?? null,['category_id'=>$d['category_id'] ?? null,'amount'=>(int)($d['amount'] ?? 0)]);
        foreach(['office_id','position_id'] as $field) if(!empty($d[$field])) $ctx[$field]=$d[$field];
        if(!empty($d['department_id'])){
            $path=[]; $dept=$d['department_id'];
            while($dept && !in_array($dept,$path) && count($path)<20){ $path[]=$dept; $dept=DB::table('departments')->where('id',$dept)->value('parent_id'); }
            $ctx['department_id']=$d['department_id']; $ctx['department_path']=$path;
        }
        $requester=!empty($d['employee_id']) ? DB::table('accounts')->where('employee_id',$d['employee_id'])->value('id') : null;
        return \App\Core\Approval\Routing::preview($type,$ctx,$requester);
    }

    public function save(Request $r,string $key,?int $id=null)
    {
        Access::check($r,$key,$id?'edit':'create');
        abort_if(!$id && in_array($key,['menus','permissions']),405);
        return DB::transaction(function() use($r,$key,$id){
            return match($key){
                'users'=>$this->user($r,$id),'roles'=>$this->role($r,$id),'permissions'=>$this->permissions($r,$id),
                'menus'=>$this->menu($r,$id),'workflows'=>$this->workflow($r,$id),
                'company','settings'=>$this->setting($r,$key,$id),default=>abort(405),
            };
        });
    }

    private function manageableRole(Request $r,int $id): void
    {
        $role=DB::table('roles')->find($id);
        abort_unless($role,404);
        if($r->user()->is_root) return;
        abort_if($role->is_root,403,'Akun dan role Superadmin dilindungi.');
        $actor=$r->attributes->get('menus');
        $grants=DB::table('role_menu_access as a')->join('menus as m','m.id','=','a.menu_id')
            ->join('permissions as p','p.menu_id','=','m.id')->join('role_permissions as rp','rp.permission_id','=','p.id')
            ->where('a.role_id',$id)->where('rp.role_id',$id)->get(['m.code','p.action','a.all_records','a.scope']);
        foreach($grants as $grant){
            Access::check($r,$grant->code,$grant->action);
            $scope=$grant->scope ?: ($grant->all_records ? 'all' : 'own');
            abort_if(Access::SCOPES[$scope]>Access::SCOPES[$actor[$grant->code]['scope'] ?? 'own'],403,'Cakupan data role melebihi akses Anda.');
        }
    }

    private function user(Request $r,?int $id)
    {
        $old=$id?DB::table('accounts')->whereNull('deleted_at')->where('id',$id)->lockForUpdate()->first():null;
        abort_if($id && !$old,404);
        $r->merge(['email'=>strtolower(trim((string)$r->input('email')))]);
        $data=$r->validate(['name'=>'required|string|max:120','email'=>['required','email','max:255',Rule::unique('accounts')->ignore($id)],
            'role_id'=>'required|integer|exists:roles,id','employee_id'=>['nullable','integer','exists:employees,id',Rule::unique('accounts')->ignore($id)],
            'department'=>'nullable|string|max:100','active'=>'required|boolean','password'=>[$id?'nullable':'required','string','min:12','max:72']]);
        $data['active'] = (bool) $data['active'];
        $role=DB::table('roles')->find($data['role_id']); $data['role']=$role->code;
        $this->manageableRole($r,$role->id);
        if($old) $this->manageableRole($r,$old->role_id);
        if($old && (!$role->is_root || !$data['active'])) $this->protectRoot($old);
        if($r->filled('shift_template_id')){
            $r->validate(['employee_id'=>'required|integer','shift_template_id'=>'required|integer|exists:shift_templates,id']);
            DB::table('employees')->where('id',$data['employee_id'])->update(['shift_template_id'=>$r->integer('shift_template_id')]);
        }
        $changedPassword=!empty($data['password']);
        if($changedPassword) $data['password']=Hash::make($data['password']); else unset($data['password']);
        if($old){
            DB::table('accounts')->where('id',$id)->update($data);
            if($changedPassword || !$data['active']) DB::table('access_tokens')->where('account_id',$id)->delete();
        } else $id=DB::table('accounts')->insertGetId($data);
        return ['id'=>$id];
    }

    private function protectRoot(object $account): void
    {
        $roots=DB::table('accounts as a')->join('roles','roles.id','=','a.role_id')->where('is_root',true)->where('active',true)
            ->whereNull('deleted_at')->lockForUpdate()->pluck('a.id');
        abort_if($roots->count()===1 && $roots->contains($account->id),409,'Pertahankan setidaknya satu Superadmin aktif.');
    }

    private function role(Request $r,?int $id)
    {
        $data=$r->validate(['name'=>['required','string','max:100',Rule::unique('roles')->ignore($id)]]);
        if($id){
            $this->manageableRole($r,$id);
            DB::table('roles')->where('id',$id)->update($data);
        } else $id=DB::table('roles')->insertGetId($data+['code'=>(string)Str::uuid()]);
        return ['id'=>$id];
    }

    private function permissions(Request $r,?int $id)
    {
        $role=DB::table('roles')->where('id',$id)->lockForUpdate()->first();
        $this->manageableRole($r,$id); abort_if($role->is_root,409,'Superadmin selalu memiliki akses penuh.');
        $data=$r->validate(['grants'=>'present|array','grants.*.actions'=>'required|array|min:1','grants.*.actions.*'=>['required',Rule::in(Catalog::ALL_ACTIONS)],
            'grants.*.all'=>'nullable|boolean','grants.*.scope'=>['nullable',Rule::in(array_keys(Access::SCOPES))]]);
        DB::table('role_menu_access')->where('role_id',$id)->delete();
        DB::table('role_permissions')->where('role_id',$id)->delete();
        foreach($data['grants'] as $code=>$grant){
            foreach($grant['actions'] as $action) Access::check($r,$code,$action);
            $scope=$grant['scope'] ?? (!empty($grant['all']) ? 'all' : 'own');
            abort_if(!$r->user()->is_root && Access::SCOPES[$scope]>Access::SCOPES[$r->attributes->get('menus')[$code]['scope'] ?? 'own'],403,'Cakupan data melebihi akses Anda.');
            $menu=DB::table('menus')->where('code',$code)->value('id'); abort_unless($menu,422,'Menu tidak dikenal.');
            abort_unless(in_array('view',$grant['actions'],true),422,'Aktifkan View untuk setiap menu yang dipilih.');
            DB::table('role_menu_access')->insert(['role_id'=>$id,'menu_id'=>$menu,'all_records'=>$scope==='all','scope'=>$scope]);
            foreach(DB::table('permissions')->where('menu_id',$menu)->whereIn('action',$grant['actions'])->pluck('id') as $pid)
                DB::table('role_permissions')->insert(['role_id'=>$id,'permission_id'=>$pid]);
        }
        return ['id'=>$id];
    }

    private function menu(Request $r,?int $id)
    {
        $menu=DB::table('menus')->find($id); abort_unless($menu,404);
        Access::check($r,$menu->code);
        $data=$r->validate(['name'=>'required|string|max:100','sort_order'=>'required|integer|between:0,10000','enabled'=>'required|boolean']);
        $data['enabled'] = (bool) $data['enabled'];
        DB::table('menus')->where('id',$id)->update($data);
        return ['id'=>$id];
    }

    private function workflow(Request $r,?int $id)
    {
        foreach(['category_id','department_id','office_id','position_id','min_amount','max_amount','name','priority'] as $field) if($r->input($field)==='') $r->merge([$field=>null]);
        $steps=$r->input('steps',[]);
        if(is_array($steps)) foreach($steps as $i=>$step) foreach(['fallback_role_id','fallback_account_id','name','manager_level'] as $field) if(($step[$field] ?? null)==='') $steps[$i][$field]=null;
        $r->merge(['steps'=>$steps]);
        $data=$r->validate(['type'=>['required',Rule::in(Catalog::APPROVALS)],'enabled'=>'required|boolean','name'=>'nullable|string|max:120',
            'priority'=>'nullable|integer|between:1,100000','category_id'=>'nullable|integer|exists:reimbursement_categories,id',
            'min_amount'=>'nullable|integer|min:0','max_amount'=>'nullable|integer|min:0','department_id'=>'nullable|integer|exists:departments,id',
            'office_id'=>'nullable|integer|exists:offices,id','position_id'=>'nullable|integer|exists:positions,id',
            'steps'=>'required|array|min:1|max:20','steps.*.mode'=>'required|in:any,all','steps.*.manager'=>'nullable|boolean','steps.*.manager_level'=>'nullable|integer|between:0,6',
            'steps.*.name'=>'nullable|string|max:80','steps.*.optional'=>'nullable|boolean','steps.*.fallback_role_id'=>'nullable|integer|exists:roles,id',
            'steps.*.fallback_account_id'=>'nullable|integer|exists:accounts,id,deleted_at,NULL,active,1',
            'steps.*.roles'=>'nullable|array','steps.*.roles.*'=>'integer|exists:roles,id','steps.*.users'=>'nullable|array','steps.*.users.*'=>'integer|exists:accounts,id,deleted_at,NULL,active,1',
            'steps.*.positions'=>'nullable|array','steps.*.positions.*'=>'integer|exists:positions,id']);
        if(!$r->user()->is_root) Access::check($r,$data['type'],'approve');
        $rule=$data['type']==='reimbursements';
        abort_if(!$rule && DB::table('approval_workflows')->where('type',$data['type'])->when($id,fn($q)=>$q->where('id','!=',$id))->exists(),422,'Jenis pengajuan ini sudah memiliki workflow.');
        abort_if(isset($data['min_amount'],$data['max_amount']) && $data['max_amount']<$data['min_amount'],422,'Nominal maksimal harus lebih besar dari nominal minimal.');
        $values=['enabled'=>(bool)$data['enabled'],'name'=>$data['name'] ?? ($rule ? 'Aturan reimbursement' : 'Standar'),'priority'=>$data['priority'] ?? 100];
        foreach(['category_id','min_amount','max_amount','department_id','office_id','position_id'] as $field) $values[$field]=$rule ? ($data[$field] ?? null) : null;
        if($id){
            $wf=DB::table('approval_workflows')->where('id',$id)->lockForUpdate()->first();
            abort_unless($wf,404); abort_unless($wf->type===$data['type'],422);
            DB::table('approval_workflows')->where('id',$id)->update($values);
            // Running transactions keep their snapshot, so replacing steps never changes requests already submitted.
            DB::table('approval_workflow_steps')->where('workflow_id',$id)->delete();
        } else $id=DB::table('approval_workflows')->insertGetId($values+['type'=>$data['type']]);
        foreach(array_values($data['steps']) as $index=>$step){
            $level=(int)($step['manager_level'] ?? (!empty($step['manager']) ? 1 : 0));
            abort_unless($level || !empty($step['roles']) || !empty($step['users']) || !empty($step['positions']),422,'Pilih approver untuk setiap level.');
            $sid=DB::table('approval_workflow_steps')->insertGetId(['workflow_id'=>$id,'level'=>$index+1,'mode'=>$step['mode'],'manager'=>$level===1,'manager_level'=>$level,
                'name'=>$step['name'] ?? null,'required'=>empty($step['optional']),'fallback_role_id'=>$step['fallback_role_id'] ?? null,'fallback_account_id'=>$step['fallback_account_id'] ?? null]);
            foreach(['roles'=>'role_id','users'=>'account_id','positions'=>'position_id'] as $list=>$column)
                foreach(array_unique($step[$list] ?? []) as $target) DB::table('approval_targets')->insert(['step_id'=>$sid,$column=>$target]);
        }
        return ['id'=>$id];
    }

    private function setting(Request $r,string $group,?int $id)
    {
        if($id && $group==='company' && $r->input('key')==='company_logo' && !$r->filled('value')){
            $existing=DB::table('system_settings')->where(['id'=>$id,'key'=>'company_logo'])->value('value');
            if($existing) $r->merge(['value'=>$existing]);
        }
        $data=$r->validate(['key'=>['required','regex:/^[a-z][a-z0-9_]{0,63}$/',Rule::unique('system_settings')->ignore($id)],
            'value'=>'required|string|max:500000','enabled'=>'required|boolean']);
        $data['enabled'] = (bool) $data['enabled'];
        $key=$data['key'];
        abort_unless(($group==='company')===in_array($key,['company_name','company_logo']),422);
        if($id) abort_unless(DB::table('system_settings')->where('id',$id)->value('key')===$key,422,'Kunci konfigurasi bersifat tetap.');
        if($key==='timezone') abort_unless(in_array($data['value'],timezone_identifiers_list()),422,'Zona waktu tidak valid.');
        if($key==='date_format') abort_unless(in_array($data['value'],['d/m/Y','Y-m-d','d M Y','m/d/Y']),422,'Format tanggal tidak tersedia.');
        if($key==='time_format') abort_unless(in_array($data['value'],['H:i','H:i:s','h:i A']),422,'Format waktu tidak tersedia.');
        if($key==='notifications') abort_unless(in_array($data['value'],['0','1']),422);
        if($key==='company_logo'){
            abort_unless(str_starts_with($data['value'],'data:image/png;base64,'),422,'Logo harus PNG.');
            $bytes=base64_decode(substr($data['value'],22),true);
            $size=$bytes?@getimagesizefromstring($bytes):false;
            abort_unless($size && $size[2]===IMAGETYPE_PNG && $size[0]<=2048 && $size[1]<=2048,422,'Logo PNG tidak valid.');
        } else abort_if(strlen($data['value'])>1000,422,'Nilai terlalu panjang.');
        if($id) DB::table('system_settings')->where('id',$id)->update($data); else $id=DB::table('system_settings')->insertGetId($data);
        return ['id'=>$id];
    }

    public function remove(Request $r,string $key,int $id)
    {
        Access::check($r,$key,'delete');
        return DB::transaction(function() use($r,$key,$id){
            if($key==='users'){
                $account=DB::table('accounts')->whereNull('deleted_at')->where('id',$id)->lockForUpdate()->first(); abort_unless($account,404);
                $this->manageableRole($r,$account->role_id); $this->protectRoot($account); DB::table('access_tokens')->where('account_id',$id)->delete();
                DB::table('accounts')->where('id',$id)->update(['active'=>false,'deleted_at'=>now(),'employee_id'=>null,'role_id'=>null]);
            } elseif($key==='roles'){
                $role=DB::table('roles')->where('id',$id)->lockForUpdate()->first(); abort_unless($role,404);
                $this->manageableRole($r,$id);
                abort_if($role->is_root || DB::table('accounts')->where('role_id',$id)->exists() || DB::table('approval_targets')->where('role_id',$id)->exists(),409,'Role masih digunakan.');
                DB::table('roles')->where('id',$id)->delete();
            } elseif($key==='workflows'){
                $wf=DB::table('approval_workflows')->where('id',$id)->lockForUpdate()->first(); abort_unless($wf,404);
                abort_unless($wf->type==='reimbursements',405,'Workflow jenis ini dapat dinonaktifkan, bukan dihapus.');
                abort_if(DB::table('approval_transactions')->where('workflow_id',$id)->exists(),409,'Aturan sudah dipakai pengajuan. Nonaktifkan sebagai gantinya.');
                abort_if(DB::table('approval_workflows')->where('type','reimbursements')->where('id','!=',$id)->doesntExist(),409,'Pertahankan minimal satu aturan reimbursement.');
                DB::table('approval_workflows')->where('id',$id)->delete();
            } elseif(in_array($key,['settings','company'])){
                $q=DB::table('system_settings')->where('id',$id)->whereIn('key',['company_name','company_logo'],'and',$key==='settings');
                abort_unless($q->delete(),404);
            } else abort(405);
            return response()->noContent();
        });
    }
}

