<?php

namespace App\Modules\HRIS\Employees;

use App\Core\Authorization\Scope;
use App\Modules\HRIS\Organization\Placement;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class EmployeeController
{
    public function index(Request $r)
    {
        $query=DB::table('employees')->leftJoin('offices','offices.id','=','employees.office_id')->select('employees.*','offices.name as office_name');
        return Scope::apply($query,'employees.id',$r,'employees')->orderBy('employees.name')->get()->each(function($row){
            $row->photo_url=\App\Core\Authentication\Profile::photoUrl($row->id,$row->photo_path ?? null);
            unset($row->photo_path);
        });
    }

    /** Resolves a master id from the id or, for older clients, from the text name. */
    private function master(string $table,?int $id,?string $name): array
    {
        if($id) return [$id,DB::table($table)->where('id',$id)->value('name')];
        $name=trim((string)$name);
        $matches=DB::table($table)->whereRaw('lower(name) = ?',[mb_strtolower($name)])->pluck('id');
        if($matches->count()===1) return [$matches->first(),DB::table($table)->where('id',$matches->first())->value('name')];
        if($matches->isEmpty()) return [DB::table($table)->insertGetId(['name'=>$name]),$name];
        return [null,$name];
    }

    public function save(Request $r, ?int $id = null)
    {
        if ($id !== null) {
            abort_unless(Scope::allows($r,'employees',$id),403);
            abort_unless(DB::table('employees')->where('id',$id)->exists(),404);
        }
        foreach(['department_id','position_id','manager_id','office_id','shift_template_id','phone','address','birth_date','gender'] as $field) if($r->input($field)==='') $r->merge([$field=>null]);
        $unique = Rule::unique('employees','code');
        if ($id !== null) {
            $unique->ignore($id);
        }
        $data = $r->validate(['code'=>['required','string','max:40',$unique],'name'=>'required|string|max:120',
            'department'=>'required_without:department_id|nullable|string|max:100','position'=>'required_without:position_id|nullable|string|max:100',
            'department_id'=>'nullable|integer|exists:departments,id','position_id'=>'nullable|integer|exists:positions,id',
            'contract_type'=>'required|in:Tetap,PKWT','contract_start'=>'required|date_format:Y-m-d',
            'shift_template_id'=>'sometimes|nullable|integer|exists:shift_templates,id','manager_id'=>'sometimes|nullable|integer|exists:employees,id','office_id'=>'sometimes|nullable|integer|exists:offices,id','contract_end'=>'nullable|required_if:contract_type,PKWT|date_format:Y-m-d|after_or_equal:contract_start',
            // Personal details HR keeps; the employee may also update phone and address from their profile.
            'phone'=>['sometimes','nullable','string','max:30','regex:/^\+?[0-9 ()\-]{6,30}$/'],'address'=>'sometimes|nullable|string|max:500',
            'birth_date'=>'sometimes|nullable|date_format:Y-m-d|before:today','gender'=>'sometimes|nullable|in:Laki-laki,Perempuan'],
            ['phone.regex'=>'Nomor telepon hanya boleh berisi angka, spasi, tanda +, - atau kurung.','birth_date.before'=>'Tanggal lahir harus sebelum hari ini.']);
        return DB::transaction(function() use($r,$id,$data){
            if(array_key_exists('manager_id',$data) && $id) Placement::guardManager($id,$data['manager_id']);
            [$data['department_id'],$data['department']]=$this->master('departments',$data['department_id'] ?? null,$data['department'] ?? null);
            [$data['position_id'],$data['position']]=$this->master('positions',$data['position_id'] ?? null,$data['position'] ?? null);
            if ($data['contract_type'] === 'Tetap') {
                $data['contract_end'] = null;
            }
            $placement=array_intersect_key($data,array_flip(['department_id','position_id','manager_id','office_id']));
            $profile=array_diff_key($data,$placement);
            if ($id === null) {
                if(!array_key_exists('manager_id',$data)) $placement['manager_id']=$r->user()->employee_id;
                // New employees join the first active office unless HR chooses one.
                if(empty($placement['office_id'])) $placement['office_id']=DB::table('offices')->where('active',true)->orderBy('id')->value('id');
                $id = DB::table('employees')->insertGetId($profile+$placement);
                $employee=(object)['id'=>$id];
                Placement::apply($employee,$placement,$r->user()->id,'hr',$data['contract_start']);
            } else {
                DB::table('employees')->where('id',$id)->update($profile);
                Placement::apply(DB::table('employees')->where('id',$id)->lockForUpdate()->first(),$placement,$r->user()->id,'hr');
            }
            return DB::table('employees')->find($id);
        });
    }

    public function remove(Request $r,int $id)
    {
        abort_unless(Scope::allows($r,'employees',$id),403);
        try {
            // The employee's own placement history goes with the profile. Any other reference
            // (transactions, accounts, reports or another employee's history) keeps the profile.
            DB::transaction(function() use($id){
                DB::table('employee_placements')->where('employee_id',$id)->delete();
                abort_unless(DB::table('employees')->where('id',$id)->delete(),404);
            });
        }
        catch(\Illuminate\Database\QueryException $e){
            if(str_starts_with((string)$e->getCode(),'23')) abort(409,'Karyawan memiliki transaksi atau akun terkait.');
            throw $e;
        }
        return response()->noContent();
    }
}
