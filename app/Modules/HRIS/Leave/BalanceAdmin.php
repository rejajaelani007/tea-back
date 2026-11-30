<?php

namespace App\Modules\HRIS\Leave;

use App\Core\Authorization\Access;
use App\Core\Authorization\Scope;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * HR management of leave balances: quota and carry-over per employee, signed adjustments with a reason,
 * ledger history and bulk creation for a year. Every change is a ledger entry with the acting account.
 */
class BalanceAdmin
{
    private function year(Request $r): int
    {
        return $r->integer('year') ?: CarbonImmutable::now(config('hris.timezone'))->year;
    }

    private function balance(Request $r,int $id,bool $lock=false): object
    {
        $query=DB::table('balances')->where('id',$id);
        $row=($lock ? $query->lockForUpdate() : $query)->first();
        abort_unless($row && Scope::allows($r,'balances',$row->employee_id),404,'Saldo tidak ditemukan.');
        return $row;
    }

    public function index(Request $r)
    {
        Access::check($r,'balances');
        $f=$r->validate(['year'=>'nullable|integer|between:2000,2100','leave_type_id'=>'nullable|integer','department_id'=>'nullable|integer','q'=>'nullable|string|max:100']);
        $year=$this->year($r);
        $types=DB::table('leave_types')->where('deducts_balance',true)->when($f['leave_type_id'] ?? null,fn($q,$v)=>$q->where('id',$v))->orderBy('name')->get();
        $employees=Scope::apply(DB::table('employees as e')->leftJoin('departments as d','d.id','=','e.department_id'),'e.id',$r,'balances')
            ->where('e.contract_start','<=',"$year-12-31")->where(fn($q)=>$q->whereNull('e.contract_end')->orWhere('e.contract_end','>=',"$year-01-01"))
            ->when($f['department_id'] ?? null,fn($q,$v)=>$q->where('e.department_id',$v))
            ->when($f['q'] ?? null,fn($q,$v)=>$q->where(fn($w)=>$w->whereRaw('lower(e.name) like ?',['%'.mb_strtolower($v).'%'])->orWhereRaw('lower(e.code) like ?',['%'.mb_strtolower($v).'%'])))
            ->orderBy('e.name')->get(['e.id','e.code','e.name',DB::raw('coalesce(d.name, e.department) as department')]);
        $balances=DB::table('balances')->where('year',$year)->whereIn('employee_id',$employees->pluck('id'))->get()->groupBy(fn($b)=>$b->employee_id.':'.$b->leave_type_id);
        $rows=[];
        foreach($employees as $e) foreach($types as $type){
            $figures=LeaveBalances::present($balances->get($e->id.':'.$type->id)?->first(),$type,$e->id,$year);
            $rows[]=['employee_id'=>$e->id,'code'=>$e->code,'name'=>$e->name,'department'=>$e->department]+$figures;
        }
        return ['year'=>$year,'types'=>$types,'rows'=>$rows];
    }

    /** Sets the quota and carry-over for one employee, type and year. Differences become ledger entries. */
    public function save(Request $r)
    {
        Access::check($r,'balances','edit');
        $d=$r->validate(['employee_id'=>'required|integer|exists:employees,id','leave_type_id'=>'required|integer|exists:leave_types,id',
            'year'=>'required|integer|between:2000,2100','entitled'=>'required|integer|between:0,366','carried'=>'nullable|integer|between:0,366','notes'=>'nullable|string|max:500']);
        abort_unless(Scope::allows($r,'balances',$d['employee_id']),403,'Karyawan berada di luar cakupan akses.');
        $type=DB::table('leave_types')->find($d['leave_type_id']);
        abort_unless($type->deducts_balance,422,"Jenis {$type->name} tidak memakai saldo. Aktifkan \"Memotong saldo\" pada jenis cuti.");
        return DB::transaction(function() use($r,$d){
            DB::table('balances')->insertOrIgnore(['employee_id'=>$d['employee_id'],'leave_type_id'=>$d['leave_type_id'],'year'=>$d['year'],'entitled'=>0,'carried'=>0,'days'=>0]);
            $balance=DB::table('balances')->where(['employee_id'=>$d['employee_id'],'leave_type_id'=>$d['leave_type_id'],'year'=>$d['year']])->lockForUpdate()->first();
            $sum=fn($kind)=>(int)DB::table('leave_balance_entries')->where(['balance_id'=>$balance->id,'kind'=>$kind])->sum('days');
            foreach(['Kuota'=>$d['entitled'],'Carry over'=>$d['carried'] ?? $sum('Carry over')] as $kind=>$target){
                $delta=$target-$sum($kind);
                if($delta) LeaveBalances::post($balance->id,$kind,$delta,$d['notes'] ?? ($kind==='Kuota' ? 'Kuota diatur HR' : 'Sisa tahun sebelumnya'),$r->user()->id);
            }
            DB::table('balances')->where('id',$balance->id)->update(['entitled'=>$d['entitled'],'carried'=>$d['carried'] ?? $balance->carried,'notes'=>$d['notes'] ?? $balance->notes]);
            return $this->show($r,$balance->id);
        });
    }

