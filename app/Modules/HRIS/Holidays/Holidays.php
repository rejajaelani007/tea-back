<?php

namespace App\Modules\HRIS\Holidays;

use App\Core\Authorization\Access;
use App\Core\Authorization\Scope;
use App\Shared\EmployeeRecords;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Company holidays: cuti bersama and libur nasional, for every employee or for chosen departments
 * (including their sub-departments), offices, positions or employees.
 *
 * Attendance is driven by shifts, so a holiday works by not generating the routine (office default)
 * shift on its dates: without a shift there is nothing to clock, no lateness and no absence. A shift
 * HR schedules by hand on such a date stays as a special working day.
 */
class Holidays
{
    public const KINDS = ['cuti-bersama' => 'Cuti bersama', 'libur-nasional' => 'Libur nasional'];

    // ----- Resolution, shared with shift generation, leave counting and attendance -----

    /**
     * Holidays applying to each employee between two dates: [employee_id => [Y-m-d => holiday]].
     * A handful of queries for any number of employees.
     */
    public static function forEmployees(Collection $employees, string $from, string $to): array
    {
        if ($employees->isEmpty()) return [];
        $holidays = DB::table('company_holidays')->where('active', true)->where('start_date', '<=', $to)->where('end_date', '>=', $from)
            ->orderBy('start_date')->get(['id', 'name', 'kind', 'start_date', 'end_date', 'scope']);
        if ($holidays->isEmpty()) return [];
        $targets = DB::table('company_holiday_targets')->whereIn('holiday_id', $holidays->pluck('id'))->get()->groupBy('holiday_id');
        $parents = $holidays->contains('scope', 'custom') ? DB::table('departments')->pluck('parent_id', 'id') : collect();
        $map = [];
        foreach ($employees as $employee) {
            $path = self::departmentPath($employee->department_id ?? null, $parents);
            foreach ($holidays as $holiday) {
                if (!self::covers($holiday, $targets->get($holiday->id, collect()), $employee, $path)) continue;
                $start = max(substr($holiday->start_date, 0, 10), $from);
                $end = min(substr($holiday->end_date, 0, 10), $to);
                for ($day = CarbonImmutable::parse($start); $day->toDateString() <= $end; $day = $day->addDay())
                    $map[$employee->id][$day->toDateString()] ??= (object) ['id' => $holiday->id, 'name' => $holiday->name, 'kind' => $holiday->kind];
            }
        }
        return $map;
    }

    /** The holiday applying to one employee on one date, if any. */
    public static function on(object $employee, string $date): ?object
    {
        return self::forEmployees(collect([$employee]), $date, $date)[$employee->id][$date] ?? null;
    }

    private static function covers(object $holiday, Collection $targets, object $employee, array $path): bool
    {
        if ($holiday->scope !== 'custom') return true;
        foreach ($targets as $target) {
            if ($target->employee_id && (int) $target->employee_id === (int) $employee->id) return true;
            if ($target->department_id && in_array((int) $target->department_id, $path, true)) return true;
            if ($target->office_id && (int) $target->office_id === (int) ($employee->office_id ?? 0)) return true;
            if ($target->position_id && (int) $target->position_id === (int) ($employee->position_id ?? 0)) return true;
        }
        return false;
    }

    /** The employee's department and its ancestors, so a holiday for a division covers its sub-departments. */
    private static function departmentPath(?int $department, Collection $parents): array
    {
        $path = [];
        while ($department && !in_array($department, $path, true) && count($path) < 20) {
            $path[] = (int) $department;
            $department = $parents->get($department);
        }
        return $path;
    }

    // ----- HR management (menu "Cuti bersama & hari libur") -----

