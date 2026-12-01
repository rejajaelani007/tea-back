<?php

namespace App\Core\Authorization;

use App\Modules\HRIS\Attendance\AttendanceController;
use App\Modules\HRIS\Employees\EmployeeController;
use App\Modules\HRIS\Leave\LeaveController;
use App\Modules\HRIS\Offices\OfficeController;
use App\Modules\HRIS\Payroll\PayrollController;
use App\Modules\HRIS\Performance\PerformanceController;
use App\Modules\HRIS\Recruitment\RecruitmentController;
use App\Modules\HRIS\Shift\ShiftController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class Page
{
    private const LEGACY=['employees'=>EmployeeController::class,'attendance'=>AttendanceController::class,'shifts'=>ShiftController::class,
        'leave'=>LeaveController::class,'recruitment'=>RecruitmentController::class,'payroll'=>PayrollController::class,'performance'=>PerformanceController::class];

    private const SYSTEM_FIELDS=[
        'users'=>['name'=>'text','email'=>'email','role_id'=>'ref:roles','employee_id'=>'optional:employees','shift_template_id'=>'optional:shift-templates','department'=>'optional-text','active'=>'bool','password'=>'password'],
        'roles'=>['name'=>'text'],'menus'=>['name'=>'text','sort_order'=>'money','enabled'=>'bool'],
        'permissions'=>['grants'=>'matrix'],
        'workflows'=>['type'=>'enum:leave,corrections,purchase-requests,reimbursements,payslip-locks','name'=>'optional-text','priority'=>'optional-money','enabled'=>'bool',
            'category_id'=>'optional:reimbursement-categories','min_amount'=>'optional-money','max_amount'=>'optional-money','department_id'=>'optional:departments',
            'office_id'=>'optional:offices','position_id'=>'optional:positions','steps'=>'steps'],
        'settings'=>['key'=>'text','value'=>'value','enabled'=>'bool'],'company'=>['key'=>'enum:company_name,company_logo','value'=>'value','enabled'=>'bool'],
    ];

    private function rows(Request $r,string $key)
    {
        if($key==='attendance') return app(\App\Modules\HRIS\Attendance\AttendanceReport::class)->rows($r);
        if($key==='claims') return app(\Tea\ERP\FieldClaims::class)->rows($r);
        if($key==='shift-templates') return app(\App\Modules\HRIS\Shift\ShiftTemplates::class)->index($r);
        if($key==='offices') return app(OfficeController::class)->index($r);
        if($key==='payslip-locks') return app(\App\Modules\HRIS\Payroll\PayslipLocks::class)->index($r);
        if($key==='permit-categories') return app(\App\Modules\HRIS\Leave\PermitCategories::class)->index($r);
        if($key==='holidays') return app(\App\Modules\HRIS\Holidays\Holidays::class)->index($r);
        if(isset(self::LEGACY[$key])) return app(self::LEGACY[$key])->index($r);
        if(in_array($key,array_merge(Catalog::CONTROL,['activity','inbox']))) return app(Administration::class)->rows($r,$key);
        if(isset(\App\Modules\HRIS\Organization\Masters::FIELDS[$key])) return app(\App\Modules\HRIS\Organization\Masters::class)->index($r,$key);
        if($key==='reimbursement-categories') return app(\App\Modules\HRIS\Reimbursement\Categories::class)->index($r);
        if($key==='leave-types') return app(\App\Modules\HRIS\Leave\LeaveTypes::class)->index($r);
        if($key==='balances') return app(\App\Modules\HRIS\Leave\BalanceAdmin::class)->index($r)['rows'];
        if($key==='delegations') return app(\App\Core\Approval\Delegations::class)->index($r);
        if($key==='access-overrides') return app(Overrides::class)->index($r);
        if(in_array($key,['reimbursements','reimbursement-payments'],true)) return \App\Modules\HRIS\Reimbursement\Reimbursements::report($r,$key);
        return app(Registers::class)->listing($r,$key);
    }

    public function show(Request $r,string $key)
    {
        Access::check($r,$key);
        if($key==='erp-overview'){
            $cards=[];
            foreach(['products'=>'products','warehouses'=>'warehouses','purchase-requests'=>'purchase_requests','sales-orders'=>'sales_orders','assets'=>'assets','journal'=>'journal'] as $menu=>$table){
                $access=$r->attributes->get('menus')[$menu] ?? null;
                if(!$access) continue;
                $query=DB::table($table);
                if($menu==='purchase-requests' && !$access['all']) $query->where('requester_id',$r->user()->id);
                $cards[]=['key'=>$menu,'label'=>$access['name'],'count'=>$query->count()];
            }
            return ['cards'=>$cards];
        }
        if($key==='personal'){
            return ['employee'=>DB::table('employees')->find($r->user()->employee_id),
                'last_login'=>DB::table('accounts')->where('id',$r->user()->id)->value('last_login_at')];
        }
        if($key==='claims') return ['rows'=>$this->rows($r,$key)];
        if(in_array($key,['reimbursements','reimbursement-payments','organization'],true)) return ['rows'=>[],'fields'=>[],'options'=>$this->filters($r,$key)];
        if($key==='balances') return ['rows'=>[],'fields'=>[],'options'=>['departments'=>$this->options($r,'departments',$key),
            'types'=>DB::table('leave_types')->where('deducts_balance',true)->orderBy('name')->get(['id','name','default_days','active']),'employees'=>$this->options($r,'employees',$key)]];
        $fields=($key==='leave-types' ? \App\Modules\HRIS\Leave\LeaveTypes::FIELDS : null) ?? \App\Modules\HRIS\Organization\Masters::FIELDS[$key] ?? Registers::forms()[$key] ?? self::SYSTEM_FIELDS[$key]
            ?? match($key){'offices'=>OfficeController::FIELDS,'shift-templates'=>\App\Modules\HRIS\Shift\ShiftTemplates::FIELDS,
                'reimbursement-categories'=>\App\Modules\HRIS\Reimbursement\Categories::FIELDS,'delegations'=>\App\Core\Approval\Delegations::FIELDS,
                'access-overrides'=>Overrides::FIELDS,'leave-types'=>\App\Modules\HRIS\Leave\LeaveTypes::FIELDS,
                'permit-categories'=>\App\Modules\HRIS\Leave\PermitCategories::FIELDS,default=>[]};
        if($key==='holidays') return ['rows'=>$this->rows($r,$key),'fields'=>[],'options'=>['departments'=>$this->options($r,'departments',$key),
            'offices'=>$this->options($r,'offices',$key),'positions'=>$this->options($r,'positions',$key),
            'employees'=>DB::table('employees')->orderBy('name')->get(['id',DB::raw("name || ' · ' || code as label")]),'kinds'=>\App\Modules\HRIS\Holidays\Holidays::KINDS]];
        if($key==='delegations' && Scope::of($r,'delegations')!=='all') unset($fields['account_id']);
        if($key==='purchase-orders') $fields['offer_id']='optional:offers';
        $data=['rows'=>$this->rows($r,$key),'fields'=>$fields,'options'=>[]];
        $actions=$r->attributes->get('menus')[$key]['actions'];
        $data['immutable']=isset(\Tea\ERP\ProjectCatalog::FORMS[$key]) && !in_array($key,\Tea\ERP\ProjectCatalog::EDITABLE,true);
        if($key==='assets'){
            $last=DB::table('tool_movements')->selectRaw('MAX(id)')->groupBy('asset_id');
            $custody=DB::table('tool_movements as m')->join('employees as e','e.id','=','m.employee_id')->join('projects as p','p.id','=','m.project_id')
                ->whereIn('m.id',$last)->where('m.kind','Pinjam')->get(['m.asset_id','e.name as holder','p.reference as project'])->keyBy('asset_id');
            foreach($data['rows'] as $row){
                $row->holder=$custody->get($row->id)->holder ?? null;
                $row->project=$custody->get($row->id)->project ?? null;
            }
        }
        if($key==='sales-orders' && isset($r->attributes->get('menus')['projects'])){
            $projectIds=DB::table('projects')->pluck('id','sales_order_id');
            foreach($data['rows'] as $row) $row->linked_project=$projectIds->get($row->id);
        }
        if($key==='purchase-orders') foreach($data['rows'] as $row){
            $balance=\Tea\ERP\ProjectBooks::purchase($row->id);
            foreach(['ordered','received','awaiting','order_value','deposit','invoiced','paid','advance_balance','payable','refund_due'] as $field) $row->$field=$balance[$field];
            $row->due_date=$balance['next_due'];
        }
        if(!array_intersect($actions,['create','edit'])) return $data;
        foreach($fields as $type){
            if(!str_starts_with($type,'ref:') && !str_starts_with($type,'optional:')) continue;
            $ref=explode(':',$type)[1]; $data['options'][$ref]=$this->options($r,$ref,$key);
        }
        if($key==='permissions'){
            $known=DB::table('permissions')->get(['menu_id','action'])->groupBy('menu_id');
            $data['options']['menus']=DB::table('menus')->orderBy('sort_order')->orderBy('id')->get(['id','code','name','section','group_name'])
                ->map(fn($m)=>(array)$m+['actions'=>array_values(array_intersect(Catalog::ALL_ACTIONS,$known->get($m->id,collect())->pluck('action')->all()))]);
            $data['options']['actions']=Catalog::ALL_ACTIONS;
            $data['options']['scopes']=['own'=>'Milik sendiri','team'=>'Bawahan langsung','department'=>'Departemen','all'=>'Seluruh data'];
        }
        if($key==='access-overrides') $data['options']['actions']=Catalog::ALL_ACTIONS;
        if($key==='workflows'){
            $data['options']['roles']=$this->options($r,'roles',$key);
            $data['options']['accounts']=DB::table('accounts')->where('active',true)->whereNull('deleted_at')->orderBy('email')->get(['id','email as label']);
            $data['options']['positions']=$this->options($r,'positions',$key);
            $data['options']['employees']=DB::table('employees')->orderBy('name')->get(['id',DB::raw("name || ' · ' || code as label")]);
        }
        if(($key==='employees' && array_intersect(['create','edit'],$actions)) || (in_array($key,['shifts','payroll','performance']) && array_intersect(['create','edit'],$actions))) $data['options']['employees']=$this->options($r,'employees',$key);
        if(in_array($key,['employees','shifts'])) $data['options']['templates']=DB::table('shift_templates')->orderBy('name')->get(['id','name']);
        if($key==='employees'){
            $data['options']['departments']=$this->options($r,'departments',$key);
            $data['options']['positions']=$this->options($r,'positions',$key);
        }
        if($key==='employees') $data['options']['offices']=DB::table('offices')->orderBy('name')
            ->get(['id','name','active'])->map(fn($o)=>['id'=>$o->id,'label'=>$o->name.($o->active?'':' (nonaktif)')]);
        if($key==='leave' && in_array('create',$actions)){
            $types=DB::table('leave_types')->where('active',true)->orderBy('name')->get(['id','name','kind','deducts_balance','count_basis','description']);
            // leave_types stays a list of names for older app builds; leave_type_details tells leave and permits apart.
            $data['options']['leave_types']=$types->pluck('name');
            $data['options']['leave_type_details']=$types->map(fn($t)=>['name'=>$t->name,'kind'=>$t->kind ?? 'leave','deducts_balance'=>(bool)$t->deducts_balance,
                'count_basis'=>$t->count_basis,'description'=>$t->description])->values();
            $data['options']['permit_categories']=\App\Modules\HRIS\Leave\PermitCategories::options();
        }
        return $data;
    }

    private function options(Request $r,string $ref,string $key)
    {
        if($ref==='offers') return DB::table('offers as o')->join('products as p','p.id','=','o.product_id')->join('suppliers as s','s.id','=','o.supplier_id')->get(['o.*','p.name as product','s.name as vendor'])
            ->map(fn($o)=>['id'=>$o->id,'label'=>$o->product.' · '.$o->vendor.' · Rp'.$o->unit_price.'/'.$o->purchase_unit.' ('.$o->conversion.') · '.$o->lead_days.' hari']);
        if($ref==='shift-templates') return DB::table('shift_templates')->orderBy('name')->get(['id','name as label']);
        if($ref==='roles') return DB::table('roles')->orderBy('name')->get(['id','name as label']);
        if(in_array($ref,['departments','positions','org-levels'],true)){
            $table=str_replace('-','_',$ref);
            return DB::table($table)->orderBy($ref==='org-levels'?'rank':'name')->get(['id','name','active'])
                ->map(fn($o)=>['id'=>$o->id,'label'=>$o->name.($o->active?'':' (nonaktif)')]);
        }
        if($ref==='reimbursement-categories') return DB::table('reimbursement_categories')->whereNull('deleted_at')->orderBy('name')->get(['id','name','active'])
            ->map(fn($o)=>['id'=>$o->id,'label'=>$o->name.($o->active?'':' (nonaktif)')]);
        if($ref==='offices') return DB::table('offices')->orderBy('name')->get(['id','name as label']);
        if($ref==='accounts') return DB::table('accounts')->where('active',true)->whereNull('deleted_at')->orderBy('email')->get(['id',DB::raw("coalesce(name, email) || ' · ' || email as label")]);
        if($ref==='menus') return DB::table('menus')->orderBy('sort_order')->orderBy('id')->get(['id',DB::raw("section || ' · ' || name as label")]);
        $query=DB::table(Registers::table($ref));
        if($ref==='employees' && in_array($key,['employees','shifts','payroll','performance','balances'])) Scope::apply($query,'id',$r,$key);
        if($ref==='shifts') return $query->where('employee_id',$r->user()->employee_id)->orderByDesc('work_date')->get(['id','label','work_date'])
            ->map(fn($s)=>['id'=>$s->id,'label'=>$s->work_date.' · '.$s->label]);
        if($ref==='purchase-requests') return $query->where('status','Disetujui')->orderByDesc('id')->get(['id','reason as label']);
        if(in_array($ref,['purchase-orders','sales-orders','assignments'])) return $query->orderBy('reference')->get(['id','reference as label']);
        if(in_array($ref,['contract-terms','stages'])) return $query->join('projects','projects.id','=',Registers::table($ref).'.project_id')
            ->orderBy('projects.reference')->get([Registers::table($ref).'.id','projects.reference',Registers::table($ref).'.name'])->map(fn($v)=>['id'=>$v->id,'label'=>$v->reference.' · '.$v->name]);
        return $query->orderBy('name')->get(['id','name as label']);
    }

    /** Filter choices for the reimbursement and organisation pages. */
    private function filters(Request $r,string $key): array
    {
        if($key==='organization') return ['departments'=>$this->options($r,'departments',$key),'positions'=>$this->options($r,'positions',$key),
            'offices'=>$this->options($r,'offices',$key),'employees'=>DB::table('employees')->orderBy('name')->get(['id',DB::raw("name || ' · ' || code as label")])];
        return ['categories'=>$this->options($r,'reimbursement-categories',$key),'departments'=>$this->options($r,'departments',$key),
            'statuses'=>\App\Modules\HRIS\Reimbursement\Reimbursements::LABELS];
    }

    public function output(Request $r,string $key,string $action)
    {
        Access::check($r,$key,$action);
        abort_if(in_array($key,['dashboard','personal','erp-overview']),404);
        return $this->rows($r,$key);
    }
}

