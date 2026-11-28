<?php

namespace App\Modules\HRIS\Organization;

use App\Core\Authorization\Access;
use App\Core\Authorization\Scope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Organisation chart. "people" follows reporting lines (employees.manager_id). "positions" follows the
 * job hierarchy (positions.parent_id) with its holders. Branches load on demand.
 */
class OrganizationController
{
    private const PAGE=200;

    private function people()
    {
        return DB::table('employees as e')->leftJoin('positions as p','p.id','=','e.position_id')->leftJoin('departments as d','d.id','=','e.department_id')
            ->leftJoin('offices as o','o.id','=','e.office_id')
            ->select('e.id','e.code','e.name','e.manager_id','e.position_id','e.department_id','e.office_id',DB::raw('coalesce(p.name, e.position) as position'),
                DB::raw('coalesce(d.name, e.department) as department'),'o.name as office')
            ->selectSub(DB::table('employees as c')->selectRaw('count(*)')->whereColumn('c.manager_id','e.id'),'children');
    }

    private function positions()
    {
        return DB::table('positions as p')->leftJoin('departments as d','d.id','=','p.department_id')->leftJoin('org_levels as l','l.id','=','p.level_id')
            ->select('p.id','p.code','p.name','p.parent_id','p.active','d.name as department','l.name as level','l.rank')
            ->selectSub(DB::table('positions as c')->selectRaw('count(*)')->whereColumn('c.parent_id','p.id'),'children')
            ->selectSub(DB::table('employees as h')->selectRaw('count(*)')->whereColumn('h.position_id','p.id'),'holder_count');
    }

    private function node(object $row,string $mode): array
    {
        if($mode==='people') return ['id'=>$row->id,'title'=>$row->position ?: 'Tanpa jabatan','name'=>$row->name,'code'=>$row->code,
            'department'=>$row->department,'office'=>$row->office,'children'=>(int)$row->children,'photo'=>null,'parent'=>$row->manager_id];
        $holders=DB::table('employees')->where('position_id',$row->id)->orderBy('name')->limit(3)->pluck('name')->all();
        return ['id'=>$row->id,'title'=>$row->name,'name'=>$holders ? implode(', ',$holders).($row->holder_count>3?' +'.($row->holder_count-3):'') : 'Belum terisi',
            'code'=>$row->code,'department'=>$row->department,'level'=>$row->level,'children'=>(int)$row->children,'holders'=>(int)$row->holder_count,
            'active'=>(bool)$row->active,'photo'=>null,'parent'=>$row->parent_id];
    }

    public function tree(Request $r)
    {
        Access::check($r,'organization');
        $d=$r->validate(['mode'=>'nullable|in:people,positions','parent'=>'nullable|integer','offset'=>'nullable|integer|min:0']);
        $mode=$d['mode'] ?? 'people';
        $query=$mode==='people' ? $this->people() : $this->positions();
        $column=$mode==='people' ? 'e.manager_id' : 'p.parent_id';
        if(!empty($d['parent'])) $query->where($column,$d['parent']); else $query->whereNull($column);
        $total=(clone $query)->count();
        $rows=$query->orderBy($mode==='people'?'e.name':'p.name')->offset($d['offset'] ?? 0)->limit(self::PAGE)->get();
        return ['mode'=>$mode,'parent'=>$d['parent'] ?? null,'total'=>$total,'offset'=>$d['offset'] ?? 0,
            'nodes'=>$rows->map(fn($row)=>$this->node($row,$mode))->values()];
    }

    /** Matches with the ancestor path, so the chart can open every branch down to the result. */
    public function search(Request $r)
    {
        Access::check($r,'organization');
        $d=$r->validate(['q'=>'required|string|min:2|max:80','mode'=>'nullable|in:people,positions']);
        $mode=$d['mode'] ?? 'people';
        $term='%'.mb_strtolower($d['q']).'%';
        if($mode==='people') $rows=$this->people()->where(fn($q)=>$q->whereRaw('lower(e.name) like ?',[$term])->orWhereRaw('lower(e.code) like ?',[$term])
            ->orWhereRaw('lower(coalesce(p.name, e.position)) like ?',[$term]))->orderBy('e.name')->limit(20)->get();
        else $rows=$this->positions()->where(fn($q)=>$q->whereRaw('lower(p.name) like ?',[$term])->orWhereRaw('lower(coalesce(p.code, \'\')) like ?',[$term])
            ->orWhereExists(fn($s)=>$s->selectRaw('1')->from('employees as h')->whereColumn('h.position_id','p.id')->whereRaw('lower(h.name) like ?',[$term])))
            ->orderBy('p.name')->limit(20)->get();
        return $rows->map(function($row) use($mode){
            $node=$this->node($row,$mode);
            $node['path']=$this->path($mode,$row->id);
            return $node;
        })->values();
    }

