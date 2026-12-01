<?php

namespace App\Core\Approval;

use App\Core\Authorization\Access;
use App\Core\Notifications\Notify;
use App\Modules\HRIS\Reimbursement\Reimbursements;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Approval transactions. One transaction per request; a revision starts a new round on the same
 * transaction. Tasks of a round carry consecutive levels so the next level opens after a decision.
 */
class Process
{
    public const TABLES=['leave'=>'leave_requests','corrections'=>'corrections','purchase-requests'=>'purchase_requests','reimbursements'=>'reimbursements','payslip-locks'=>'payslip_resets'];
    public const LABELS=['leave'=>'Cuti','corrections'=>'Koreksi presensi','purchase-requests'=>'Permintaan pembelian','reimbursements'=>'Reimbursement','payslip-locks'=>'Reset sandi slip gaji'];

    /** Starts approval. Throws 422 before writing anything when a required step has no approver. */
    public static function begin(string $type,int $id,object $requester,array $context=[]): object
    {
        $ctx=Routing::context($requester->employee_id ?? null,$context);
        $workflow=Routing::match($type,$ctx);
        if(!$workflow && $type!=='reimbursements'){
            $workflow=DB::table('approval_workflows')->where('type',$type)->orderBy('id')->first();
            abort_unless($workflow,422,'Konfigurasi persetujuan belum tersedia.');
        }
        abort_unless($workflow,422,'Belum ada aturan persetujuan aktif yang cocok untuk pengajuan ini. Hubungi administrator.');
        if(!$workflow->enabled){
            $tx=DB::table('approval_transactions')->insertGetId(['type'=>$type,'record_id'=>$id,'requester_id'=>$requester->id,
                'status'=>'Disetujui','workflow_id'=>$workflow->id,'created_at'=>now()]);
            self::finish($type,$id,'Disetujui');
            return DB::table('approval_transactions')->find($tx);
        }
        [$steps,$problems]=Routing::resolve($type,$workflow,$ctx,$requester->id);
        abort_if($problems,422,implode(' ',$problems));
        $snapshot=['rule'=>['id'=>$workflow->id,'name'=>$workflow->name,'priority'=>$workflow->priority,
            'conditions'=>array_intersect_key((array)$workflow,array_flip(['category_id','min_amount','max_amount','department_id','office_id','position_id']))],
            'organization'=>$ctx,'steps'=>$steps,'taken_at'=>now()->toISOString()];
        $tx=DB::table('approval_transactions')->insertGetId(['type'=>$type,'record_id'=>$id,'requester_id'=>$requester->id,'status'=>'Menunggu',
            'workflow_id'=>$workflow->id,'snapshot'=>json_encode($snapshot,JSON_UNESCAPED_UNICODE),'created_at'=>now()]);
        self::createTasks($tx,1,$steps);
        $row=DB::table('approval_transactions')->find($tx);
        self::notifyLevel($row);
        return $row;
    }

    private static function createTasks(int $tx,int $round,array $steps): void
    {
        $level=0;
        foreach($steps as $step){
            if($step['skipped']) continue;
            $level++;
            foreach($step['approvers'] as $approver)
                DB::table('approval_tasks')->insert(['transaction_id'=>$tx,'round'=>$round,'level'=>$level,'mode'=>$step['mode'],
                    'account_id'=>$approver['account_id'],'status'=>$level===1?'Menunggu':'Terjadwal']);
        }
    }

