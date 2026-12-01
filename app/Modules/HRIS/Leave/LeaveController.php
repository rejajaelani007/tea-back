<?php

namespace App\Modules\HRIS\Leave;

use App\Core\Approval\Routing;
use App\Shared\EmployeeRecords;
use App\Shared\Uploads;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Leave and personal permit requests. Both share leave_requests and the "leave" approval flow; a type with
 * kind "permit" requires a category and a photo and may cover a few hours on one day. Balances are only
 * deducted on final approval (Process::finish); pending requests are reserved, cancelled ones released.
 */
class LeaveController
{
    public const STATUSES = ['Menunggu', 'Disetujui', 'Ditolak', 'Dibatalkan'];
    private const MESSAGES = ['required' => ':attribute wajib diisi.', 'date_format' => 'Format :attribute tidak valid.',
        'after_or_equal' => ':attribute tidak boleh sebelum tanggal mulai.', 'after' => ':attribute harus setelah jam mulai.',
        'required_with' => 'Isi jam mulai dan jam selesai, atau kosongkan keduanya.', 'max' => ':attribute terlalu panjang.',
        'attachments.max' => 'Maksimal 3 lampiran.', 'exists' => ':attribute tidak ditemukan.'];
    private const ATTRIBUTES = ['type' => 'Jenis pengajuan', 'start_date' => 'Tanggal mulai', 'end_date' => 'Tanggal selesai', 'reason' => 'Alasan',
        'start_time' => 'Jam mulai', 'end_time' => 'Jam selesai', 'permit_category_id' => 'Kategori izin', 'attachments' => 'Lampiran'];

    public function index(Request $r)
    {
        $rows = EmployeeRecords::visible('leave_requests', $r)
            ->leftJoin('permit_categories as pc', 'pc.id', '=', 'leave_requests.permit_category_id')
            ->leftJoin('leave_types as lt', 'lt.id', '=', 'leave_requests.leave_type_id')
            ->addSelect('pc.name as category', DB::raw("coalesce(lt.kind, 'leave') as kind"))
            ->orderByDesc('leave_requests.id')->get();
        $files = DB::table('leave_attachments')->whereIn('leave_request_id', $rows->pluck('id'))->orderBy('id')->get(['id', 'leave_request_id', 'mime'])->groupBy('leave_request_id');
        foreach ($rows as $row) $row->attachments = self::links($row->id, $files->get($row->id, collect()));
        return $rows;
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
        foreach (['start_time', 'end_time', 'permit_category_id'] as $field) if ($r->input($field) === '') $r->merge([$field => null]);
        $data = $r->validate($this->rules() + ['reason' => 'required|string|max:500', 'permit_category_id' => 'nullable|integer',
            'start_time' => 'nullable|date_format:H:i|required_with:end_time', 'end_time' => 'nullable|date_format:H:i|required_with:start_time|after:start_time',
            'attachments' => 'nullable|array|max:3', 'attachments.*' => 'file'], self::MESSAGES, self::ATTRIBUTES);
        $type = DB::table('leave_types')->where('name', $data['type'])->first();
        $permit = ($type->kind ?? 'leave') === 'permit';
        $uploads = array_values($r->file('attachments', []));
        if ($permit) {
            $category = DB::table('permit_categories')->where(['id' => $data['permit_category_id'] ?? 0, 'active' => true])->exists();
            if (!$category) throw ValidationException::withMessages(['permit_category_id' => 'Pilih kategori izin yang aktif.']);
            if (!$uploads) throw ValidationException::withMessages(['attachments' => 'Foto bukti wajib dilampirkan untuk pengajuan izin.']);
            if (!empty($data['start_time']) && $data['start_date'] !== $data['end_date'])
                throw ValidationException::withMessages(['end_date' => 'Izin per jam hanya untuk satu tanggal. Samakan tanggal mulai dan selesai.']);
        } elseif (!empty($data['start_time']) || !empty($data['permit_category_id'])) {
            throw ValidationException::withMessages(['type' => 'Jam dan kategori hanya berlaku untuk pengajuan izin.']);
        }
        // Inspect every file before writing anything; permits accept photos only, leave also accepts PDF documents.
        $files = array_map(fn ($file, $i) => Uploads::inspect($file, "attachments.$i", !$permit), $uploads, array_keys($uploads));
        return DB::transaction(function () use ($r, $data, $permit, $files) {
            $employee = DB::table('employees')->where('id',$r->user()->employee_id)->lockForUpdate()->first();
            abort_unless($employee,422,'Hubungkan akun dengan karyawan terlebih dahulu.');
            $overlaps = DB::table('leave_requests')->where('employee_id',$employee->id)->whereNotIn('status',['Ditolak','Dibatalkan'])
                ->where('start_date','<=',$data['end_date'])->where('end_date','>=',$data['start_date'])->exists();
            abort_if($overlaps,409,'Sudah ada pengajuan cuti atau izin pada periode tersebut.');
            [$type,$days]=$this->evaluate($employee,$data,true,$r->user()->id);
            $id = DB::table('leave_requests')->insertGetId(['employee_id' => $employee->id, 'approver_id' => $employee->manager_id ?? $employee->id,
                'type' => $data['type'], 'start_date' => $data['start_date'], 'end_date' => $data['end_date'], 'reason' => $data['reason'],
                'status' => 'Menunggu', 'leave_type_id' => $type->id, 'days' => $days, 'permit_category_id' => $permit ? $data['permit_category_id'] : null,
                'start_time' => $permit ? ($data['start_time'] ?? null) : null, 'end_time' => $permit ? ($data['end_time'] ?? null) : null, 'created_at' => now()]);
            foreach ($files as $file) {
                $path = Uploads::store("leave/$id/".bin2hex(random_bytes(8)), $file);
                DB::table('leave_attachments')->insert(['leave_request_id' => $id, 'path' => $path, 'mime' => $file['mime'], 'size' => strlen($file['bytes']),
                    'width' => $file['width'], 'height' => $file['height'], 'sha256' => hash('sha256', $file['bytes']), 'uploaded_by' => $r->user()->id, 'created_at' => now()]);
            }
            \App\Core\Approval\Process::begin('leave',$id,$r->user());
            return DB::table('leave_requests')->find($id);
        });
    }