    private function path(string $mode,int $id): array
    {
        $table=$mode==='people'?'employees':'positions'; $column=$mode==='people'?'manager_id':'parent_id';
        $path=[]; $seen=[$id=>true];
        $next=DB::table($table)->where('id',$id)->value($column);
        while($next && !isset($seen[$next]) && count($path)<50){
            array_unshift($path,$next); $seen[$next]=true;
            $next=DB::table($table)->where('id',$next)->value($column);
        }
        return $path;
    }

    public function show(Request $r,int $id)
    {
        Access::check($r,'organization');
        $mode=$r->query('mode')==='positions'?'positions':'people';
        if($mode==='positions'){
            $row=$this->positions()->where('p.id',$id)->first();
            abort_unless($row,404);
            return $this->node($row,$mode)+['description'=>DB::table('positions')->where('id',$id)->value('description'),
                'holders_list'=>DB::table('employees')->where('position_id',$id)->orderBy('name')->get(['id','code','name']),
                'children_list'=>DB::table('positions')->where('parent_id',$id)->orderBy('name')->get(['id','name','code']),'path'=>$this->path($mode,$id)];
        }
        $row=$this->people()->where('e.id',$id)->first();
        abort_unless($row,404);
        $detail=$this->node($row,$mode)+['path'=>$this->path($mode,$id),
            'manager'=>DB::table('employees')->where('id',$row->manager_id)->first(['id','name','code']),
            'reports'=>DB::table('employees')->where('manager_id',$id)->orderBy('name')->limit(self::PAGE)->get(['id','name','code','position']),
            'department_id'=>$row->department_id,'position_id'=>$row->position_id,'office_id'=>$row->office_id];
        // Placement history is personal data; it follows the data scope of the employee directory.
        $detail['history']=Access::can($r,'employees') && Scope::allows($r,'employees',$id) || Access::can($r,'organization','edit')
            ? DB::table('employee_placements as h')->leftJoin('departments as d','d.id','=','h.department_id')->leftJoin('positions as p','p.id','=','h.position_id')
                ->leftJoin('employees as m','m.id','=','h.manager_id')->leftJoin('offices as o','o.id','=','h.office_id')->leftJoin('accounts as a','a.id','=','h.actor_id')
                ->where('h.employee_id',$id)->orderByDesc('h.effective_from')->orderByDesc('h.id')
                ->get(['h.id','h.effective_from','h.effective_to','h.source','h.notes',DB::raw('coalesce(d.name, h.legacy_department) as department'),
                    DB::raw('coalesce(p.name, h.legacy_position) as position'),'m.name as manager','o.name as office',DB::raw('coalesce(a.name, a.email) as actor')])
            : [];
        return $detail;
    }

    /** Employees whose legacy text did not match exactly one master. */
    public function mapping(Request $r)
    {
        Access::check($r,'organization');
        $normal=fn($v)=>mb_strtolower(trim((string)$v));
        $departments=DB::table('departments')->get(['id','name'])->groupBy(fn($m)=>$normal($m->name));
        $positions=DB::table('positions')->get(['id','name'])->groupBy(fn($m)=>$normal($m->name));
        return DB::table('employees')->where(fn($q)=>$q->whereNull('department_id')->orWhereNull('position_id'))->orderBy('name')
            ->get(['id','code','name','department','position','department_id','position_id'])->map(fn($e)=>(array)$e+[
                'department_candidates'=>$e->department_id ? [] : ($departments->get($normal($e->department))?->pluck('id')->all() ?? []),
                'position_candidates'=>$e->position_id ? [] : ($positions->get($normal($e->position))?->pluck('id')->all() ?? []),
            ]);
    }

    public function place(Request $r,int $id)
    {
        Access::check($r,'organization','edit');
        foreach(['manager_id','department_id','position_id','office_id'] as $field) if($r->input($field)==='') $r->merge([$field=>null]);
        $d=$r->validate(['department_id'=>'required|integer|exists:departments,id','position_id'=>'required|integer|exists:positions,id',
            'manager_id'=>'nullable|integer|exists:employees,id','office_id'=>'nullable|integer|exists:offices,id',
            'effective_from'=>'nullable|date_format:Y-m-d','notes'=>'nullable|string|max:500']);
        return DB::transaction(function() use($r,$id,$d){
            $employee=DB::table('employees')->where('id',$id)->lockForUpdate()->first();
            abort_unless($employee,404);
            Placement::guardManager($id,$d['manager_id'] ?? null);
            Placement::apply($employee,['department_id'=>$d['department_id'],'position_id'=>$d['position_id'],'manager_id'=>$d['manager_id'] ?? null,
                'office_id'=>array_key_exists('office_id',$d) ? $d['office_id'] : $employee->office_id],$r->user()->id,'hr',$d['effective_from'] ?? null,$d['notes'] ?? null);
            return $this->show($r,$id);
        });
    }
}
