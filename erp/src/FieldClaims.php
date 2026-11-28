<?php

namespace Tea\ERP;

use App\Core\Authorization\Access;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class FieldClaims
{
    private function assignments()
    {
        return DB::table('assignments as a')->join('projects as p','p.id','=','a.project_id')
            ->join('sites as s','s.id','=','p.site_id')->join('customers as c','c.id','=','s.customer_id')
            ->join('employees as e','e.id','=','a.employee_id')->select('a.*','p.name as project','p.manager_id','s.name as site','s.address','c.name as customer','e.name as employee');
    }

    public function mobile(Request $r)
    {
        Access::check($r,'claims');
        return ['assignments'=>$this->assignments()->where('a.employee_id',$r->user()->employee_id)->orderByDesc('a.work_date')->get(),
            'policies'=>DB::table('expense_policies')->orderBy('name')->get(),'claims'=>$this->rows($r,true)];
    }

    public function rows(Request $r,bool $own=false)
    {
        Access::check($r,'claims');
        $menus=$r->attributes->get('menus')['claims'];
        $query=$this->assignments()->join('field_claims as f','f.assignment_id','=','a.id')
            ->addSelect('f.id as claim_id','f.status','f.approved','f.notes','f.paid_on');
        if($own || !$menus['all']) $query->where(function($q) use($r,$own,$menus){
            $q->where('a.employee_id',$r->user()->employee_id);
            if(!$own && in_array('approve',$menus['actions'])) $q->orWhere('p.manager_id',$r->user()->employee_id);
        });
        return $query->orderByDesc('f.id')->get()->each(function($claim){
            $claim->lines=DB::table('claim_lines')->where('claim_id',$claim->claim_id)->select('id','work_date','category','mode','amount','route','description')
                ->selectRaw('case when photo is null then 0 else 1 end as has_photo')->get();
            $claim->requested=$claim->lines->sum('amount');
            $claim->settlement=$claim->approved===null?null:$claim->approved-$claim->advance;
        });
    }

    public function photo(Request $r,int $id)
    {
        $line=DB::table('claim_lines')->find($id);
        abort_unless($line && $line->photo && $this->rows($r)->contains('claim_id',$line->claim_id),404);
        return response(base64_decode($line->photo),200,['Content-Type'=>'image/jpeg','Cache-Control'=>'private,no-store']);
    }

    public function submit(Request $r)
    {
        Access::check($r,'claims','create');
        $d=$r->validate(['assignment_id'=>'required|integer','lines'=>'required|array|min:1|max:15','lines.*.policy_id'=>'required|integer|exists:expense_policies,id',
            'lines.*.work_date'=>'required|date_format:Y-m-d','lines.*.description'=>'required|string|max:200','lines.*.route'=>'nullable|string|max:180',
            'lines.*.amount'=>'required|integer|between:1,1000000000','lines.*.photo'=>'nullable|string|max:800000']);
        $a=DB::table('assignments')->where('id',$d['assignment_id'])->where('employee_id',$r->user()->employee_id)->lockForUpdate()->first();
        abort_unless($a,404);
        abort_if(DB::table('field_claims')->where('assignment_id',$a->id)->exists(),409,'Laporan penugasan sudah diterima. Periksa statusnya.');
        $id=DB::table('field_claims')->insertGetId(['assignment_id'=>$a->id]);
        foreach($d['lines'] as $line){
            $policy=DB::table('expense_policies')->find($line['policy_id']);
            abort_if($line['work_date']<$a->work_date || $line['work_date']>now(config('hris.timezone'))->toDateString(),422,'Tanggal biaya di luar periode penugasan.');
            abort_if($line['amount']>$policy->ceiling || ($policy->mode==='Tunjangan tetap' && $line['amount']!=$policy->rate),422,'Nominal tidak sesuai tarif atau batas kebijakan '.$policy->name.'.');
            abort_if($policy->mode==='Uang muka perjalanan' && !$a->advance,422,'Penugasan belum memiliki uang muka.');
            $photo=$line['photo'] ?? null;
            abort_if($policy->proof_required && !$photo,422,'Foto bukti wajib untuk '.$policy->name.'.');
            if($policy->mode==='Tunjangan tetap' && str_contains(strtolower($policy->name),'transport')) abort_if(empty($line['route']),422,'Isi rute perjalanan untuk tunjangan transportasi.');
            if($photo){
                $bytes=base64_decode($photo,true);
                abort_unless($bytes && (@getimagesizefromstring($bytes)['mime'] ?? '')==='image/jpeg',422,'Bukti wajib berupa foto JPEG.');
            }
            DB::table('claim_lines')->insert($line+['claim_id'=>$id,'category'=>$policy->name,'mode'=>$policy->mode]);
        }
        return ['id'=>$id,'status'=>'Diajukan'];
    }

    public function decide(Request $r,int $id)
    {
        $d=$r->validate(['action'=>'required|in:approve,reject,verify,pay','approved'=>'nullable|integer|min:0','notes'=>'nullable|string|max:500','paid_on'=>'nullable|date_format:Y-m-d|before_or_equal:'.now(config('hris.timezone'))->toDateString()]);
        $action=$d['action'];
        Access::check($r,'claims',match($action){'approve'=>'approve','reject'=>'reject',default=>'edit'});
        $claim=DB::table('field_claims')->where('id',$id)->lockForUpdate()->first(); abort_unless($claim,404);
        $a=$this->assignments()->where('a.id',$claim->assignment_id)->first();
        abort_if($a->employee_id==$r->user()->employee_id,403,'Pembuat klaim tidak dapat memproses persetujuan atau pembayaran sendiri.');
        if(in_array($action,['approve','reject'])){
            abort_unless($r->user()->is_root || $a->manager_id==$r->user()->employee_id,403);
            abort_unless($claim->status==='Diajukan',409);
            $requested=DB::table('claim_lines')->where('claim_id',$id)->sum('amount');
            $approved=$action==='reject'?0:($d['approved'] ?? $requested);
            abort_if($approved>$requested,422,'Nilai disetujui melebihi pengajuan.');
            abort_if($approved<$requested && empty($d['notes']),422,'Isi alasan koreksi atau penolakan.');
            $changes=['status'=>$action==='reject'?'Ditolak':'Disetujui atasan','approved'=>$approved,'notes'=>$d['notes'] ?? null];
        } else {
            abort_unless($r->attributes->get('menus')['claims']['all'],403);
            abort_unless($claim->status===($action==='verify'?'Disetujui atasan':'Terverifikasi'),409);
            $changes=['status'=>$action==='verify'?'Terverifikasi':'Diselesaikan'];
            if($action==='pay'){
                abort_unless(!empty($d['paid_on']),422,'Tanggal penyelesaian wajib diisi.');
                $lastExpense=DB::table('claim_lines')->where('claim_id',$id)->max('work_date');
                abort_if($d['paid_on']<$lastExpense,422,'Tanggal penyelesaian mendahului pengeluaran.');
                $changes['paid_on']=$d['paid_on'];
            }
        }
        DB::table('field_claims')->where('id',$id)->update($changes);
        return DB::table('field_claims')->find($id);
    }
}
