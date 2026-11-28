<?php

namespace App\Modules\HRIS\Reimbursement;

use App\Core\Approval\Process;
use App\Core\Approval\Routing;
use App\Core\Authorization\Access;
use App\Core\Authorization\Scope;
use App\Core\Notifications\Notify;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Employee reimbursements: drafts, private receipts, approval through Process and the status timeline.
 * General reimbursements never create ERP field claims or payments, so the field-claim books stay separate.
 */
class Reimbursements
{
    public const LABELS=['Draft'=>'Draf','Submitted'=>'Diajukan','Waiting Approval'=>'Menunggu persetujuan','Approved'=>'Disetujui',
        'Rejected'=>'Ditolak','Revision Required'=>'Perlu revisi','Processing Payment'=>'Sedang diproses untuk pembayaran',
        'Paid'=>'Sudah dibayar','Cancelled'=>'Dibatalkan'];
    public const EDITABLE=['Draft','Revision Required'];
    public const CANCELLABLE=['Draft','Waiting Approval','Revision Required'];
    public const TRANSFER='Transfer bank';
    public const EVENTS=['created'=>'Draf dibuat','updated'=>'Draf diperbarui','submitted'=>'Diajukan','resubmitted'=>'Diajukan ulang setelah revisi',
        'approved_step'=>'Disetujui pada tahap','approved'=>'Disetujui','rejected'=>'Ditolak','revision_requested'=>'Diminta revisi',
        'cancelled'=>'Dibatalkan','payment_started'=>'Masuk proses pembayaran','paid'=>'Sudah dibayar','reassigned'=>'Tugas approval dialihkan','rerouted'=>'Jalur persetujuan disusun ulang'];
    public const MAX_FILE_KB=6144;

    /* ---------- Reading ---------- */

    public static function settings(): array
    {
        $values=DB::table('system_settings')->whereIn('key',['reimbursement_payment_methods','reimbursement_max_attachments'])->where('enabled',true)->pluck('value','key');
        $methods=Access::list($values['reimbursement_payment_methods'] ?? 'Transfer bank,Tunai') ?: ['Transfer bank','Tunai'];
        return ['methods'=>$methods,'max_attachments'=>max(1,min(10,(int)($values['reimbursement_max_attachments'] ?? 5)))];
    }

    public function options(Request $r)
    {
        return self::settings()+['categories'=>DB::table('reimbursement_categories')->where('active',true)->whereNull('deleted_at')->orderBy('name')
            ->get(['id','code','name','description','max_amount','proof_required']),'transfer_method'=>self::TRANSFER,
            'max_file_mb'=>intdiv(self::MAX_FILE_KB,1024),'statuses'=>self::LABELS];
    }

    private static function base(): Builder
    {
        return DB::table('reimbursements as r')->join('employees as e','e.id','=','r.employee_id')
            ->leftJoin('reimbursement_categories as c','c.id','=','r.category_id')->leftJoin('departments as d','d.id','=','e.department_id')
            ->leftJoin('approval_transactions as tx',fn($j)=>$j->on('tx.record_id','=','r.id')->where('tx.type','=','reimbursements'))
            ->select('r.id','r.number','r.employee_id','r.account_id','r.category_id','r.transaction_date','r.amount','r.approved_amount','r.description',
                'r.payment_method','r.bank_name','r.account_holder','r.account_last4','r.status','r.version','r.submitted_at','r.decided_at','r.paid_at',
                'r.cancelled_at','r.created_at','r.updated_at','e.name as employee_name','e.code as employee_code','e.department_id',
                DB::raw('coalesce(d.name, e.department) as department'),'c.name as category','c.active as category_active','c.deleted_at as category_deleted',
                'tx.id as transaction_id','tx.level as approval_level','tx.round as approval_round','tx.status as approval_status','tx.snapshot');
    }

    /** Accounts whose pending tasks the user may act on: the user and active delegators. */
    private static function actors(Request $r): array
    {
        return array_merge([$r->user()->id],Routing::delegators($r->user()->id));
    }

