<?php

namespace App\Modules\HRIS\Reimbursement;

use App\Core\Authorization\Access;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Master of reimbursement categories. Used categories are deactivated, never removed, so history keeps its labels. */
class Categories
{
    public const FIELDS=['code'=>'code','name'=>'text','description'=>'optional-text','max_amount'=>'optional-money',
        'proof_required'=>'bool','special_approval'=>'bool','active'=>'bool'];

    public function index(Request $r)
    {
        Access::check($r,'reimbursement-categories');
        return DB::table('reimbursement_categories')->whereNull('deleted_at')->orderBy('name')->get()->each(function($c){
            $c->usage=DB::table('reimbursements')->where('category_id',$c->id)->count();
        });
    }

    public function save(Request $r,?int $id=null)
    {
        Access::check($r,'reimbursement-categories',$id?'edit':'create');
        if($id) abort_unless(DB::table('reimbursement_categories')->whereNull('deleted_at')->where('id',$id)->exists(),404);
        $r->merge(['code'=>strtoupper(trim((string)$r->input('code'))),'max_amount'=>$r->filled('max_amount') ? $r->input('max_amount') : null]);
        $data=$r->validate(['code'=>['required','string','max:40','regex:/^[A-Z0-9\-]+$/',Rule::unique('reimbursement_categories','code')->ignore($id)],
            'name'=>['required','string','max:120',Rule::unique('reimbursement_categories','name')->ignore($id)],'description'=>'nullable|string|max:500',
            'max_amount'=>'nullable|integer|between:1,1000000000000','proof_required'=>'required|boolean','special_approval'=>'required|boolean','active'=>'required|boolean']);
        foreach (['proof_required', 'special_approval', 'active'] as $field) {
            $data[$field] = (bool) $data[$field];
        }
        if($id) DB::table('reimbursement_categories')->where('id',$id)->update($data);
        else $id=DB::table('reimbursement_categories')->insertGetId($data);
        return DB::table('reimbursement_categories')->find($id);
    }

    public function remove(Request $r,int $id)
    {
        Access::check($r,'reimbursement-categories','delete');
        $category=DB::table('reimbursement_categories')->whereNull('deleted_at')->find($id);
        abort_unless($category,404);
        $used=DB::table('reimbursements')->where('category_id',$id)->exists() || DB::table('approval_workflows')->where('category_id',$id)->exists();
        if($used) DB::table('reimbursement_categories')->where('id',$id)->update(['active'=>false,'deleted_at'=>now()]);
        else DB::table('reimbursement_categories')->where('id',$id)->delete();
        return response()->noContent();
    }
}