    /**
     * Resubmission after a revision. The approvers stored in the snapshot remain responsible.
     * A request whose new category or amount leaves the snapshot rule is routed again and the change is recorded.
     */
    public static function restart(object $tx,object $requester,array $context): object
    {
        $snapshot=json_decode($tx->snapshot ?? '{}',true) ?: [];
        $ctx=Routing::context($requester->employee_id ?? null,$context);
        $rule=Routing::match($tx->type,array_merge($snapshot['organization'] ?? $ctx,array_intersect_key($context,array_flip(['category_id','amount']))));
        $rerouted=!$rule || $rule->id!=($snapshot['rule']['id'] ?? null);
        if($rerouted){
            abort_unless($rule,422,'Belum ada aturan persetujuan aktif yang cocok untuk pengajuan ini. Hubungi administrator.');
            [$steps,$problems]=Routing::resolve($tx->type,$rule,$ctx,$requester->id);
            abort_if($problems,422,implode(' ',$problems));
            $snapshot=['rule'=>['id'=>$rule->id,'name'=>$rule->name,'priority'=>$rule->priority],'organization'=>$ctx,'steps'=>$steps,'taken_at'=>now()->toISOString()];
        } else {
            // Approvers from the snapshot must still be active and authorised; otherwise the snapshot fallback is not available, so stop.
            foreach($snapshot['steps'] as &$step){
                if($step['skipped']) continue;
                $valid=Routing::eligible($tx->type,collect($step['approvers'])->pluck('account_id'),$requester->id)->pluck('id')->all();
                $step['approvers']=array_values(array_filter($step['approvers'],fn($a)=>in_array($a['account_id'],$valid)));
                abort_if(!$step['approvers'],422,"Approver tahap {$step['name']} tidak lagi aktif. Minta administrator mengalihkan tugas sebelum mengirim ulang.");
            }
            unset($step);
        }
        $round=$tx->round+1;
        DB::table('approval_transactions')->where('id',$tx->id)->update(['round'=>$round,'level'=>1,'status'=>'Menunggu',
            'workflow_id'=>$snapshot['rule']['id'],'snapshot'=>json_encode($snapshot,JSON_UNESCAPED_UNICODE)]);
        self::createTasks($tx->id,$round,$snapshot['steps']);
        $row=DB::table('approval_transactions')->find($tx->id);
        $row->rerouted=$rerouted;
        self::notifyLevel($row);
        return $row;
    }

    private static function notifyLevel(object $tx): void
    {
        $accounts=DB::table('approval_tasks')->where(['transaction_id'=>$tx->id,'round'=>$tx->round,'level'=>$tx->level,'status'=>'Menunggu'])->pluck('account_id')->all();
        if(!$accounts) return;
        $label=self::LABELS[$tx->type] ?? $tx->type;
        $reference=$tx->type==='reimbursements' ? DB::table('reimbursements')->where('id',$tx->record_id)->value('number') : '#'.$tx->record_id;
        Notify::send(array_merge($accounts,Routing::delegates($accounts)),'approval.waiting',"$label $reference menunggu persetujuan Anda",null,
            $tx->type==='reimbursements' ? 'reimbursements/'.$tx->record_id : 'inbox');
    }

    public static function listing(Request $r)
    {
        Access::check($r,'inbox');
        $me=$r->user()->id;
        $accounts=array_merge([$me],Routing::delegators($me));
        $query=DB::table('approval_transactions as tx')->leftJoin('accounts as owner','owner.id','=','tx.requester_id');
        if(!$r->user()->is_root) $query->where(fn($q)=>$q->where('requester_id',$me)->orWhereExists(fn($sub)=>$sub->selectRaw('1')
            ->from('approval_tasks as task')->whereColumn('task.transaction_id','tx.id')->whereIn('task.account_id',$accounts)));
        $query->whereIn('tx.type',array_keys($r->attributes->get('menus')));
        $rows=$query->orderByDesc('tx.id')->get(['tx.id','tx.type','tx.record_id','tx.requester_id','tx.status','tx.level','tx.round','tx.created_at','owner.email as requester']);
        $history=DB::table('approval_tasks as t')->join('accounts as a','a.id','=','t.account_id')->leftJoin('accounts as d','d.id','=','t.acted_by')
            ->whereIn('transaction_id',$rows->pluck('id'))->orderBy('round')->orderBy('level')->orderBy('t.id')
            ->get(['t.*','a.email as approver','d.email as delegate'])->groupBy('transaction_id');
        foreach($rows as $row){
            $row->history=$history->get($row->id,collect());
            $row->assigned=$row->status==='Menunggu' && $row->requester_id!=$me && (($r->user()->is_root && $row->type!=='reimbursements') ||
                $row->history->where('round',$row->round)->where('level',$row->level)->where('status','Menunggu')->whereIn('account_id',$accounts)->isNotEmpty());
            $row->detail=match($row->type){'reimbursements'=>Reimbursements::summary($row->record_id),
                'payslip-locks'=>\App\Modules\HRIS\Payroll\PayslipLocks::summary($row->record_id),
                'leave'=>\App\Modules\HRIS\Leave\LeaveController::summary($row->record_id),
                default=>DB::table(self::TABLES[$row->type])->find($row->record_id)};
        }
        return $rows;
    }