    public function index(Request $r)
    {
        $f=$r->validate(['view'=>'nullable|in:mine,tasks,all,payments','q'=>'nullable|string|max:100','status'=>'nullable|string|max:30',
            'category_id'=>'nullable|integer','department_id'=>'nullable|integer','from'=>'nullable|date_format:Y-m-d','to'=>'nullable|date_format:Y-m-d',
            'page'=>'nullable|integer|min:1','per_page'=>'nullable|integer|between:1,100']);
        $view=$f['view'] ?? ($r->boolean('mine') ? 'mine' : 'all');
        if($view!=='payments') Access::check($r,'reimbursements');
        $query=self::base();
        $me=$r->user()->id;
        match($view){
            'mine'=>$query->where('r.account_id',$me),
            'tasks'=>$query->whereExists(fn($q)=>$q->selectRaw('1')->from('approval_tasks as t')->whereColumn('t.transaction_id','tx.id')
                ->whereColumn('t.round','tx.round')->whereColumn('t.level','tx.level')->where('t.status','Menunggu')->whereIn('t.account_id',self::actors($r)))
                ->where('tx.status','Menunggu')->where('r.account_id','!=',$me),
            'payments'=>(function() use($r,$query){ Access::check($r,'reimbursement-payments'); $query->whereIn('r.status',['Approved','Processing Payment','Paid']); })(),
            default=>(function() use($r,$query,$me){
                Scope::apply($query,'r.employee_id',$r,'reimbursements');
                $query->where(fn($q)=>$q->where('r.status','!=','Draft')->orWhere('r.account_id',$me));
            })(),
        };
        if(!empty($f['q'])){
            $term='%'.mb_strtolower($f['q']).'%';
            $query->where(fn($q)=>$q->whereRaw('lower(r.number) like ?',[$term])->orWhereRaw('lower(e.name) like ?',[$term]));
        }
        if(!empty($f['status'])) $query->where('r.status',$f['status']);
        if(!empty($f['category_id'])) $query->where('r.category_id',$f['category_id']);
        if(!empty($f['department_id'])) $query->where('e.department_id',$f['department_id']);
        if(!empty($f['from'])) $query->where('r.transaction_date','>=',$f['from']);
        if(!empty($f['to'])) $query->where('r.transaction_date','<=',$f['to']);
        $perPage=$f['per_page'] ?? 25; $page=$f['page'] ?? 1;
        $total=(clone $query)->count();
        $rows=$query->orderByRaw("case when r.status = 'Draft' then 0 else 1 end")->orderByDesc('r.id')->forPage($page,$perPage)->get();
        return ['data'=>$rows->map(fn($row)=>self::present($row,$r))->values(),
            'meta'=>['total'=>$total,'page'=>$page,'per_page'=>$perPage,'pages'=>max(1,(int)ceil($total/$perPage)),'view'=>$view]];
    }

    /** Flat rows for CSV export and print, already scoped and without bank details. */
    public static function report(Request $r,string $menu)
    {
        $query=self::base();
        if($menu==='reimbursement-payments') $query->whereIn('r.status',['Approved','Processing Payment','Paid']);
        else { Scope::apply($query,'r.employee_id',$r,'reimbursements'); $query->where('r.status','!=','Draft'); }
        return $query->orderByDesc('r.id')->get()->map(fn($row)=>['number'=>$row->number,'employee'=>$row->employee_name,'department'=>$row->department,
            'category'=>$row->category,'transaction_date'=>$row->transaction_date,'amount'=>$row->amount,'approved_amount'=>$row->approved_amount,
            'status'=>self::LABELS[$row->status] ?? $row->status,'submitted_at'=>$row->submitted_at,'paid_at'=>$row->paid_at]);
    }

    private static function steps(?string $snapshot): array
    {
        $data=json_decode($snapshot ?? '{}',true) ?: [];
        return array_values(array_filter($data['steps'] ?? [],fn($s)=>!$s['skipped']));
    }

    private static function present(object $row,Request $r): array
    {
        $steps=self::steps($row->snapshot);
        $stage=$row->approval_status==='Menunggu' ? ($steps[$row->approval_level-1]['name'] ?? 'Tahap '.$row->approval_level) : null;
        $waiting=$stage ? DB::table('approval_tasks as t')->join('accounts as a','a.id','=','t.account_id')->where(['t.transaction_id'=>$row->transaction_id,
            't.round'=>$row->approval_round,'t.level'=>$row->approval_level,'t.status'=>'Menunggu'])->selectRaw('coalesce(a.name, a.email) as who')->pluck('who')->all() : [];
        return ['id'=>$row->id,'number'=>$row->number,'employee_id'=>$row->employee_id,'employee_name'=>$row->employee_name,'employee_code'=>$row->employee_code,
            'department'=>$row->department,'category_id'=>$row->category_id,'category'=>$row->category,
            'category_active'=>$row->category_id ? (bool)$row->category_active && !$row->category_deleted : null,
            'transaction_date'=>$row->transaction_date,'amount'=>$row->amount===null?null:(int)$row->amount,
            'approved_amount'=>$row->approved_amount===null?null:(int)$row->approved_amount,'status'=>$row->status,'status_label'=>self::LABELS[$row->status] ?? $row->status,
            'stage'=>$stage,'waiting_for'=>$waiting,'submitted_at'=>$row->submitted_at,'paid_at'=>$row->paid_at,'version'=>(int)$row->version,
            'mine'=>$row->account_id==$r->user()->id,
            'attachment_count'=>DB::table('reimbursement_attachments')->where('reimbursement_id',$row->id)->whereNull('removed_at')->count()];
    }

