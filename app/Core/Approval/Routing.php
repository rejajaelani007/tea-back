<?php

namespace App\Core\Approval;

use App\Core\Authorization\Access;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Chooses the approval rule for a request and resolves the approvers of each step.
 *
 * Rules of one type are evaluated by ascending priority, then id. The first enabled rule whose
 * conditions all match wins. Empty conditions match everything. A department condition also covers
 * its sub-departments. Categories flagged for special approval only match rules naming them.
 */
class Routing
{
    public const MAX_CHAIN = 10;

    /** Organisation facts used by conditions and stored in the snapshot. */
    public static function context(?int $employeeId,array $extra=[]): array
    {
        $employee=$employeeId ? DB::table('employees as e')->leftJoin('departments as d','d.id','=','e.department_id')
            ->leftJoin('positions as p','p.id','=','e.position_id')->leftJoin('offices as o','o.id','=','e.office_id')
            ->where('e.id',$employeeId)->first(['e.id','e.name','e.code','e.department_id','e.position_id','e.office_id','e.manager_id',
                'e.department','e.position','d.name as department_name','p.name as position_name','o.name as office_name']) : null;
        $chain=[];
        $seen=[$employeeId=>true];
        $next=$employee->manager_id ?? null;
        while($next && !isset($seen[$next]) && count($chain)<self::MAX_CHAIN){
            $seen[$next]=true;
            $boss=DB::table('employees')->where('id',$next)->first(['id','name','position','manager_id']);
            if(!$boss) break;
            $account=DB::table('accounts')->where('employee_id',$boss->id)->whereNull('deleted_at')->first(['id','email','active']);
            $chain[]=['employee_id'=>$boss->id,'name'=>$boss->name,'position'=>$boss->position,'account_id'=>$account->id ?? null,'active'=>(bool)($account->active ?? false)];
            $next=$boss->manager_id;
        }
        $departments=[];
        $dept=$employee->department_id ?? null;
        while($dept && !in_array($dept,$departments,true) && count($departments)<20){
            $departments[]=$dept;
            $dept=DB::table('departments')->where('id',$dept)->value('parent_id');
        }
        return $extra+['employee_id'=>$employee->id ?? null,'name'=>$employee->name ?? null,'code'=>$employee->code ?? null,
            'department_id'=>$employee->department_id ?? null,'department'=>$employee->department_name ?? ($employee->department ?? null),
            'department_path'=>$departments,'position_id'=>$employee->position_id ?? null,'position'=>$employee->position_name ?? ($employee->position ?? null),
            'office_id'=>$employee->office_id ?? null,'office'=>$employee->office_name ?? null,'manager_chain'=>$chain];
    }

    public static function match(string $type,array $ctx): ?object
    {
        $special=!empty($ctx['category_id']) && DB::table('reimbursement_categories')->where('id',$ctx['category_id'])->value('special_approval');
        $rules=DB::table('approval_workflows')->where('type',$type)->where('enabled',true)->orderBy('priority')->orderBy('id')->get();
        foreach($rules as $rule){
            if($type!=='reimbursements') return $rule;
            if($special && $rule->category_id!=$ctx['category_id']) continue;
            if($rule->category_id && $rule->category_id!=($ctx['category_id'] ?? null)) continue;
            if($rule->min_amount!==null && ($ctx['amount'] ?? 0)<$rule->min_amount) continue;
            if($rule->max_amount!==null && ($ctx['amount'] ?? 0)>$rule->max_amount) continue;
            if($rule->department_id && !in_array($rule->department_id,$ctx['department_path'] ?? [])) continue;
            if($rule->office_id && $rule->office_id!=($ctx['office_id'] ?? null)) continue;
            if($rule->position_id && $rule->position_id!=($ctx['position_id'] ?? null)) continue;
            return $rule;
        }
        return null;
    }

    /** Accounts that may decide $type: active, not the requester, with approve permission and the inbox. */
    public static function eligible(string $type,Collection $ids,?int $requester): Collection
    {
        $ids=$ids->filter()->unique()->values();
        if($ids->isEmpty()) return collect();
        return DB::table('accounts as a')->join('roles','roles.id','=','a.role_id')->whereIn('a.id',$ids)->whereNull('a.deleted_at')
            ->where('a.active',true)->when($requester,fn($q)=>$q->where('a.id','!=',$requester))
            ->get(['a.id','a.email','a.name','a.role_id','a.employee_id','roles.is_root'])
            ->filter(function($account) use($type){
                $menus=Access::menus($account);
                return in_array('approve',$menus[$type]['actions'] ?? [],true) && isset($menus['inbox']);
            })->values();
    }