    public function index(Request $r)
    {
        Access::check($r, 'holidays');
        $rows = DB::table('company_holidays')->orderByDesc('start_date')->get();
        $targets = DB::table('company_holiday_targets as t')->leftJoin('departments as d', 'd.id', '=', 't.department_id')
            ->leftJoin('offices as o', 'o.id', '=', 't.office_id')->leftJoin('positions as p', 'p.id', '=', 't.position_id')
            ->leftJoin('employees as e', 'e.id', '=', 't.employee_id')->whereIn('t.holiday_id', $rows->pluck('id'))
            ->get(['t.*', 'd.name as department', 'o.name as office', 'p.name as position', 'e.name as employee'])->groupBy('holiday_id');
        $today = CarbonImmutable::today(config('hris.timezone'))->toDateString();
        return $rows->map(function ($row) use ($targets, $today) {
            $own = $targets->get($row->id, collect());
            $row->departments = $own->whereNotNull('department_id')->pluck('department_id')->values();
            $row->offices = $own->whereNotNull('office_id')->pluck('office_id')->values();
            $row->positions = $own->whereNotNull('position_id')->pluck('position_id')->values();
            $row->employees = $own->whereNotNull('employee_id')->pluck('employee_id')->values();
            $row->scope_label = $row->scope === 'all' ? 'Seluruh karyawan' : $own->map(fn ($t) => $t->department ?? $t->office ?? $t->position ?? $t->employee)->filter()->implode(', ');
            $row->kind_label = self::KINDS[$row->kind] ?? $row->kind;
            $row->days = 1 + (int) CarbonImmutable::parse($row->start_date)->diffInDays(CarbonImmutable::parse($row->end_date));
            // A holiday that has started belongs to the attendance history and can only be deactivated.
            $row->deletable = substr($row->start_date, 0, 10) > $today;
            $row->state = substr($row->end_date, 0, 10) < $today ? 'Selesai' : (substr($row->start_date, 0, 10) <= $today ? 'Berlangsung' : 'Akan datang');
            return $row;
        })->values();
    }

    public function save(Request $r, ?int $id = null)
    {
        Access::check($r, 'holidays', $id ? 'edit' : 'create');
        foreach (['description'] as $field) if ($r->input($field) === '') $r->merge([$field => null]);
        $data = $r->validate([
            'name' => 'required|string|max:120', 'kind' => ['required', Rule::in(array_keys(self::KINDS))],
            'start_date' => 'required|date_format:Y-m-d', 'end_date' => 'required|date_format:Y-m-d|after_or_equal:start_date',
            'description' => 'nullable|string|max:500', 'scope' => 'required|in:all,custom', 'active' => 'required|boolean',
            'departments' => 'array', 'departments.*' => 'integer|exists:departments,id', 'offices' => 'array', 'offices.*' => 'integer|exists:offices,id',
            'positions' => 'array', 'positions.*' => 'integer|exists:positions,id', 'employees' => 'array', 'employees.*' => 'integer|exists:employees,id',
        ], ['end_date.after_or_equal' => 'Tanggal selesai tidak boleh sebelum tanggal mulai.', 'required' => ':attribute wajib diisi.'],
            ['name' => 'Nama', 'start_date' => 'Tanggal mulai', 'end_date' => 'Tanggal selesai', 'kind' => 'Jenis']);
        abort_if(CarbonImmutable::parse($data['start_date'])->diffInDays(CarbonImmutable::parse($data['end_date'])) > 60, 422, 'Satu jadwal libur maksimal 61 hari.');
        $targets = collect(['department_id' => 'departments', 'office_id' => 'offices', 'position_id' => 'positions', 'employee_id' => 'employees'])
            ->flatMap(fn ($input, $column) => collect($data[$input] ?? [])->unique()->map(fn ($value) => [$column => (int) $value]))->values();
        abort_if($data['scope'] === 'custom' && $targets->isEmpty(), 422, 'Pilih minimal satu departemen, kantor, jabatan, atau karyawan untuk cakupan khusus.');
        $row = ['name' => $data['name'], 'kind' => $data['kind'], 'start_date' => $data['start_date'], 'end_date' => $data['end_date'],
            'description' => $data['description'] ?? null, 'scope' => $data['scope'], 'active' => filter_var($data['active'], FILTER_VALIDATE_BOOLEAN), 'updated_at' => now()];
        if ($id) {
            abort_unless(DB::table('company_holidays')->where('id', $id)->lockForUpdate()->exists(), 404);
            DB::table('company_holidays')->where('id', $id)->update($row);
        } else $id = DB::table('company_holidays')->insertGetId($row + ['created_by' => $r->user()->id, 'created_at' => now()]);
        DB::table('company_holiday_targets')->where('holiday_id', $id)->delete();
        if ($data['scope'] === 'custom') DB::table('company_holiday_targets')->insert($targets->map(fn ($t) => $t + ['holiday_id' => $id])->all());
        return response()->json(['id' => $id]);
    }