    /** Requester, employees in scope, assigned or past approvers and Finance after approval may read a request. */
    private static function visible(Request $r,object $row): bool
    {
        $me=$r->user()->id;
        if($row->account_id==$me || $r->user()->is_root) return true;
        if($row->status==='Draft') return false;
        if(Access::can($r,'reimbursements') && Scope::allows($r,'reimbursements',$row->employee_id)) return true;
        if(Access::can($r,'reimbursement-payments') && in_array($row->status,['Approved','Processing Payment','Paid'],true)) return true;
        return DB::table('approval_tasks as t')->join('approval_transactions as tx','tx.id','=','t.transaction_id')
            ->where('tx.type','reimbursements')->where('tx.record_id',$row->id)->whereIn('t.account_id',self::actors($r))->exists();
    }

    private static function load(Request $r,int $id,bool $lock=false): object
    {
        $query=DB::table('reimbursements')->where('id',$id);
        $row=($lock ? $query->lockForUpdate() : $query)->first();
        abort_unless($row && self::visible($r,$row),404,'Pengajuan tidak ditemukan.');
        return $row;
    }

    private static function owned(Request $r,int $id): object
    {
        $row=self::load($r,$id,true);
        abort_unless($row->account_id==$r->user()->id,403,'Hanya pemohon yang dapat mengubah pengajuan ini.');
        return $row;
    }

    /** Full account numbers are limited to the requester and Finance staff who process payments. */
    private static function bankVisible(Request $r,object $row): bool
    {
        return $row->account_id==$r->user()->id || Access::can($r,'reimbursement-payments','pay');
    }

    public static function reveal(?string $cipher): ?string
    {
        if(!$cipher) return null;
        try { return Crypt::decryptString($cipher); } catch(\Throwable) { return null; }
    }