    /**
     * Resolves every step of $workflow. Returns [steps, problems]. A required step without an eligible
     * approver is a problem. An optional step without approvers is skipped.
     */
    public static function resolve(string $type,object $workflow,array $ctx,?int $requester): array
    {
        $steps=[]; $problems=[];
        foreach(DB::table('approval_workflow_steps')->where('workflow_id',$workflow->id)->orderBy('level')->get() as $step){
            $targets=DB::table('approval_targets')->where('step_id',$step->id)->get();
            $sources=[];
            foreach($targets->pluck('account_id')->filter() as $id) $sources[$id]='Akun';
            if($roles=$targets->pluck('role_id')->filter()->all())
                foreach(DB::table('accounts')->whereIn('role_id',$roles)->pluck('id') as $id) $sources[$id] ??= 'Role';
            if($positions=$targets->pluck('position_id')->filter()->all())
                foreach(DB::table('accounts as a')->join('employees as e','e.id','=','a.employee_id')->whereIn('e.position_id',$positions)->pluck('a.id') as $id) $sources[$id] ??= 'Jabatan';
            $level=max((int)$step->manager_level,$step->manager ? 1 : 0);
            if($level){
                $boss=$ctx['manager_chain'][$level-1] ?? null;
                if($boss && $boss['account_id']) $sources[$boss['account_id']] ??= $level===1 ? 'Atasan langsung' : 'Atasan tingkat '.$level;
            }
            $approvers=self::eligible($type,collect(array_keys($sources)),$requester);
            $fallback=false;
            if($approvers->isEmpty() && ($step->fallback_account_id || $step->fallback_role_id)){
                $ids=collect([$step->fallback_account_id]);
                if($step->fallback_role_id) $ids=$ids->merge(DB::table('accounts')->where('role_id',$step->fallback_role_id)->pluck('id'));
                $approvers=self::eligible($type,$ids,$requester);
                $fallback=true;
            }
            $label=$step->name ?: 'Level '.$step->level;
            $required=(bool)($step->required ?? true);
            if($approvers->isEmpty() && $required) $problems[]="Tahap {$step->level} ({$label}) belum memiliki approver aktif dengan izin yang sesuai.";
            $steps[]=['level'=>$step->level,'name'=>$label,'mode'=>$step->mode,'required'=>$required,'skipped'=>$approvers->isEmpty(),
                'approvers'=>$approvers->map(fn($a)=>['account_id'=>$a->id,'email'=>$a->email,'name'=>$a->name ?: $a->email,
                    'source'=>$fallback ? 'Fallback' : ($sources[$a->id] ?? 'Akun')])->values()->all()];
        }
        if(!$steps) $problems[]='Tambahkan minimal satu level approval.';
        return [$steps,$problems];
    }

    /** Explains which rule and approvers would apply, without creating anything. */
    public static function preview(string $type,array $ctx,?int $requester=null): array
    {
        $rule=self::match($type,$ctx);
        if(!$rule) return ['rule'=>null,'steps'=>[],'problems'=>['Tidak ada aturan aktif yang cocok. Tambahkan aturan umum tanpa syarat sebagai cadangan.'],'context'=>$ctx];
        [$steps,$problems]=self::resolve($type,$rule,$ctx,$requester);
        return ['rule'=>['id'=>$rule->id,'name'=>$rule->name,'priority'=>$rule->priority],'steps'=>$steps,'problems'=>$problems,'context'=>$ctx];
    }

    /** Active delegators whose tasks $account may decide today. */
    public static function delegators(int $account): array
    {
        $today=now(config('hris.timezone'))->toDateString();
        return DB::table('approval_delegations as d')->join('accounts as a','a.id','=','d.delegate_id')->where('d.delegate_id',$account)
            ->where('d.active',true)->where('d.starts_on','<=',$today)->where('d.ends_on','>=',$today)
            ->where('a.active',true)->whereNull('a.deleted_at')->pluck('d.account_id')->all();
    }

    public static function delegates(array $accounts): array
    {
        $today=now(config('hris.timezone'))->toDateString();
        return DB::table('approval_delegations')->whereIn('account_id',$accounts)->where('active',true)
            ->where('starts_on','<=',$today)->where('ends_on','>=',$today)->pluck('delegate_id')->all();
    }
}
