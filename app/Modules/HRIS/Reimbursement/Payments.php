<?php

namespace App\Modules\HRIS\Reimbursement;

use App\Core\Authorization\Access;
use App\Core\Notifications\Notify;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Finance settlement. Approved, Processing Payment and Paid are distinct states.
 * The unique reimbursement_id on reimbursement_payments and the row lock make repeated clicks,
 * retries and two officers working at the same time produce one payment.
 */
class Payments
{
    private function lock(Request $r,int $id): object
    {
        Access::check($r,'reimbursement-payments','pay');
        $row=DB::table('reimbursements')->where('id',$id)->lockForUpdate()->first();
        abort_unless($row && $row->status!=='Draft',404,'Pengajuan tidak ditemukan.');
        abort_if($row->account_id==$r->user()->id,403,'Pemohon tidak dapat memproses pembayaran pengajuannya sendiri.');
        return $row;
    }

    /** Destination account, taken from the request unless Finance corrects it. */
    private function bank(Request $r,object $source): array
    {
        $data=$r->validate(['payment_method'=>'nullable|string|max:40','bank_name'=>'nullable|string|max:80','account_holder'=>'nullable|string|max:120',
            'account_number'=>['nullable','string','regex:/^[0-9][0-9 \-]{4,33}$/']]);
        $values=['payment_method'=>$data['payment_method'] ?? $source->payment_method,'bank_name'=>$data['bank_name'] ?? $source->bank_name,
            'account_holder'=>$data['account_holder'] ?? $source->account_holder,'account_number'=>$source->account_number,'account_last4'=>$source->account_last4];
        if(!empty($data['account_number'])){
            $digits=preg_replace('/\D/','',$data['account_number']);
            $values['account_number']=Crypt::encryptString($digits);
            $values['account_last4']=substr($digits,-4);
        }
        return $values;
    }

    public function start(Request $r,int $id)
    {
        DB::transaction(function() use($r,$id){
            $row=$this->lock($r,$id);
            $payment=DB::table('reimbursement_payments')->where('reimbursement_id',$id)->first();
            if($payment && $row->status==='Processing Payment') return;
            abort_unless($row->status==='Approved',409,'Pembayaran hanya dapat dimulai untuk pengajuan yang sudah disetujui seluruh tahap.');
            $bank=$this->bank($r,$row);
            abort_if($bank['payment_method']===Reimbursements::TRANSFER && (!$bank['bank_name'] || !$bank['account_holder'] || !$bank['account_number']),422,
                'Lengkapi rekening tujuan sebelum memproses transfer.');
            DB::table('reimbursement_payments')->insert($bank+['reimbursement_id'=>$id,'status'=>'Diproses','amount'=>$row->approved_amount ?? $row->amount,
                'started_by'=>$r->user()->id,'started_at'=>now()]);
            DB::table('reimbursements')->where('id',$id)->update(['status'=>'Processing Payment','updated_at'=>now()]);
            Reimbursements::event($id,$r->user()->id,'payment_started','Approved','Processing Payment');
            Notify::send([$row->account_id],'reimbursement.processing',"Pengajuan {$row->number} sedang diproses untuk pembayaran",null,'reimbursements/'.$id);
        });
        return app(Reimbursements::class)->show($r,$id);
    }

    public function complete(Request $r,int $id)
    {
        $today=now(config('hris.timezone'))->toDateString();
        $data=$r->validate(['paid_on'=>'required|date_format:Y-m-d|before_or_equal:'.$today,'reference'=>'required|string|max:100',
            'proof'=>'nullable|file|max:5120|mimes:jpg,jpeg,png,pdf']);
        $proof=null;
        if($r->hasFile('proof')){
            $bytes=$data['proof']->getContent();
            $image=@getimagesizefromstring($bytes);
            $mime=str_starts_with($bytes,'%PDF-') ? 'application/pdf' : (($image[2] ?? null)===IMAGETYPE_PNG ? 'image/png' : (($image[2] ?? null)===IMAGETYPE_JPEG ? 'image/jpeg' : null));
            abort_unless($mime,422,'Bukti transfer harus JPEG, PNG atau PDF.');
            $proof=[$bytes,$mime];
        }
        DB::transaction(function() use($r,$id,$data,$proof){
            $row=$this->lock($r,$id);
            $payment=DB::table('reimbursement_payments')->where('reimbursement_id',$id)->lockForUpdate()->first();
            if($row->status==='Paid' && $payment && $payment->reference===$data['reference']) return;
            abort_unless($row->status==='Processing Payment' && $payment,409,'Mulai proses pembayaran terlebih dahulu, atau pengajuan sudah dibayar.');
            abort_if($row->decided_at && $data['paid_on']<\Carbon\CarbonImmutable::parse($row->decided_at,'UTC')->setTimezone(config('hris.timezone'))->toDateString(),
                422,'Tanggal pembayaran mendahului tanggal persetujuan.');
            $values=$this->bank($r,$payment)+['status'=>'Dibayar','paid_on'=>$data['paid_on'],'reference'=>$data['reference'],'paid_by'=>$r->user()->id,'paid_at'=>now()];
            if($proof){
                $stored="reimbursements/$id/payment-".bin2hex(random_bytes(8)).($proof[1]==='application/pdf'?'.pdf':($proof[1]==='image/png'?'.png':'.jpg'));
                $stored=ReimbursementFiles::put($stored,$proof[0]);
                $values+=['proof_path'=>$stored,'proof_mime'=>$proof[1]];
            }
            abort_unless(DB::table('reimbursement_payments')->where('id',$payment->id)->where('status','Diproses')->update($values),409,'Pembayaran sudah dicatat petugas lain.');
            DB::table('reimbursements')->where('id',$id)->update(['status'=>'Paid','paid_at'=>now(),'updated_at'=>now()]);
            Reimbursements::event($id,$r->user()->id,'paid','Processing Payment','Paid',null,['paid_on'=>$data['paid_on']]);
            Notify::send([$row->account_id],'reimbursement.paid',"Pengajuan {$row->number} sudah dibayar",
                'Rp'.number_format($payment->amount,0,',','.').' pada '.$data['paid_on'].'.','reimbursements/'.$id);
        });
        return app(Reimbursements::class)->show($r,$id);
    }

    public function proof(Request $r,int $id)
    {
        $row=DB::table('reimbursements')->find($id);
        abort_unless($row && ($row->account_id==$r->user()->id || Access::can($r,'reimbursement-payments')),404);
        $payment=DB::table('reimbursement_payments')->where('reimbursement_id',$id)->first();
        abort_unless($payment && $payment->proof_path,404);
        return response(ReimbursementFiles::read($payment->proof_path),200,['Content-Type'=>$payment->proof_mime,'Cache-Control'=>'private, no-store','X-Content-Type-Options'=>'nosniff']);
    }
}