    public function show(Request $r,int $id)
    {
        $record=self::load($r,$id);
        $row=self::base()->where('r.id',$id)->first();
        $data=self::present($row,$r);
        $me=$r->user()->id; $owner=$record->account_id==$me;
        $data['description']=$row->description;
        $data['payment_method']=$row->payment_method;
        $data['bank_name']=$row->bank_name;
        $data['account_holder']=$row->account_holder;
        $data['account_number']=self::bankVisible($r,$record) ? self::reveal($record->account_number) : null;
        $data['account_masked']=$row->account_last4 ? '•••• '.$row->account_last4 : null;
        $data['attachments']=DB::table('reimbursement_attachments')->where('reimbursement_id',$id)->orderBy('id')
            ->get(['id','mime','size','width','height','created_at','removed_at'])->map(fn($a)=>(array)$a+['url'=>"reimbursements/$id/attachments/{$a->id}"]);
        $snapshot=json_decode($row->snapshot ?? '{}',true) ?: [];
        $tasks=$row->transaction_id ? DB::table('approval_tasks as t')->join('accounts as a','a.id','=','t.account_id')->leftJoin('accounts as d','d.id','=','t.acted_by')
            ->where('t.transaction_id',$row->transaction_id)->orderBy('t.round')->orderBy('t.level')->orderBy('t.id')
            ->get(['t.id','t.round','t.level','t.status','t.notes','t.decided_at','t.account_id',DB::raw('coalesce(a.name, a.email) as approver'),DB::raw('coalesce(d.name, d.email) as delegate')]) : collect();
        $steps=self::steps($row->snapshot);
        $data['approval']=$row->transaction_id ? ['status'=>$row->approval_status,'round'=>(int)$row->approval_round,'level'=>(int)$row->approval_level,
            'rule'=>$snapshot['rule']['name'] ?? null,'organization'=>array_intersect_key($snapshot['organization'] ?? [],array_flip(['name','code','department','position','office','manager_chain'])),
            'steps'=>array_map(fn($step,$i)=>['level'=>$i+1,'name'=>$step['name'],'mode'=>$step['mode'],
                'approvers'=>$tasks->where('round',$row->approval_round)->where('level',$i+1)->map(fn($t)=>['name'=>$t->approver,'status'=>$t->status,'delegate'=>$t->delegate])->values()],$steps,array_keys($steps)),
            'history'=>$tasks->whereNotNull('decided_at')->map(fn($t)=>['round'=>$t->round,'level'=>$t->level,'stage'=>$steps[$t->level-1]['name'] ?? 'Tahap '.$t->level,
                'approver'=>$t->approver,'delegate'=>$t->delegate,'status'=>$t->status,'notes'=>$t->notes,'decided_at'=>$t->decided_at])->values()] : null;
        $data['timeline']=DB::table('reimbursement_events as v')->leftJoin('accounts as a','a.id','=','v.actor_id')->where('reimbursement_id',$id)->orderBy('v.id')
            ->get(['v.id','v.action','v.from_status','v.to_status','v.notes','v.created_at',DB::raw('coalesce(a.name, a.email) as actor')])
            ->map(fn($e)=>(array)$e+['label'=>self::EVENTS[$e->action] ?? $e->action,'to_label'=>self::LABELS[$e->to_status] ?? null]);
        $data['versions']=DB::table('reimbursement_versions')->where('reimbursement_id',$id)->orderBy('version')->get(['version','data','created_at'])
            ->map(fn($v)=>['version'=>$v->version,'created_at'=>$v->created_at,'data'=>json_decode($v->data,true)]);
        $payment=DB::table('reimbursement_payments')->where('reimbursement_id',$id)->first();
        $finance=Access::can($r,'reimbursement-payments');
        $data['payment']=$payment && ($owner || $finance) ? ['status'=>$payment->status,'amount'=>(int)$payment->amount,'paid_on'=>$payment->paid_on,'reference'=>$payment->reference,
            'payment_method'=>$payment->payment_method,'bank_name'=>$payment->bank_name,'account_holder'=>$payment->account_holder,
            'account_number'=>($owner || Access::can($r,'reimbursement-payments','pay')) ? self::reveal($payment->account_number) : null,
            'account_masked'=>$payment->account_last4 ? '•••• '.$payment->account_last4 : null,'has_proof'=>(bool)$payment->proof_path,
            'started_at'=>$payment->started_at,'paid_at'=>$payment->paid_at] : null;
        $pending=$row->approval_status==='Menunggu' && !$owner && DB::table('approval_tasks')->where(['transaction_id'=>$row->transaction_id,
            'round'=>$row->approval_round,'level'=>$row->approval_level,'status'=>'Menunggu'])->whereIn('account_id',self::actors($r))->exists();
        $pay=Access::can($r,'reimbursement-payments','pay') && !$owner;
        $data['can']=['edit'=>$owner && in_array($record->status,self::EDITABLE,true) && Access::can($r,'reimbursements','edit'),
            'submit'=>$owner && in_array($record->status,self::EDITABLE,true) && Access::can($r,'reimbursements','create'),
            'cancel'=>$owner && in_array($record->status,self::CANCELLABLE,true),'delete'=>$owner && $record->status==='Draft' && Access::can($r,'reimbursements','delete'),
            'approve'=>$pending && Access::can($r,'reimbursements','approve'),'reject'=>$pending && Access::can($r,'reimbursements','reject'),
            'revise'=>$pending && Access::can($r,'reimbursements','revise'),
            'start_payment'=>$pay && $record->status==='Approved','complete_payment'=>$pay && $record->status==='Processing Payment'];
        return $data;
    }

    public static function summary(int $id): ?array
    {
        $row=self::base()->where('r.id',$id)->first();
        return $row ? ['nomor'=>$row->number,'karyawan'=>$row->employee_name,'kategori'=>$row->category,'tanggal'=>$row->transaction_date,
            'nominal'=>$row->amount,'disetujui'=>$row->approved_amount,'status'=>self::LABELS[$row->status] ?? $row->status,'keterangan'=>$row->description] : null;
    }

    /* ---------- Drafts ---------- */

    private function rules(Request $r): array
    {
        return ['category_id'=>'nullable|integer','transaction_date'=>'nullable|date_format:Y-m-d|before_or_equal:'.now(config('hris.timezone'))->toDateString(),
            'amount'=>'nullable|integer|between:1,1000000000000','description'=>'nullable|string|max:1000',
            'payment_method'=>['nullable','string',\Illuminate\Validation\Rule::in(self::settings()['methods'])],
            'bank_name'=>'nullable|string|max:80','account_holder'=>'nullable|string|max:120','account_number'=>['nullable','string','regex:/^[0-9][0-9 \-]{4,33}$/']];
    }

    private function fill(array $data): array
    {
        if(array_key_exists('category_id',$data) && $data['category_id'])
            abort_unless(DB::table('reimbursement_categories')->where('id',$data['category_id'])->where('active',true)->whereNull('deleted_at')->exists(),422,'Pilih kategori yang aktif.');
        if(array_key_exists('account_number',$data)){
            $digits=preg_replace('/\D/','',(string)$data['account_number']);
            $data['account_number']=$digits ? Crypt::encryptString($digits) : null;
            $data['account_last4']=$digits ? substr($digits,-4) : null;
        }
        return $data;
    }