    public function adjust(Request $r,int $id)
    {
        Access::check($r,'balances','edit');
        $d=$r->validate(['days'=>'required|integer|not_in:0|between:-366,366','notes'=>'required|string|min:3|max:500']);
        return DB::transaction(function() use($r,$id,$d){
            $balance=$this->balance($r,$id,true);
            $type=DB::table('leave_types')->find($balance->leave_type_id);
            abort_if(!$type->allow_negative && $balance->days+$d['days']<0,422,'Penyesuaian membuat saldo negatif. Aktifkan "Boleh minus" pada jenis cuti bila memang diizinkan.');
            LeaveBalances::post($id,'Penyesuaian',$d['days'],$d['notes'],$r->user()->id);
            return $this->show($r,$id);
        });
    }

    public function show(Request $r,int $id)
    {
        Access::check($r,'balances');
        $balance=$this->balance($r,$id);
        $type=DB::table('leave_types')->find($balance->leave_type_id);
        $employee=DB::table('employees')->find($balance->employee_id);
        return ['employee'=>['id'=>$employee->id,'name'=>$employee->name,'code'=>$employee->code]]
            +LeaveBalances::present(DB::table('balances')->find($id),$type,$employee->id,$balance->year)
            +['entries'=>DB::table('leave_balance_entries as l')->leftJoin('accounts as a','a.id','=','l.actor_id')->leftJoin('leave_requests as q','q.id','=','l.leave_request_id')
                ->where('balance_id',$id)->orderBy('l.id')->get(['l.id','l.kind','l.days','l.notes','l.created_at','l.leave_request_id','q.start_date','q.end_date',DB::raw('coalesce(a.name, a.email) as actor')])];
    }

    /** Creates balances for every employee in scope who has none for the year. Existing balances are never overwritten. */
    public function generate(Request $r)
    {
        Access::check($r,'balances','create');
        $d=$r->validate(['year'=>'required|integer|between:2000,2100','leave_type_id'=>'required|integer|exists:leave_types,id','days'=>'nullable|integer|between:0,366',
            'department_id'=>'nullable|integer|exists:departments,id','carry_over'=>'nullable|boolean','carry_max'=>'nullable|integer|between:0,366']);
        $type=DB::table('leave_types')->find($d['leave_type_id']);
        abort_unless($type->deducts_balance,422,"Jenis {$type->name} tidak memakai saldo.");
        $days=$d['days'] ?? $type->default_days;
        abort_if($days===null,422,'Isi jumlah hari atau kuota default pada jenis cuti.');
        $year=$d['year'];
        return DB::transaction(function() use($r,$d,$type,$days,$year){
            $employees=Scope::apply(DB::table('employees'),'id',$r,'balances')->where('contract_start','<=',"$year-12-31")
                ->where(fn($q)=>$q->whereNull('contract_end')->orWhere('contract_end','>=',"$year-01-01"))
                ->when($d['department_id'] ?? null,fn($q,$v)=>$q->where('department_id',$v))->pluck('id');
            $created=0; $skipped=0;
            foreach($employees as $employee){
                if(!DB::table('balances')->insertOrIgnore(['employee_id'=>$employee,'leave_type_id'=>$type->id,'year'=>$year,'entitled'=>$days,'carried'=>0,'days'=>0])){ $skipped++; continue; }
                $balance=DB::table('balances')->where(['employee_id'=>$employee,'leave_type_id'=>$type->id,'year'=>$year])->value('id');
                LeaveBalances::post($balance,'Kuota',$days,"Kuota {$year} dibuat massal",$r->user()->id);
                if(!empty($d['carry_over'])){
                    $previous=(int)DB::table('balances')->where(['employee_id'=>$employee,'leave_type_id'=>$type->id,'year'=>$year-1])->value('days');
                    $carry=max(0,min($previous,$d['carry_max'] ?? $previous));
                    if($carry){
                        LeaveBalances::post($balance,'Carry over',$carry,'Sisa saldo '.($year-1),$r->user()->id);
                        DB::table('balances')->where('id',$balance)->update(['carried'=>$carry]);
                    }
                }
                $created++;
            }
            return ['created'=>$created,'skipped'=>$skipped,'year'=>$year,'type'=>$type->name];
        });
    }

    public function remove(Request $r,int $id)
    {
        Access::check($r,'balances','delete');
        DB::transaction(function() use($r,$id){
            $this->balance($r,$id,true);
            abort_if(DB::table('leave_balance_entries')->where('balance_id',$id)->where('kind','Pemakaian')->exists(),409,'Saldo sudah dipakai cuti. Gunakan penyesuaian sebagai gantinya.');
            DB::table('leave_balance_entries')->where('balance_id',$id)->delete();
            DB::table('balances')->where('id',$id)->delete();
        });
        return response()->noContent();
    }
}