    public function remove(Request $r, int $id)
    {
        Access::check($r, 'holidays', 'delete');
        $holiday = DB::table('company_holidays')->find($id);
        abort_unless($holiday, 404);
        abort_if(substr($holiday->start_date, 0, 10) <= CarbonImmutable::today(config('hris.timezone'))->toDateString(), 409,
            'Jadwal libur ini sudah berlaku dan menjadi bagian histori absensi. Nonaktifkan sebagai gantinya.');
        DB::table('company_holidays')->where('id', $id)->delete();
        return response()->noContent();
    }

    // ----- Calendar for the shift page (HR) and the mobile schedule (own) -----

    /**
     * Month calendar. Without an employee: holidays plus scheduled and special shift counts per day.
     * With an employee (or mine=1): that employee's shifts, weekly days off, holidays and the routine
     * schedule planned from the shift master for days not generated yet.
     */
    public function calendar(Request $r)
    {
        Access::check($r, 'shifts');
        $month = $r->validate(['month' => 'nullable|date_format:Y-m', 'employee_id' => 'nullable|integer'])['month'] ?? null;
        $first = CarbonImmutable::parse(($month ?: CarbonImmutable::now(config('hris.timezone'))->format('Y-m')).'-01');
        $from = $first->toDateString();
        $to = $first->endOfMonth()->toDateString();
        $employeeId = $r->boolean('mine') ? $r->user()->employee_id : ($r->integer('employee_id') ?: null);
        $employee = null;
        if ($employeeId) {
            abort_unless(Scope::allows($r, 'shifts', $employeeId), 403, 'Karyawan berada di luar cakupan akses Anda.');
            $employee = DB::table('employees')->find($employeeId);
        }
        $shifts = EmployeeRecords::visible('shifts', $r)->whereBetween('shifts.work_date', [$from, $to])
            ->when($employee, fn ($q) => $q->where('shifts.employee_id', $employee->id))->orderBy('shifts.start_time')->get()->groupBy('work_date');
        $holidayRows = DB::table('company_holidays')->where('active', true)->where('start_date', '<=', $to)->where('end_date', '>=', $from)->get();
        $own = $employee ? self::forEmployees(collect([$employee]), $from, $to)[$employee->id] ?? [] : [];
        $template = $employee && $employee->shift_template_id ? DB::table('shift_templates')->find($employee->shift_template_id) : null;
        $workdays = $template ? array_map('intval', explode(',', $template->work_days)) : null;
        $days = [];
        for ($day = $first; $day->toDateString() <= $to; $day = $day->addDay()) {
            $date = $day->toDateString();
            $list = $shifts->get($date, collect());
            $holidays = $employee
                ? (isset($own[$date]) ? [['name' => $own[$date]->name, 'kind' => $own[$date]->kind, 'scope' => null]] : [])
                : $holidayRows->filter(fn ($h) => substr($h->start_date, 0, 10) <= $date && substr($h->end_date, 0, 10) >= $date)
                    ->map(fn ($h) => ['name' => $h->name, 'kind' => $h->kind, 'scope' => $h->scope])->values()->all();
            $entry = ['date' => $date, 'weekday' => $day->isoWeekday(), 'holidays' => $holidays, 'scheduled' => $list->count(),
                'special' => $list->where('office_default', false)->count()];
            if ($employee) {
                $entry['shifts'] = $list->map(fn ($s) => ['label' => $s->label, 'start_time' => substr($s->start_time, 0, 5), 'end_time' => substr($s->end_time, 0, 5),
                    'special' => !$s->office_default])->values()->all();
                $entry['weekly_off'] = $workdays !== null && !in_array($day->isoWeekday(), $workdays, true);
                $entry['planned'] = $list->isEmpty() && $template && !$entry['weekly_off'] && !$holidays
                    && $employee->contract_start <= $date && (!$employee->contract_end || $employee->contract_end >= $date)
                    ? ['label' => $template->name, 'start_time' => substr($template->start_time, 0, 5), 'end_time' => substr($template->end_time, 0, 5)] : null;
            }
            $days[] = $entry;
        }
        return ['month' => $first->format('Y-m'), 'employee' => $employee ? ['id' => $employee->id, 'name' => $employee->name, 'template' => $template->name ?? null] : null,
            'kinds' => self::KINDS, 'days' => $days];
    }
}
