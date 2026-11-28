<?php

namespace App\Modules\HRIS\Recruitment;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class RecruitmentController
{
    private const STAGES = ['Lamaran','Seleksi','Wawancara','Penawaran','Diterima'];

    public function index()
    {
        return DB::table('candidates')->orderByDesc('id')->get();
    }

    public function store(Request $r)
    {
        $data = $r->validate(['name'=>'required|string|max:120','position'=>'required|string|max:100']);
        $id = DB::table('candidates')->insertGetId($data);
        return DB::table('candidates')->find($id);
    }

    public function advance(Request $r, int $id)
    {
        $data = $r->validate(['from'=>['required',Rule::in(self::STAGES)]]);
        $next = self::STAGES[array_search($data['from'],self::STAGES,true)+1] ?? null;
        abort_unless($next,422,'Kandidat telah menyelesaikan proses seleksi.');
        $changed = DB::table('candidates')->where('id',$id)->where('stage',$data['from'])->update(['stage'=>$next]);
        abort_unless($changed,409,'Tahap kandidat sudah berubah.');
        return DB::table('candidates')->find($id);
    }
}
