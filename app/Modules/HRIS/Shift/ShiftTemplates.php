<?php

namespace App\Modules\HRIS\Shift;

use App\Core\Authorization\Access;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ShiftTemplates
{
    public const FIELDS=['name'=>'text','start_time'=>'time','end_time'=>'time','work_days'=>'days','radius_m'=>'positive','clock_in_early'=>'optional-minutes','clock_out_late'=>'optional-minutes'];
    public static function snapshot(object $template): array
    {
        return ['label'=>$template->name,'start_time'=>$template->start_time,'end_time'=>$template->end_time,'radius_m'=>$template->radius_m,
            'shift_template_id'=>$template->id,'clock_in_early'=>$template->clock_in_early,'clock_out_late'=>$template->clock_out_late];
    }
    public function index(Request $r)
    {
        Access::check($r,'shift-templates');
        return DB::table('shift_templates')->orderBy('name')->get();
    }
    public function save(Request $r,?int $id=null)
    {
        Access::check($r,'shift-templates',$id?'edit':'create');
        if($id) abort_unless(DB::table('shift_templates')->find($id),404);
        $data=$r->validate(['name'=>['required','string','max:60',Rule::unique('shift_templates')->ignore($id)],
            'start_time'=>'required|date_format:H:i','end_time'=>'required|date_format:H:i|different:start_time',
            'work_days'=>'required|array|min:1','work_days.*'=>'required|integer|between:1,7|distinct',
            'radius_m'=>'required|integer|between:10,100000','clock_in_early'=>'nullable|integer|between:0,1440','clock_out_late'=>'nullable|integer|between:0,1440']);
        sort($data['work_days']); $data['work_days']=implode(',',$data['work_days']);
        if($id) DB::table('shift_templates')->where('id',$id)->update($data); else $id=DB::table('shift_templates')->insertGetId($data);
        return DB::table('shift_templates')->find($id);
    }
    public function remove(Request $r,int $id)
    {
        Access::check($r,'shift-templates','delete');
        foreach(['employees','shifts'] as $table) abort_if(DB::table($table)->where('shift_template_id',$id)->exists(),409,'Master masih digunakan pada karyawan atau jadwal.');
        abort_unless(DB::table('shift_templates')->where('id',$id)->delete(),404);
        return response()->noContent();
    }
}
