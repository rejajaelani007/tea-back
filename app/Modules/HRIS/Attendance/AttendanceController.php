<?php

namespace App\Modules\HRIS\Attendance;

use App\Modules\HRIS\Offices\OfficeSchedule;
use App\Modules\HRIS\Shift\ShiftTime;
use App\Shared\EmployeeRecords;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AttendanceController
{
    public function index(Request $r)
    {
        return EmployeeRecords::visible('punches',$r)->leftJoin('offices','offices.id','=','punches.office_id')
            ->addSelect('offices.name as office_name')->orderByDesc('punches.id')->get()
            ->each(fn ($row) => $this->formatReceipt($row));
    }

    private function formatReceipt(object $row): object
    {
        unset($row->digest);
        foreach (['latitude', 'longitude', 'accuracy_m'] as $field) {
            $row->$field = (float) $row->$field;
        }
        foreach (['captured_at','received_at'] as $field) {
            $row->$field = CarbonImmutable::parse($row->$field,'UTC')->utc()->toISOString();
        }
        return $row;
    }

    public function photo(Request $r, int $id)
    {
        abort_unless(EmployeeRecords::visible('punches',$r)->where('punches.id',$id)->exists(),404);
        $photo = DB::table('punch_photos')->where('punch_id',$id)->value('jpeg_base64');
        abort_if($photo === null,404);
        return response(base64_decode($photo),200,['Content-Type'=>'image/jpeg','Cache-Control'=>'private, no-store']);
    }

    private function shiftContext(object $employee, CarbonImmutable $local): array
    {
        $office = OfficeSchedule::forEmployee($employee);
        if (!$office) return ['shift'=>null,'next_kind'=>null,'notice'=>'Karyawan belum ditetapkan ke kantor. Hubungi HR.'];
        if (!$office->active) return ['shift'=>null,'next_kind'=>null,'notice'=>'Kantor '.$office->name.' sedang nonaktif. Hubungi HR.'];
        $template=DB::table('shift_templates')->find($employee->shift_template_id);
        OfficeSchedule::ensureDefaultShift($employee,$template,$local->subDay());
        OfficeSchedule::ensureDefaultShift($employee,$template,$local);
        $yesterday = $local->subDay()->toDateString();
        $shifts = DB::table('shifts')->where('employee_id',$employee->id)
            ->whereBetween('work_date',[$yesterday,$local->toDateString()])->orderBy('work_date')->get();
        foreach ($shifts as $shift) {
            [, $end] = ShiftTime::bounds($shift);
            $kinds = DB::table('punches')->where('shift_id',$shift->id)->pluck('kind');
            if ($shift->work_date === $yesterday) {
                if ($kinds->contains('out')) continue;
                if (!$kinds->contains('in') && $end < $local) continue;
                // Give an open overnight shift time to clock out after its scheduled end.
                if ($end->addMinutes(OfficeSchedule::overnightGraceMinutes($shift)) < $local) continue;
            }
            $next = $kinds->contains('out') ? null : ($kinds->contains('in') ? 'out' : 'in');
            $notice = $next ? OfficeSchedule::closedReason($shift,$next,$local) : null;
            return ['shift'=>$shift,'next_kind'=>$notice ? null : $next,'notice'=>$notice];
        }
        $holiday=\App\Modules\HRIS\Holidays\Holidays::on($employee,$local->toDateString());
        return ['shift'=>null,'next_kind'=>null,'notice'=>$holiday
            ? 'Hari ini '.(\App\Modules\HRIS\Holidays\Holidays::KINDS[$holiday->kind] ?? 'libur').': '.$holiday->name.'. Tidak ada kewajiban presensi.' : null];
    }

    public function context(Request $r)
    {
        $employee = DB::table('employees')->find($r->user()->employee_id);
        abort_unless($employee,422,'Hubungkan akun dengan karyawan.');
        return DB::transaction(function() use($employee){
            $current=DB::table('employees')->where('id',$employee->id)->lockForUpdate()->first();
            return $this->shiftContext($current,CarbonImmutable::now(config('hris.timezone')));
        },3);
    }

    public function store(Request $r)
    {
        $d = $r->validate(['client_uuid'=>'required|uuid','kind'=>'required|in:in,out','shift_id'=>'required|integer',
            'captured_at'=>'required|date_format:Y-m-d\TH:i:s.v\Z','latitude'=>'required|numeric|between:-90,90',
            'longitude'=>'required|numeric|between:-180,180','accuracy_m'=>'required|numeric|between:0,1000',
            'photo'=>'required|file|mimes:jpeg|max:2048|dimensions:max_width=10000,max_height=10000']);
        $photo = $d['photo']->getContent();
        $captured = CarbonImmutable::parse($d['captured_at'],'UTC');
        $digest = hash('sha256',json_encode([(int)$d['shift_id'],$d['kind'],$d['captured_at'],(float)$d['latitude'],
            (float)$d['longitude'],(float)$d['accuracy_m'],hash('sha256',$photo)],JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($r,$d,$captured,$digest,$photo) {
            $employee = DB::table('employees')->where('id',$r->user()->employee_id)->lockForUpdate()->first();
            abort_unless($employee,422,'Hubungkan akun dengan karyawan.');
            $prior = DB::table('punches')->where('employee_id',$employee->id)->where('client_uuid',$d['client_uuid'])->first();
            if ($prior) {
                abort_unless(hash_equals($prior->digest,$digest),409,'ID pengiriman sudah digunakan untuk bukti lain.');
                return $this->formatReceipt($prior);
            }
            $now = CarbonImmutable::now('UTC');
            abort_if($captured < $now->subMinutes(5) || $captured > $now->addSeconds(30),422,'Waktu foto di luar batas. Ambil ulang foto.');
            $context = $this->shiftContext($employee,$captured->setTimezone(config('hris.timezone')));
            $shift = $context['shift'];
            abort_if($context['notice'] && (!$shift || $shift->id == $d['shift_id']),422,$context['notice']);
            abort_unless($shift && $shift->id == $d['shift_id'] && $context['next_kind'] === $d['kind'],409,'Jadwal atau urutan presensi berubah. Muat ulang beranda.');
            abort_if($employee->contract_start > $shift->work_date || ($employee->contract_end && $employee->contract_end < $shift->work_date),422,'Kontrak tidak aktif pada tanggal kerja.');
            $office = OfficeSchedule::forEmployee($employee);
            $office->radius_m=$shift->radius_m;
            $this->validateLocation($office,(float)$d['latitude'],(float)$d['longitude'],(float)$d['accuracy_m']);
            [$start,$end] = ShiftTime::bounds($shift);
            if ($d['kind'] === 'out') {
                $first = DB::table('punches')->where('shift_id',$shift->id)->where('kind','in')->value('captured_at');
                abort_if($captured < CarbonImmutable::parse($first,'UTC'),422,'Clock Out mendahului Clock In.');
            }
            $id = DB::table('punches')->insertGetId(['employee_id'=>$employee->id,'shift_id'=>$shift->id,'office_id'=>$office->id,
                'client_uuid'=>$d['client_uuid'],'digest'=>$digest,'kind'=>$d['kind'],'latitude'=>$d['latitude'],
                'longitude'=>$d['longitude'],'accuracy_m'=>$d['accuracy_m'],'captured_at'=>$captured->toDateTimeString('millisecond'),
                'received_at'=>$now,'late_minutes'=>$d['kind']==='in' ? max(0,(int)$start->diffInMinutes($captured,false)) : 0,
                'overtime_minutes'=>$d['kind']==='out' ? max(0,(int)$end->diffInMinutes($captured,false)) : 0]);
            DB::table('punch_photos')->insert(['punch_id'=>$id,'jpeg_base64'=>base64_encode($photo)]);
            return $this->formatReceipt(DB::table('punches')->find($id));
        },3);
    }

    private function validateLocation(object $office, float $lat, float $lng, float $accuracy): void
    {
        $a = sin(deg2rad($lat-$office->latitude)/2)**2
            + cos(deg2rad($lat))*cos(deg2rad($office->latitude))*sin(deg2rad($lng-$office->longitude)/2)**2;
        $meters = 6371000 * 2 * asin(sqrt(min(1,$a)));
        abort_if($accuracy > 50,422,'Akurasi GPS melebihi 50 m. Tunggu sinyal lebih stabil lalu coba lagi.');
        abort_if($meters > $office->radius_m,422,'Lokasi '.round($meters).' m dari '.$office->name.', di luar radius '.$office->radius_m.' m.');
    }
}