    public function store(Request $r)
    {
        $data=$r->validate(['client_uuid'=>'required|uuid']+$this->rules($r));
        $employee=$r->user()->employee_id;
        abort_unless($employee,422,'Hubungkan akun dengan profil karyawan untuk mengajukan reimbursement.');
        return DB::transaction(function() use($r,$data,$employee){
            $existing=DB::table('reimbursements')->where(['account_id'=>$r->user()->id,'client_uuid'=>$data['client_uuid']])->value('id');
            if($existing) return $this->show($r,$existing);
            $values=$this->fill(array_intersect_key($data,$this->rules($r)));
            $id=DB::table('reimbursements')->insertGetId($values+['employee_id'=>$employee,'account_id'=>$r->user()->id,'client_uuid'=>$data['client_uuid'],
                'status'=>'Draft','created_at'=>now(),'updated_at'=>now()]);
            DB::table('reimbursements')->where('id',$id)->update(['number'=>'RB-'.now(config('hris.timezone'))->format('Ym').'-'.str_pad((string)$id,6,'0',STR_PAD_LEFT)]);
            self::event($id,$r->user()->id,'created',null,'Draft');
            return $this->show($r,$id);
        });
    }

    public function update(Request $r,int $id)
    {
        $data=$r->validate($this->rules($r)+['version'=>'nullable|integer']);
        return DB::transaction(function() use($r,$id,$data){
            $row=self::owned($r,$id);
            abort_unless(in_array($row->status,self::EDITABLE,true),409,'Pengajuan hanya dapat diubah saat draf atau perlu revisi.');
            abort_if(isset($data['version']) && $data['version']!=$row->version,409,'Pengajuan berubah di perangkat lain. Muat ulang sebelum menyimpan.');
            $values=$this->fill(array_intersect_key($data,$this->rules($r)));
            if($values){
                DB::table('reimbursements')->where('id',$id)->update($values+['updated_at'=>now()]);
                if($row->status==='Revision Required') self::event($id,$r->user()->id,'updated',$row->status,$row->status,null,['fields'=>array_keys(array_diff_key($values,['account_last4'=>1]))]);
            }
            return $this->show($r,$id);
        });
    }

    public function destroy(Request $r,int $id)
    {
        Access::check($r,'reimbursements','delete');
        DB::transaction(function() use($r,$id){
            $row=self::owned($r,$id);
            abort_unless($row->status==='Draft',409,'Hanya draf yang dapat dihapus. Gunakan pembatalan untuk pengajuan yang sudah dikirim.');
            abort_if(DB::table('reimbursement_versions')->where('reimbursement_id',$id)->exists(),409,'Pengajuan memiliki riwayat. Gunakan pembatalan.');
            $paths=DB::table('reimbursement_attachments')->where('reimbursement_id',$id)->pluck('path')->all();
            foreach(['reimbursement_attachments','reimbursement_events'] as $table) DB::table($table)->where('reimbursement_id',$id)->delete();
            DB::table('reimbursements')->where('id',$id)->delete();
            foreach ($paths as $path) ReimbursementFiles::delete($path);
        });
        return response()->noContent();
    }

    /* ---------- Attachments ---------- */

    public function attach(Request $r,int $id)
    {
        $data=$r->validate(['client_uuid'=>'required|uuid','file'=>'required|file|max:'.self::MAX_FILE_KB.'|mimes:jpg,jpeg,png']);
        $bytes=$data['file']->getContent();
        $info=@getimagesizefromstring($bytes);
        abort_unless($info && in_array($info[2],[IMAGETYPE_JPEG,IMAGETYPE_PNG],true) && $info[0]>=200 && $info[1]>=200 && $info[0]<=12000 && $info[1]<=12000,422,
            'Bukti harus foto JPEG atau PNG yang terbaca (minimal 200 piksel).');
        $mime=$info[2]===IMAGETYPE_PNG ? 'image/png' : 'image/jpeg';
        return DB::transaction(function() use($r,$id,$data,$bytes,$info,$mime){
            $row=self::owned($r,$id);
            $prior=DB::table('reimbursement_attachments')->where(['reimbursement_id'=>$id,'client_uuid'=>$data['client_uuid']])->first();
            if($prior) return self::attachment($prior,$id);
            abort_unless(in_array($row->status,self::EDITABLE,true),409,'Lampiran hanya dapat diubah saat draf atau perlu revisi.');
            $count=DB::table('reimbursement_attachments')->where('reimbursement_id',$id)->whereNull('removed_at')->count();
            abort_if($count>=self::settings()['max_attachments'],422,'Jumlah lampiran sudah mencapai batas '.self::settings()['max_attachments'].'.');
            $path="reimbursements/$id/".$data['client_uuid'].($mime==='image/png'?'.png':'.jpg');
            $path=ReimbursementFiles::put($path,$bytes);
            $aid=DB::table('reimbursement_attachments')->insertGetId(['reimbursement_id'=>$id,'client_uuid'=>$data['client_uuid'],'path'=>$path,'mime'=>$mime,
                'size'=>strlen($bytes),'width'=>$info[0],'height'=>$info[1],'sha256'=>hash('sha256',$bytes),'uploaded_by'=>$r->user()->id,'created_at'=>now()]);
            DB::table('reimbursements')->where('id',$id)->update(['updated_at'=>now()]);
            return self::attachment(DB::table('reimbursement_attachments')->find($aid),$id);
        });
    }

