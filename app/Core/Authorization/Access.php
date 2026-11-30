<?php

namespace App\Core\Authorization;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Effective access per request.
 *
 * 1. Grants of the account role and of the role linked to the employee's active position are merged:
 *    actions are united and the broader data scope wins.
 * 2. An account override then adds allowed actions, removes denied actions (deny wins) and,
 *    when set, replaces the scope. Overrides are explicit exceptions for one account.
 * Superadmin bypasses every rule. The result is computed on every request, so changes apply at once.
 */
class Access
{
    public const SCOPES = ['own'=>1,'team'=>2,'department'=>3,'all'=>4];

    public static function broader(?string $a,?string $b): string
    {
        $a=$a ?: 'own'; $b=$b ?: 'own';
        return (self::SCOPES[$a] ?? 1) >= (self::SCOPES[$b] ?? 1) ? $a : $b;
    }

    /** Role ids that apply to the account: account role first, then the role of the position held. */
    public static function roles(object $user): array
    {
        $employee=property_exists($user,'employee_id') ? $user->employee_id : DB::table('accounts')->where('id',$user->id)->value('employee_id');
        $position=$employee ? DB::table('employees as e')->join('positions as p','p.id','=','e.position_id')
            ->where('e.id',$employee)->where('p.active',true)->value('p.role_id') : null;
        return array_values(array_unique(array_filter([$user->role_id ?? null,$position])));
    }

    public static function menus(object $user): array
    {
        $menus=[];
        if (!empty($user->is_root)) {
            $rows=DB::table('menus as m')->join('permissions as p','p.menu_id','=','m.id')->orderBy('m.sort_order')->orderBy('m.id')
                ->get(['m.code','m.name','m.section','m.group_name','p.action']);
            foreach ($rows as $row) {
                $menus[$row->code] ??= ['name'=>$row->name,'section'=>$row->section,'group'=>$row->group_name,'scope'=>'all','actions'=>[]];
                $menus[$row->code]['actions'][]=$row->action;
            }
        } else {
            $rows=DB::table('menus as m')->join('permissions as p','p.menu_id','=','m.id')
                ->join('role_menu_access as a','a.menu_id','=','m.id')->join('role_permissions as rp',function($join){
                    $join->on('rp.permission_id','=','p.id')->on('rp.role_id','=','a.role_id');
                })->whereIn('a.role_id',self::roles($user))->where('m.enabled',true)
                ->orderBy('m.sort_order')->orderBy('m.id')->get(['m.code','m.name','m.section','m.group_name','p.action','a.scope','a.all_records']);
            foreach ($rows as $row) {
                $scope=$row->scope ?: ($row->all_records ? 'all' : 'own');
                $menus[$row->code] ??= ['name'=>$row->name,'section'=>$row->section,'group'=>$row->group_name,'scope'=>$scope,'actions'=>[]];
                $menus[$row->code]['scope']=self::broader($menus[$row->code]['scope'],$scope);
                if (!in_array($row->action,$menus[$row->code]['actions'],true)) $menus[$row->code]['actions'][]=$row->action;
            }
            $overrides=DB::table('account_overrides as o')->join('menus as m','m.id','=','o.menu_id')->where('o.account_id',$user->id)
                ->where('m.enabled',true)->get(['o.*','m.code','m.name','m.section','m.group_name']);
            $permissions=$overrides->isEmpty() ? collect() : DB::table('permissions')
                ->whereIn('menu_id',$overrides->pluck('menu_id'))->get(['menu_id','action'])->groupBy('menu_id');
            foreach ($overrides as $o) {
                $known=($permissions->get($o->menu_id) ?? collect())->pluck('action')->all();
                $menus[$o->code] ??= ['name'=>$o->name,'section'=>$o->section,'group'=>$o->group_name,'scope'=>'own','actions'=>[]];
                $allow=array_intersect(self::list($o->allow_actions),$known);
                $menus[$o->code]['actions']=array_values(array_diff(array_unique([...$menus[$o->code]['actions'],...$allow]),self::list($o->deny_actions)));
                if ($o->scope) $menus[$o->code]['scope']=$o->scope;
            }
        }
        foreach ($menus as &$menu) $menu['all']=$menu['scope']==='all';
        unset($menu);
        return array_filter($menus,fn($menu)=>in_array('view',$menu['actions'],true));
    }

    public static function list(?string $value): array
    {
        return array_values(array_filter(array_map('trim',explode(',',(string)$value))));
    }

    public static function check(Request $r,string $menu,string $action='view'): void
    {
        abort_unless(self::can($r,$menu,$action),403,'Anda tidak memiliki izin untuk tindakan ini.');
    }

    public static function can(Request $r,string $menu,string $action='view'): bool
    {
        return in_array($action,$r->attributes->get('menus')[$menu]['actions'] ?? [],true);
    }

    public static function audit(?int $actor,string $action,string $resource,?string $reference=null): void
    {
        DB::table('audit_logs')->insert(['account_id'=>$actor,'action'=>$action,'resource'=>$resource,'reference'=>$reference,'created_at'=>now()]);
    }
}