    /** The requester withdraws a request that is still waiting. Nothing was deducted, so the reservation simply ends. */
    public function cancel(Request $r, int $id)
    {
        return DB::transaction(function () use ($r, $id) {
            $leave = DB::table('leave_requests')->where('id', $id)->lockForUpdate()->first();
            abort_unless($leave && (int) $leave->employee_id === (int) $r->user()->employee_id, 404);
            abort_unless($leave->status === 'Menunggu', 409, 'Hanya pengajuan yang masih menunggu yang dapat dibatalkan.');
            DB::table('leave_requests')->where('id', $id)->update(['status' => 'Dibatalkan', 'cancelled_at' => now()]);
            $tx = DB::table('approval_transactions')->where(['type' => 'leave', 'record_id' => $id])->first();
            if ($tx) {
                DB::table('approval_transactions')->where('id', $tx->id)->update(['status' => 'Dibatalkan']);
                DB::table('approval_tasks')->where('transaction_id', $tx->id)->whereIn('status', ['Menunggu', 'Terjadwal'])->update(['status' => 'Dibatalkan']);
            }
            return DB::table('leave_requests')->find($id);
        });
    }

    /** An attachment, for the requester, anyone whose leave scope covers the employee, and the approvers of the request. */
    public function file(Request $r, int $id, int $attachment)
    {
        $visible = EmployeeRecords::visible('leave_requests', $r)->where('leave_requests.id', $id)->exists();
        if (!$visible && !($r->user()->is_root ?? false)) {
            $accounts = array_merge([$r->user()->id], Routing::delegators($r->user()->id));
            $visible = DB::table('approval_tasks as t')->join('approval_transactions as tx', 'tx.id', '=', 't.transaction_id')
                ->where(['tx.type' => 'leave', 'tx.record_id' => $id])->whereIn('t.account_id', $accounts)->exists();
        }
        abort_unless($visible || ($r->user()->is_root ?? false), 404);
        $file = DB::table('leave_attachments')->where(['id' => $attachment, 'leave_request_id' => $id])->first();
        abort_unless($file, 404);
        $extension = ['image/png' => 'png', 'application/pdf' => 'pdf'][$file->mime] ?? 'jpg';
        return response(Uploads::read($file->path), 200, Uploads::headers($file->mime, "lampiran-$attachment.$extension"));
    }

    /** Readable inbox detail of a leave or permit request. */
    public static function summary(int $id): ?array
    {
        $row = DB::table('leave_requests as l')->join('employees as e', 'e.id', '=', 'l.employee_id')
            ->leftJoin('permit_categories as pc', 'pc.id', '=', 'l.permit_category_id')->where('l.id', $id)
            ->first(['e.name as employee_name', 'l.type', 'pc.name as category', 'l.start_date', 'l.end_date', 'l.start_time', 'l.end_time', 'l.days', 'l.reason', 'l.status']);
        if (!$row) return null;
        $detail = (array) $row;
        $detail['time'] = $row->start_time ? $row->start_time.'–'.$row->end_time : null;
        $detail['duration'] = $row->days ? $row->days.' hari' : null;
        unset($detail['start_time'], $detail['end_time'], $detail['days']);
        if (!$row->category) unset($detail['category']);
        if (!$detail['time']) unset($detail['time']);
        $detail['attachments'] = self::links($id, DB::table('leave_attachments')->where('leave_request_id', $id)->orderBy('id')->get(['id', 'mime']));
        return $detail;
    }

    private static function links(int $id, $files): array
    {
        return collect($files)->map(fn ($f) => ['id' => $f->id, 'mime' => $f->mime, 'url' => "leave/$id/attachments/{$f->id}"])->values()->all();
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
        $holidays=collect(\App\Modules\HRIS\Holidays\Holidays::forEmployees(collect([$employee]),$data['start_date'],$data['end_date'])[$employee->id] ?? [])
            ->map(fn($h,$date)=>['date'=>$date,'name'=>$h->name])->values()->all();
        $result=['type'=>$type->name,'kind'=>$type->kind ?? 'leave','days'=>$days,'count_basis'=>$type->count_basis,'deducts_balance'=>(bool)$type->deducts_balance,
            'max_days_per_request'=>$type->max_days_per_request,'balance'=>null,'after'=>null,'holidays'=>$holidays,
            'allowed'=>$days>0 && (!$type->max_days_per_request || $days<=$type->max_days_per_request),'message'=>null];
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