    private static function attachment(object $a,int $id): array
    {
        return ['id'=>$a->id,'mime'=>$a->mime,'size'=>$a->size,'width'=>$a->width,'height'=>$a->height,'created_at'=>$a->created_at,'removed_at'=>$a->removed_at,
            'url'=>"reimbursements/$id/attachments/{$a->id}"];
    }

    public function detach(Request $r,int $id,int $attachment)
    {
        DB::transaction(function() use($r,$id,$attachment){
            $row=self::owned($r,$id);
            abort_unless(in_array($row->status,self::EDITABLE,true),409,'Lampiran hanya dapat diubah saat draf atau perlu revisi.');
            $file=DB::table('reimbursement_attachments')->where(['id'=>$attachment,'reimbursement_id'=>$id])->whereNull('removed_at')->first();
            abort_unless($file,404);
            if(DB::table('reimbursement_versions')->where('reimbursement_id',$id)->exists()){
                DB::table('reimbursement_attachments')->where('id',$attachment)->update(['removed_at'=>now()]);
                return null;
            }
            DB::table('reimbursement_attachments')->where('id',$attachment)->delete();
            ReimbursementFiles::delete($file->path);
        });
        return response()->noContent();
    }

    public function file(Request $r,int $id,int $attachment)
    {
        self::load($r,$id);
        $file=DB::table('reimbursement_attachments')->where(['id'=>$attachment,'reimbursement_id'=>$id])->first();
        abort_unless($file,404);
        return response(ReimbursementFiles::read($file->path),200,['Content-Type'=>$file->mime,'Cache-Control'=>'private, no-store',
            'X-Content-Type-Options'=>'nosniff','Content-Disposition'=>'inline; filename="bukti-'.$attachment.($file->mime==='image/png'?'.png':'.jpg').'"']);
    }

    /* ---------- Workflow ---------- */

