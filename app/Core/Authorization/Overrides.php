<?php

namespace App\Core\Authorization;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Account-level exceptions on top of role grants. Deny wins over every allow. */
class Overrides
{
    public const FIELDS=['account_id'=>'ref:accounts','menu_id'=>'ref:menus','allow_actions'=>'actions','deny_actions'=>'actions',
        'scope'=>'enum:,own,team,department,all','reason'=>'optional-text'];

    public function index(Request $r)
    {
        Access::check($r,'access-overrides');
        return DB::table('account_overrides as o')->join('accounts as a','a.id','=','o.account_id')->join('menus as m','m.id','=','o.menu_id')
            ->orderBy('a.email')->orderBy('m.sort_order')->get(['o.*','a.email as account_email','m.name as menu_name','m.section']);
    }

    public function save(Request $r,?int $id=null)
    {
        Access::check($r,'access-overrides',$id?'edit':'create');
        foreach(['allow_actions','deny_actions'] as $field) if(is_array($r->input($field))) $r->merge([$field=>implode(',',$r->input($field))]);
        if($r->input('scope')==='') $r->merge(['scope'=>null]);
        $data=$r->validate(['account_id'=>'required|integer|exists:accounts,id,deleted_at,NULL','menu_id'=>'required|integer|exists:menus,id',
            'allow_actions'=>'nullable|string|max:255','deny_actions'=>'nullable|string|max:255','scope'=>['nullable',Rule::in(array_keys(Access::SCOPES))],
            'reason'=>'nullable|string|max:500']);
        $account=DB::table('accounts as a')->join('roles','roles.id','=','a.role_id')->where('a.id',$data['account_id'])->first(['a.id','roles.is_root']);
        abort_if($account->is_root,409,'Superadmin selalu memiliki akses penuh.');
        $menu=DB::table('menus')->find($data['menu_id']);
        $known=DB::table('permissions')->where('menu_id',$menu->id)->pluck('action')->all();
        foreach(['allow_actions','deny_actions'] as $field){
            $list=Access::list($data[$field] ?? '');
            abort_if(array_diff($list,$known),422,'Aksi tidak tersedia untuk menu '.$menu->name.'.');
            // Nobody grants more than they hold themselves.
            if($field==='allow_actions') foreach($list as $action) Access::check($r,$menu->code,$action);
            $data[$field]=$list ? implode(',',$list) : null;
        }
        if(($data['scope'] ?? null) && !$r->user()->is_root)
            abort_if(Access::SCOPES[$data['scope']]>Access::SCOPES[Scope::of($r,$menu->code)],403,'Cakupan data melebihi akses Anda.');
        abort_if(!$data['allow_actions'] && !$data['deny_actions'] && !$data['scope'],422,'Isi minimal satu pengecualian.');
        abort_if(DB::table('account_overrides')->where(['account_id'=>$data['account_id'],'menu_id'=>$data['menu_id']])->when($id,fn($q)=>$q->where('id','!=',$id))->exists(),
            409,'Akun sudah memiliki pengecualian untuk menu ini.');
        if($id){
            abort_unless(DB::table('account_overrides')->where('id',$id)->exists(),404);
            DB::table('account_overrides')->where('id',$id)->update($data);
        } else $id=DB::table('account_overrides')->insertGetId($data);
        return DB::table('account_overrides')->find($id);
    }

    public function remove(Request $r,int $id)
    {
        Access::check($r,'access-overrides','delete');
        abort_unless(DB::table('account_overrides')->where('id',$id)->delete(),404);
        return response()->noContent();
    }

    /** Effective menus, actions and scopes of an account, as computed for its next request. */
    public function effective(Request $r,int $account)
    {
        Access::check($r,'users');
        $row=DB::table('accounts as a')->join('roles','roles.id','=','a.role_id')->whereNull('a.deleted_at')->where('a.id',$account)
            ->first(['a.id','a.role_id','a.employee_id','roles.is_root']);
        abort_unless($row,404);
        return ['roles'=>DB::table('roles')->whereIn('id',Access::roles($row))->pluck('name'),'menus'=>Access::menus($row)];
    }
}