    public static function decide(Request $r,int $txId)
    {
        $data=$r->validate(['status'=>'required|in:Disetujui,Ditolak,Revisi','notes'=>'nullable|string|max:500','approved_amount'=>'nullable|integer|min:1|max:1000000000000']);
        return DB::transaction(function() use($r,$txId,$data){
            $tx=DB::table('approval_transactions')->where('id',$txId)->lockForUpdate()->first();
            abort_unless($tx,404);
            $special=$tx->type==='reimbursements';
            Access::check($r,$tx->type,['Disetujui'=>'approve','Ditolak'=>'reject','Revisi'=>'revise'][$data['status']]);
            abort_if($data['status']==='Revisi' && !$special,422,'Permintaan revisi hanya tersedia untuk reimbursement.');
            abort_if($special && $data['status']!=='Disetujui' && blank($data['notes'] ?? null),422,'Isi catatan untuk penolakan atau permintaan revisi.');
            $me=$r->user()->id;
            abort_if($tx->requester_id==$me,403,'Pemohon tidak dapat memutuskan pengajuan sendiri.');
            abort_unless($tx->status==='Menunggu',409,'Pengajuan sudah diputuskan.');
            $tasks=DB::table('approval_tasks')->where('transaction_id',$txId)->where('round',$tx->round);
            $level=(clone $tasks)->where('level',$tx->level);
            $task=(clone $level)->where('account_id',$me)->first();
            $delegated=false;
            if(!$task || $task->status!=='Menunggu'){
                $delegators=array_diff(Routing::delegators($me),[$tx->requester_id]);
                $proxy=$delegators ? (clone $level)->whereIn('account_id',$delegators)->where('status','Menunggu')->orderBy('id')->first() : null;
                if($proxy){ $task=$proxy; $delegated=true; }
            }
            abort_unless($task || ($r->user()->is_root && !$special),403,'Tugas ini milik approver lain atau belum giliran Anda.');
            abort_if($task && $task->status!=='Menunggu',409,'Keputusan sudah dicatat.');
            $decision=['status'=>$data['status'],'notes'=>$data['notes'] ?? null,'decided_at'=>now()];
            if($task) DB::table('approval_tasks')->where('id',$task->id)->update($decision+['acted_by'=>$delegated?$me:null]);
            else DB::table('approval_tasks')->insert($decision+['transaction_id'=>$txId,'round'=>$tx->round,'level'=>$tx->level,'mode'=>'override','account_id'=>$me]);
            if($special) Reimbursements::recordDecision($tx,$data,$me,$delegated ? $task->account_id : null);
            $approved=$data['status']==='Disetujui';
            if($approved && $task && $task->mode==='all' && (clone $level)->where('status','Menunggu')->exists()) return DB::table('approval_transactions')->find($txId);
            (clone $level)->where('status','Menunggu')->update(['status'=>'Dilewati']);
            if($approved && (clone $tasks)->where('level',$tx->level+1)->where('status','Terjadwal')->update(['status'=>'Menunggu'])){
                DB::table('approval_transactions')->where('id',$txId)->increment('level');
                $row=DB::table('approval_transactions')->find($txId);
                self::notifyLevel($row);
                return $row;
            }
            (clone $tasks)->where('status','Terjadwal')->update(['status'=>'Dilewati']);
            DB::table('approval_transactions')->where('id',$txId)->update(['status'=>$data['status']]);
            self::finish($tx->type,$tx->record_id,$data['status'],$me);
            return DB::table('approval_transactions')->find($txId);
        });
    }

