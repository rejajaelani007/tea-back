<?php

namespace App\Modules\HRIS\Offices;

use App\Core\Authorization\Access;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class OfficeController
{
    public const FIELDS=[
        'code'=>'code','name'=>'text','address'=>'optional-text','latitude'=>'latitude','longitude'=>'longitude','active'=>'bool',
    ];

    public function index(Request $r)
    {
        Access::check($r,'offices');
        return DB::table('offices')->orderBy('name')->get()->each(function($office){
            $office->employee_count=DB::table('employees')->where('office_id',$office->id)->count();
        });
    }

    public function save(Request $r,?int $id=null)
    {
        Access::check($r,'offices',$id?'edit':'create');
        if($id) abort_unless(DB::table('offices')->where('id',$id)->exists(),404);
        $data=$r->validate([
            'code'=>['required','string','max:40',Rule::unique('offices','code')->ignore($id)],
            'name'=>'required|string|max:120','address'=>'nullable|string|max:255','active'=>'required|boolean',
            'latitude'=>'required|numeric|between:-90,90','longitude'=>'required|numeric|between:-180,180',
        ]);
        if(!$id) $data['radius_m']=100; // Required by the legacy office schema.
        $data['active'] = (bool) $data['active'];
        if($id) DB::table('offices')->where('id',$id)->update($data); else $id=DB::table('offices')->insertGetId($data);
        return DB::table('offices')->find($id);
    }

    public function remove(Request $r,int $id)
    {
        Access::check($r,'offices','delete');
        abort_unless(DB::table('offices')->where('id',$id)->exists(),404);
        abort_if(DB::table('employees')->where('office_id',$id)->exists(),409,'Kantor masih ditetapkan pada karyawan. Pindahkan karyawan terlebih dahulu.');
        abort_if(DB::table('punches')->where('office_id',$id)->exists(),409,'Kantor memiliki riwayat presensi. Nonaktifkan kantor sebagai gantinya.');
        DB::table('offices')->where('id',$id)->delete();
        return response()->noContent();
    }
}