    public function submit(Request $r,int $id)
    {
        Access::check($r,'reimbursements','create');
        $data=$r->validate(['version'=>'required|integer|min:1']);
        return DB::transaction(function() use($r,$id,$data){
            $row=self::owned($r,$id);
            // A retry after a lost response finds the version already submitted and returns the current state.
            if(!in_array($row->status,self::EDITABLE,true)){
                abort_unless(DB::table('reimbursement_versions')->where(['reimbursement_id'=>$id,'version'=>$data['version']])->exists(),409,'Status pengajuan sudah berubah. Muat ulang.');
                return $this->show($r,$id);
            }
            abort_unless($data['version']==$row->version,409,'Pengajuan berubah di perangkat lain. Muat ulang sebelum mengirim.');
            $category=DB::table('reimbursement_categories')->where('id',$row->category_id)->first();
            $errors=[];
            if(!$category || !$category->active || $category->deleted_at) $errors[]='Pilih kategori yang aktif.';
            if(!$row->transaction_date) $errors[]='Isi tanggal transaksi.';
            elseif($row->transaction_date>now(config('hris.timezone'))->toDateString()) $errors[]='Tanggal transaksi tidak boleh di masa depan.';
            if(!$row->amount || $row->amount<1) $errors[]='Isi nominal pengeluaran.';
            elseif($category && $category->max_amount!==null && $row->amount>$category->max_amount)
                $errors[]='Nominal melebihi batas kategori '.$category->name.' (Rp'.number_format($category->max_amount,0,',','.').').';
            if(mb_strlen(trim((string)$row->description))<3) $errors[]='Isi deskripsi pengeluaran.';
            if(!$row->payment_method || !in_array($row->payment_method,self::settings()['methods'],true)) $errors[]='Pilih metode pembayaran.';
            elseif($row->payment_method===self::TRANSFER && (!$row->bank_name || !$row->account_holder || !$row->account_number)) $errors[]='Lengkapi bank, nama pemilik dan nomor rekening penerima.';
            $files=DB::table('reimbursement_attachments')->where('reimbursement_id',$id)->whereNull('removed_at')->orderBy('id')->pluck('id')->all();
            if((!$category || $category->proof_required) && !$files) $errors[]='Lampirkan minimal satu foto bukti transaksi.';
            abort_if($errors,422,implode(' ',$errors));
            $context=['category_id'=>$row->category_id,'amount'=>(int)$row->amount];
            $first=$row->status==='Draft';
            DB::table('reimbursements')->where('id',$id)->update(['status'=>'Waiting Approval','submitted_at'=>now(),'approved_amount'=>null,'updated_at'=>now()]);
            DB::table('reimbursement_versions')->insert(['reimbursement_id'=>$id,'version'=>$row->version,'actor_id'=>$r->user()->id,'created_at'=>now(),
                'data'=>json_encode(['category_id'=>$row->category_id,'category'=>$category->name,'transaction_date'=>$row->transaction_date,'amount'=>(int)$row->amount,
                    'description'=>$row->description,'payment_method'=>$row->payment_method,'bank_name'=>$row->bank_name,'account_holder'=>$row->account_holder,
                    'account_last4'=>$row->account_last4,'attachments'=>$files],JSON_UNESCAPED_UNICODE)]);
            self::event($id,$r->user()->id,$first?'submitted':'resubmitted',$row->status,'Waiting Approval',null,['version'=>$row->version]);
            if($first) Process::begin('reimbursements',$id,$r->user(),$context);
            else {
                $tx=DB::table('approval_transactions')->where(['type'=>'reimbursements','record_id'=>$id])->lockForUpdate()->first();
                $result=Process::restart($tx,$r->user(),$context);
                if($result->rerouted) self::event($id,null,'rerouted',null,null,'Kategori atau nominal berubah sehingga aturan persetujuan baru digunakan.');
            }
            $number=DB::table('reimbursements')->where('id',$id)->value('number');
            Notify::send([$r->user()->id],'reimbursement.submitted',"Pengajuan $number terkirim",'Pengajuan menunggu persetujuan.','reimbursements/'.$id);
            return $this->show($r,$id);
        });
    }

    public function cancel(Request $r,int $id)
    {
        $data=$r->validate(['reason'=>'nullable|string|max:500']);
        return DB::transaction(function() use($r,$id,$data){
            $row=self::owned($r,$id);
            if($row->status==='Cancelled') return $this->show($r,$id);
            abort_unless(in_array($row->status,self::CANCELLABLE,true),409,'Pengajuan yang sudah disetujui atau diputuskan tidak dapat dibatalkan.');
            $tx=DB::table('approval_transactions')->where(['type'=>'reimbursements','record_id'=>$id])->lockForUpdate()->first();
            if($tx && in_array($tx->status,['Menunggu','Revisi'],true)){
                DB::table('approval_tasks')->where(['transaction_id'=>$tx->id,'round'=>$tx->round])->whereIn('status',['Menunggu','Terjadwal'])->update(['status'=>'Dibatalkan']);
                DB::table('approval_transactions')->where('id',$tx->id)->update(['status'=>'Dibatalkan']);
            }
            DB::table('reimbursements')->where('id',$id)->update(['status'=>'Cancelled','cancelled_at'=>now(),'updated_at'=>now()]);
            self::event($id,$r->user()->id,'cancelled',$row->status,'Cancelled',$data['reason'] ?? null);
            return $this->show($r,$id);
        });
    }

    public function decide(Request $r,int $id)
    {
        $row=self::load($r,$id);
        $tx=DB::table('approval_transactions')->where(['type'=>'reimbursements','record_id'=>$row->id])->value('id');
        abort_unless($tx,409,'Pengajuan belum dikirim.');
        Process::decide($r,$tx);
        return $this->show($r,$id);
    }