    /** Explicit reassignment of a pending task, recorded in the audit log. */
    public static function reassign(Request $r,int $txId)
    {
        Access::check($r,'workflows','edit');
        $data=$r->validate(['from_account_id'=>'required|integer','to_account_id'=>'required|integer|different:from_account_id','reason'=>'required|string|max:500']);
        return DB::transaction(function() use($r,$txId,$data){
            $tx=DB::table('approval_transactions')->where('id',$txId)->lockForUpdate()->first();
            abort_unless($tx,404);
            abort_unless($tx->status==='Menunggu',409,'Hanya tugas yang masih berjalan yang dapat dialihkan.');
            $task=DB::table('approval_tasks')->where(['transaction_id'=>$txId,'round'=>$tx->round,'account_id'=>$data['from_account_id']])
                ->whereIn('status',['Menunggu','Terjadwal'])->first();
            abort_unless($task,404,'Tugas approver asal tidak ditemukan.');
            abort_unless(Routing::eligible($tx->type,collect([$data['to_account_id']]),$tx->requester_id)->isNotEmpty(),422,'Approver pengganti harus aktif, bukan pemohon, dan memiliki izin persetujuan.');
            abort_if(DB::table('approval_tasks')->where(['transaction_id'=>$txId,'round'=>$tx->round,'level'=>$task->level,'account_id'=>$data['to_account_id']])->exists(),409,'Approver pengganti sudah ditugaskan pada tahap ini.');
            DB::table('approval_tasks')->where('id',$task->id)->update(['account_id'=>$data['to_account_id'],'reassigned_from'=>$task->account_id,
                'notes'=>'Dialihkan: '.$data['reason']]);
            Access::audit($r->user()->id,'reassign','approval/'.$txId,$data['from_account_id'].'->'.$data['to_account_id']);
            if($tx->type==='reimbursements') Reimbursements::event($tx->record_id,$r->user()->id,'reassigned',null,null,$data['reason']);
            if($task->status==='Menunggu') self::notifyLevel($tx);
            return DB::table('approval_transactions')->find($txId);
        });
    }

    private static function finish(string $type,int $id,string $status,?int $actor=null): void
    {
        if($type==='reimbursements'){ Reimbursements::finish($id,$status,$actor); return; }
        if($type==='payslip-locks'){ \App\Modules\HRIS\Payroll\PayslipLocks::finish($id,$status); return; }
        $changes=['status'=>$status];
        if($type==='leave'){
            $changes['decided_at']=now();
            $leave=DB::table('leave_requests')->find($id);
            $leaveType=DB::table('leave_types')->where('id',$leave->leave_type_id)->first() ?? DB::table('leave_types')->where('name',$leave->type)->first();
            // The balance is deducted once, on final approval, with the days counted at submission.
            if($status==='Disetujui' && $leaveType && $leaveType->deducts_balance){
                $year=\Carbon\CarbonImmutable::parse($leave->start_date)->year;
                $employee=DB::table('employees')->find($leave->employee_id);
                $days=(int)($leave->days ?? \App\Modules\HRIS\Leave\LeaveBalances::count($employee,$leaveType,$leave->start_date,$leave->end_date));
                $balance=\App\Modules\HRIS\Leave\LeaveBalances::ensure($leave->employee_id,$leaveType,$year,$actor,true);
                if(!$balance){
                    abort_unless($leaveType->allow_negative,409,"Saldo {$leaveType->name} {$year} belum diatur.");
                    DB::table('balances')->insert(['employee_id'=>$leave->employee_id,'leave_type_id'=>$leaveType->id,'year'=>$year,'entitled'=>0,'carried'=>0,'days'=>0]);
                    $balance=DB::table('balances')->where(['employee_id'=>$leave->employee_id,'leave_type_id'=>$leaveType->id,'year'=>$year])->first();
                }
                abort_if(!$leaveType->allow_negative && $days>$balance->days,409,"Saldo {$leaveType->name} tidak mencukupi ({$balance->days} hari tersisa, dibutuhkan {$days} hari).");
                \App\Modules\HRIS\Leave\LeaveBalances::post($balance->id,'Pemakaian',-$days,"{$leaveType->name} {$leave->start_date} s.d. {$leave->end_date}",$actor,$leave->id);
            }
        }
        DB::table(self::TABLES[$type])->where('id',$id)->update($changes);
    }
}
