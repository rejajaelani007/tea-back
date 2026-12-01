<?php

namespace App\Modules\HRIS\Leave;

use App\Core\Authorization\Access;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Leave types and their balance rules, managed by HR from the portal. */
class LeaveTypes
{
    // kind "permit" marks personal permits: a category and a photo are required and a few hours may be requested.
    public const FIELDS=['name'=>'text','kind'=>'enum:leave,permit','deducts_balance'=>'bool','default_days'=>'optional-money','count_basis'=>'enum:workdays,calendar',
        'allow_negative'=>'bool','max_days_per_request'=>'optional-money','description'=>'optional-text','active'=>'bool'];

    public function index(Request $r)
    {
        Access::check($r,'leave-types');
        return DB::table('leave_types')->orderBy('name')->get()->each(function($type){
            $type->usage=DB::table('leave_requests')->where('leave_type_id',$type->id)->orWhere(fn($q)=>$q->whereNull('leave_type_id')->where('type',$type->name))->count();
        });
    }

    public function save(Request $r,?int $id=null)
    {
        Access::check($r,'leave-types',$id?'edit':'create');
        $old=$id ? DB::table('leave_types')->where('id',$id)->lockForUpdate()->first() : null;
        abort_if($id && !$old,404);
        foreach(['default_days','max_days_per_request','description'] as $field) if($r->input($field)==='') $r->merge([$field=>null]);
        $r->merge(['kind'=>$r->input('kind') ?: ($old->kind ?? 'leave')]);
        $data=$r->validate(['name'=>['required','string','max:100',Rule::unique('leave_types','name')->ignore($id)],'kind'=>'required|in:leave,permit','deducts_balance'=>'required|boolean',
            'default_days'=>'nullable|integer|between:0,366','count_basis'=>'required|in:workdays,calendar','allow_negative'=>'required|boolean',
            'max_days_per_request'=>'nullable|integer|between:1,366','description'=>'nullable|string|max:500','active'=>'required|boolean']);
        // PostgreSQL rejects integers for boolean columns.
        foreach(['deducts_balance','allow_negative','active'] as $flag) $data[$flag]=filter_var($data[$flag],FILTER_VALIDATE_BOOLEAN);
        if($id){
            DB::table('leave_types')->where('id',$id)->update($data);
            // Requests store the type name; renaming keeps their label in step with the master.
            if($old->name!==$data['name']) DB::table('leave_requests')->where('leave_type_id',$id)->orWhere(fn($q)=>$q->whereNull('leave_type_id')->where('type',$old->name))->update(['type'=>$data['name']]);
        } else $id=DB::table('leave_types')->insertGetId($data);
        return DB::table('leave_types')->find($id);
    }

    public function remove(Request $r,int $id)
    {
        Access::check($r,'leave-types','delete');
        $type=DB::table('leave_types')->find($id);
        abort_unless($type,404);
        abort_if(DB::table('leave_requests')->where('leave_type_id',$id)->orWhere('type',$type->name)->exists() || DB::table('balances')->where('leave_type_id',$id)->exists(),
            409,'Jenis cuti sudah dipakai pengajuan atau saldo. Nonaktifkan sebagai gantinya.');
        DB::table('leave_types')->where('id',$id)->delete();
        return response()->noContent();
    }
}