    /** Called by Process::decide inside its transaction, before the next level opens. */
    public static function recordDecision(object $tx,array $data,int $actor,?int $onBehalfOf): void
    {
        $row=DB::table('reimbursements')->where('id',$tx->record_id)->lockForUpdate()->first();
        abort_unless($row && $row->status==='Waiting Approval',409,'Status pengajuan sudah berubah.');
        $steps=self::steps($tx->snapshot);
        $stage=$steps[$tx->level-1]['name'] ?? 'Tahap '.$tx->level;
        if($data['status']==='Disetujui'){
            $current=$row->approved_amount ?? $row->amount;
            $amount=$data['approved_amount'] ?? $current;
            abort_if($amount>$current,422,'Nominal disetujui tidak boleh melebihi nominal yang diajukan atau disetujui tahap sebelumnya.');
            abort_if($amount<$current && blank($data['notes'] ?? null),422,'Isi catatan saat mengurangi nominal yang disetujui.');
            DB::table('reimbursements')->where('id',$row->id)->update(['approved_amount'=>$amount,'updated_at'=>now()]);
        }
        $action=['Disetujui'=>'approved_step','Ditolak'=>'rejected','Revisi'=>'revision_requested'][$data['status']];
        $meta=['level'=>$tx->level,'stage'=>$stage,'round'=>$tx->round]+($onBehalfOf ? ['on_behalf_of'=>DB::table('accounts')->where('id',$onBehalfOf)->value('email')] : [])
            +(isset($amount) && $amount!=($row->approved_amount ?? $row->amount) ? ['approved_amount'=>$amount] : []);
        $to=['Disetujui'=>null,'Ditolak'=>'Rejected','Revisi'=>'Revision Required'][$data['status']];
        self::event($row->id,$actor,$action,$row->status,$to,$data['notes'] ?? null,$meta);
    }

    public static function finish(int $id,string $status,?int $actor): void
    {
        $row=DB::table('reimbursements')->where('id',$id)->first();
        $target=['Disetujui'=>'Approved','Ditolak'=>'Rejected','Revisi'=>'Revision Required'][$status];
        $changes=['status'=>$target,'decided_at'=>now(),'updated_at'=>now()];
        if($target==='Approved') $changes['approved_amount']=$row->approved_amount ?? $row->amount;
        if($target==='Revision Required') $changes['version']=$row->version+1;
        DB::table('reimbursements')->where('id',$id)->update($changes);
        // Rejection and revision requests were already recorded with their notes by recordDecision().
        if($target==='Approved') self::event($id,$actor,'approved',$row->status,$target,null,['approved_amount'=>$changes['approved_amount']]);
        $link='reimbursements/'.$id;
        $notes=DB::table('reimbursement_events')->where('reimbursement_id',$id)->whereNotNull('notes')->orderByDesc('id')->value('notes');
        match($target){
            'Approved'=>(function() use($row,$link){
                Notify::send([$row->account_id],'reimbursement.approved',"Pengajuan {$row->number} disetujui",'Menunggu proses pembayaran oleh Finance.',$link);
                Notify::send(self::financeAccounts(),'reimbursement.payment_due',"Pengajuan {$row->number} siap dibayar",null,$link);
            })(),
            'Rejected'=>Notify::send([$row->account_id],'reimbursement.rejected',"Pengajuan {$row->number} ditolak",$notes,$link),
            default=>Notify::send([$row->account_id],'reimbursement.revision',"Pengajuan {$row->number} perlu revisi",$notes,$link),
        };
    }

    /** Active accounts whose effective access includes processing reimbursement payments. */
    public static function financeAccounts(): array
    {
        $menu=DB::table('menus')->where('code','reimbursement-payments')->value('id');
        $roles=DB::table('role_permissions as rp')->join('permissions as p','p.id','=','rp.permission_id')->where('p.menu_id',$menu)->where('p.action','pay')->pluck('rp.role_id');
        $candidates=DB::table('accounts as a')->join('roles','roles.id','=','a.role_id')->leftJoin('employees as e','e.id','=','a.employee_id')
            ->leftJoin('positions as p','p.id','=','e.position_id')->where('a.active',true)->whereNull('a.deleted_at')
            ->where(fn($q)=>$q->whereIn('a.role_id',$roles)->orWhereIn('p.role_id',$roles)->orWhereIn('a.id',DB::table('account_overrides')->select('account_id')->where('menu_id',$menu)))
            ->get(['a.id','a.role_id','a.employee_id','roles.is_root']);
        return $candidates->filter(fn($a)=>in_array('pay',Access::menus($a)['reimbursement-payments']['actions'] ?? [],true))->pluck('id')->all();
    }

    public static function event(int $id,?int $actor,string $action,?string $from,?string $to,?string $notes=null,array $meta=[]): void
    {
        DB::table('reimbursement_events')->insert(['reimbursement_id'=>$id,'actor_id'=>$actor,'action'=>$action,'from_status'=>$from,'to_status'=>$to,
            'notes'=>$notes,'meta'=>$meta ? json_encode($meta,JSON_UNESCAPED_UNICODE) : null,'created_at'=>now()]);
    }
}
