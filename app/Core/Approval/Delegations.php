<?php

namespace App\Core\Approval;

use App\Core\Authorization\Access;
use App\Core\Authorization\Scope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Time-boxed delegation of approval tasks. With scope "own" an approver delegates their own tasks.
 * With scope "all" an administrator manages delegations for anyone. The delegate still needs the
 * approve permission of the module, and can never decide their own request.
 */
class Delegations
{
    public const FIELDS=['account_id'=>'optional:accounts','delegate_id'=>'ref:accounts','starts_on'=>'date','ends_on'=>'date','reason'=>'optional-text','active'=>'bool'];

    private function query(Request $r)
    {
        $query=DB::table('approval_delegations as d')->join('accounts as a','a.id','=','d.account_id')->join('accounts as g','g.id','=','d.delegate_id')
            ->select('d.*',DB::raw('coalesce(a.name, a.email) as account_name'),DB::raw('coalesce(g.name, g.email) as delegate_name'));
        if(Scope::of($r,'delegations')!=='all') $query->where(fn($q)=>$q->where('d.account_id',$r->user()->id)->orWhere('d.delegate_id',$r->user()->id));
        return $query;
    }

    public function index(Request $r)
    {
        Access::check($r,'delegations');
        $today=now(config('hris.timezone'))->toDateString();
        return $this->query($r)->orderByDesc('d.starts_on')->get()->each(function($d) use($today){
            $d->state=!$d->active ? 'Nonaktif' : ($d->ends_on<$today ? 'Berakhir' : ($d->starts_on>$today ? 'Terjadwal' : 'Berlaku'));
        });
    }

    public function save(Request $r,?int $id=null)
    {
        Access::check($r,'delegations',$id?'edit':'create');
        $all=Scope::of($r,'delegations')==='all';
        if(!$all || !$r->filled('account_id')) $r->merge(['account_id'=>$r->user()->id]);
        $data=$r->validate(['account_id'=>'required|integer|exists:accounts,id','delegate_id'=>'required|integer|different:account_id|exists:accounts,id,deleted_at,NULL,active,1',
            'starts_on'=>'required|date_format:Y-m-d','ends_on'=>'required|date_format:Y-m-d|after_or_equal:starts_on','reason'=>'nullable|string|max:500','active'=>'required|boolean']);
        $data['active'] = (bool) $data['active'];
        if($id){
            $old=$this->query($r)->where('d.id',$id)->first();
            abort_unless($old && ($all || $old->account_id==$r->user()->id),404);
            DB::table('approval_delegations')->where('id',$id)->update($data);
        } else $id=DB::table('approval_delegations')->insertGetId($data+['created_by'=>$r->user()->id,'created_at'=>now()]);
        return DB::table('approval_delegations')->find($id);
    }

    public function remove(Request $r,int $id)
    {
        Access::check($r,'delegations','delete');
        $row=$this->query($r)->where('d.id',$id)->first();
        abort_unless($row && (Scope::of($r,'delegations')==='all' || $row->account_id==$r->user()->id),404);
        DB::table('approval_delegations')->where('id',$id)->update(['active'=>false]);
        return response()->noContent();
    }
}
