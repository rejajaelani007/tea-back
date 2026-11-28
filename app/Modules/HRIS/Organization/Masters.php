<?php

namespace App\Modules\HRIS\Organization;

use App\Core\Authorization\Access;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Departments (with divisions as parents), positions (job hierarchy) and configurable levels.
 * Position hierarchy describes jobs. Reporting lines between people live on employees.manager_id.
 */
class Masters
{
    public const FIELDS=[
        'departments'=>['code'=>'optional-text','name'=>'text','parent_id'=>'optional:departments','description'=>'optional-text','active'=>'bool'],
        'positions'=>['code'=>'optional-text','name'=>'text','level_id'=>'optional:org-levels','parent_id'=>'optional:positions','department_id'=>'optional:departments',
            'role_id'=>'optional:roles','description'=>'optional-text','active'=>'bool'],
        'org-levels'=>['name'=>'text','rank'=>'positive','description'=>'optional-text','active'=>'bool'],
    ];
    private const TABLES=['departments'=>'departments','positions'=>'positions','org-levels'=>'org_levels'];

    public function index(Request $r,string $key)
    {
        Access::check($r,$key);
        return match($key){
            'departments'=>DB::table('departments as d')->leftJoin('departments as p','p.id','=','d.parent_id')->orderBy('d.name')
                ->get(['d.*','p.name as parent_name'])->each(function($d){
                    $d->employee_count=DB::table('employees')->where('department_id',$d->id)->count();
                }),
            'positions'=>DB::table('positions as p')->leftJoin('positions as up','up.id','=','p.parent_id')->leftJoin('departments as d','d.id','=','p.department_id')
                ->leftJoin('org_levels as l','l.id','=','p.level_id')->leftJoin('roles as r','r.id','=','p.role_id')->orderBy('l.rank')->orderBy('p.name')
                ->get(['p.*','up.name as parent_name','d.name as department_name','l.name as level_name','r.name as role_name'])->each(function($p){
                    $p->holder_count=DB::table('employees')->where('position_id',$p->id)->count();
                }),
            default=>DB::table('org_levels')->orderBy('rank')->get()->each(function($l){
                $l->position_count=DB::table('positions')->where('level_id',$l->id)->count();
            }),
        };
    }

    public function save(Request $r,string $key,?int $id=null)
    {
        Access::check($r,$key,$id?'edit':'create');
        $table=self::TABLES[$key];
        $old=$id ? DB::table($table)->where('id',$id)->lockForUpdate()->first() : null;
        abort_if($id && !$old,404);
        foreach(['code','description','parent_id','level_id','department_id','role_id'] as $field) if($r->has($field) && $r->input($field)==='') $r->merge([$field=>null]);
        if($r->filled('code')) $r->merge(['code'=>strtoupper(trim($r->input('code')))]);
        $rules=['name'=>['required','string','max:120',Rule::unique($table,'name')->ignore($id)],'description'=>'nullable|string|max:500','active'=>'required|boolean'];
        if($key==='org-levels') $rules['rank']=['required','integer','between:1,99',Rule::unique('org_levels','rank')->ignore($id)];
        else {
            $rules['code']=['nullable','string','max:40','regex:/^[A-Z0-9\-\.]+$/',Rule::unique($table,'code')->ignore($id)];
            $rules['parent_id']=['nullable','integer',Rule::exists($table,'id')];
        }
        if($key==='positions') $rules+=['level_id'=>'nullable|integer|exists:org_levels,id','department_id'=>'nullable|integer|exists:departments,id','role_id'=>'nullable|integer|exists:roles,id'];
        $data=$r->validate($rules);
        $data['active'] = (bool) $data['active'];
        if(isset($data['parent_id'])) $this->guardCycle($table,$id,$data['parent_id']);
        if($key==='positions' && ($data['role_id'] ?? null)!=($old->role_id ?? null) && ($data['role_id'] ?? null)){
            $role=DB::table('roles')->find($data['role_id']);
            abort_unless($r->user()->is_root || (Access::can($r,'permissions','edit') && !$role->is_root),403,
                'Menghubungkan role ke jabatan memerlukan izin Permission Management.');
        }
        if($id){
            DB::table($table)->where('id',$id)->update($data);
            // Keep the legacy text columns readable for reports and older clients.
            if($key!=='org-levels' && $old->name!==$data['name']){
                $column=$key==='departments'?'department':'position';
                DB::table('employees')->where($column.'_id',$id)->update([$column=>$data['name']]);
                DB::table('employees')->whereNull($column.'_id')->where($column,$old->name)->update([$column=>$data['name']]);
            }
        } else $id=DB::table($table)->insertGetId($data);
        return DB::table($table)->find($id);
    }

    private function guardCycle(string $table,?int $id,int $parent): void
    {
        abort_if($id && $parent==$id,422,'Induk tidak boleh dirinya sendiri.');
        $seen=[]; $next=$parent;
        while($next){
            abort_if($next==$id || isset($seen[$next]),422,'Hubungan induk membentuk siklus.');
            $seen[$next]=true;
            $next=DB::table($table)->where('id',$next)->value('parent_id');
        }
    }

    public function remove(Request $r,string $key,int $id)
    {
        Access::check($r,$key,'delete');
        $table=self::TABLES[$key];
        $row=DB::table($table)->find($id);
        abort_unless($row,404);
        $used=match($key){
            'departments'=>DB::table('employees')->where('department_id',$id)->orWhere(fn($q)=>$q->whereNull('department_id')->where('department',$row->name))->exists()
                || DB::table('departments')->where('parent_id',$id)->exists() || DB::table('positions')->where('department_id',$id)->exists()
                || DB::table('employee_placements')->where('department_id',$id)->exists() || DB::table('approval_workflows')->where('department_id',$id)->exists(),
            'positions'=>DB::table('employees')->where('position_id',$id)->orWhere(fn($q)=>$q->whereNull('position_id')->where('position',$row->name))->exists()
                || DB::table('positions')->where('parent_id',$id)->exists() || DB::table('employee_placements')->where('position_id',$id)->exists()
                || DB::table('approval_workflows')->where('position_id',$id)->exists() || DB::table('approval_targets')->where('position_id',$id)->exists(),
            default=>DB::table('positions')->where('level_id',$id)->exists(),
        };
        abort_if($used,409,'Data masih digunakan atau memiliki riwayat. Nonaktifkan sebagai gantinya.');
        DB::table($table)->where('id',$id)->delete();
        return response()->noContent();
    }
}
