<?php

namespace App\Modules\HRIS\Leave;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Shared\EmployeeRecords;

class LeaveController
{
    public function index(Request $r)
    {
        return EmployeeRecords::visible('leave_requests',$r)->orderByDesc('leave_requests.id')->get();
    }

    /** Validates the period against the leave type and returns [type, days, balance figures or null]. */
    private function evaluate(object $employee,array $data,bool $lock=false,?int $actor=null): array
    {
        $type=DB::table('leave_types')->where('name',$data['type'])->first();
        abort_unless($type && $type->active,422,'Jenis cuti tidak aktif.');
        $days=LeaveBalances::count($employee,$type,$data['start_date'],$data['end_date']);
        abort_if($days<1,422,'Periode tidak mencakup hari kerja. Periksa tanggal mulai dan selesai.');
        abort_if($type->max_days_per_request && $days>$type->max_days_per_request,422,"Maksimal {$type->max_days_per_request} hari per pengajuan {$type->name}.");
        if(!$type->deducts_balance) return [$type,$days,null];
        $year=CarbonImmutable::parse($data['start_date'])->year;
        abort_if(CarbonImmutable::parse($data['end_date'])->year!==$year,422,'Pengajuan yang memotong saldo harus berada dalam satu tahun kalender. Ajukan terpisah per tahun.');
        $balance=LeaveBalances::ensure($employee->id,$type,$year,$actor,$lock);
        abort_if(!$balance && !$type->allow_negative,422,"Saldo {$type->name} {$year} belum diatur. Hubungi HR.");
        $figures=LeaveBalances::present($balance,$type,$employee->id,$year);
        abort_if(!$type->allow_negative && $days>$figures['available'],422,LeaveBalances::message($type,$year,$figures,$days));
        return [$type,$days,$figures];
    }

    private function rules(): array
    {
        return ['type'=>'required|string|exists:leave_types,name','start_date'=>'required|date_format:Y-m-d',
            'end_date'=>'required|date_format:Y-m-d|after_or_equal:start_date'];
    }

    public function store(Request $r)
    {
        $data = $r->validate($this->rules()+['reason'=>'required|string|max:500']);
        return DB::transaction(function () use ($r,$data) {
            $employee = DB::table('employees')->where('id',$r->user()->employee_id)->lockForUpdate()->first();
            abort_unless($employee,422,'Hubungkan akun dengan karyawan terlebih dahulu.');
            $overlaps = DB::table('leave_requests')->where('employee_id',$employee->id)->where('status','!=','Ditolak')
                ->where('start_date','<=',$data['end_date'])->where('end_date','>=',$data['start_date'])->exists();
            abort_if($overlaps,409,'Sudah ada pengajuan pada periode tersebut.');
            [$type,$days]=$this->evaluate($employee,$data,true,$r->user()->id);
            $id = DB::table('leave_requests')->insertGetId($data+['employee_id'=>$employee->id,'approver_id'=>$employee->manager_id,'leave_type_id'=>$type->id,'days'=>$days]);
            \App\Core\Approval\Process::begin('leave',$id,$r->user());
            return DB::table('leave_requests')->find($id);
        });
    }

    /** Own balances for the mobile app and the personal pages. */
    public function balances(Request $r)
    {
        $year=$r->integer('year') ?: CarbonImmutable::now(config('hris.timezone'))->year;
        abort_unless($r->user()->employee_id,422,'Hubungkan akun dengan karyawan terlebih dahulu.');
        return ['year'=>$year,'balances'=>LeaveBalances::summary($r->user()->employee_id,$year)];
    }

    /** Days a period would consume and the balance after approval, without creating anything. */
    public function preview(Request $r)
    {
        $data=$r->validate($this->rules());
        $employee=DB::table('employees')->find($r->user()->employee_id);
        abort_unless($employee,422,'Hubungkan akun dengan karyawan terlebih dahulu.');
        $type=DB::table('leave_types')->where('name',$data['type'])->first();
        abort_unless($type && $type->active,422,'Jenis cuti tidak aktif.');
        $days=LeaveBalances::count($employee,$type,$data['start_date'],$data['end_date']);
        $result=['type'=>$type->name,'days'=>$days,'count_basis'=>$type->count_basis,'deducts_balance'=>(bool)$type->deducts_balance,
            'max_days_per_request'=>$type->max_days_per_request,'balance'=>null,'after'=>null,'allowed'=>$days>0 && (!$type->max_days_per_request || $days<=$type->max_days_per_request),'message'=>null];
        if($days<1) $result['message']='Periode tidak mencakup hari kerja.';
        elseif(!$result['allowed']) $result['message']="Maksimal {$type->max_days_per_request} hari per pengajuan.";
        if($type->deducts_balance){
            $year=CarbonImmutable::parse($data['start_date'])->year;
            if(CarbonImmutable::parse($data['end_date'])->year!==$year) return array_merge($result,['allowed'=>false,'message'=>'Ajukan terpisah per tahun kalender.']);
            $balance=DB::table('balances')->where(['employee_id'=>$employee->id,'leave_type_id'=>$type->id,'year'=>$year])->first();
            $figures=LeaveBalances::present($balance,$type,$employee->id,$year);
            $result['balance']=$figures;
            $result['after']=$figures['available']-$days;
            if(!$type->allow_negative && $result['after']<0){ $result['allowed']=false; $result['message']=LeaveBalances::message($type,$year,$figures,$days); }
            if(!$balance && $type->default_days===null && !$type->allow_negative){ $result['allowed']=false; $result['message']="Saldo {$type->name} {$year} belum diatur. Hubungi HR."; }
        }
        return $result;
    }

    public function decide(Request $r, int $id)
    {
        $data = $r->validate(['status'=>'required|in:Disetujui,Ditolak']);
        $tx=DB::table('approval_transactions')->where(['type'=>'leave','record_id'=>$id])->value('id');
        abort_unless($tx,404);
        \App\Core\Approval\Process::decide($r,$tx);
        return DB::table('leave_requests')->find($id);
    }
}
