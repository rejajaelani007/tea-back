<?php

namespace App\Modules\HRIS\Leave;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Leave balance rules shared by requests, approval and the HR pages.
 * remaining = balances.days (sum of ledger entries); pending = days of requests still waiting; available = remaining - pending.
 */
class LeaveBalances
{
    public const KINDS = ['Kuota', 'Carry over', 'Penyesuaian', 'Pemakaian'];

    /**
     * Days a leave period consumes. Working days follow the employee's shift template, otherwise Monday to Friday,
     * and skip company holidays (cuti bersama / libur nasional) that apply to the employee.
     */
    public static function count(object $employee, object $type, string $start, string $end): int
    {
        $from = CarbonImmutable::parse($start);
        $to = CarbonImmutable::parse($end);
        if ($type->count_basis !== 'workdays') return 1 + (int) $from->diffInDays($to);
        $template = $employee->shift_template_id ? DB::table('shift_templates')->where('id', $employee->shift_template_id)->value('work_days') : null;
        $workdays = $template ? array_map('intval', explode(',', $template)) : [1, 2, 3, 4, 5];
        $holidays = \App\Modules\HRIS\Holidays\Holidays::forEmployees(collect([$employee]), $from->toDateString(), $to->toDateString())[$employee->id] ?? [];
        $days = 0;
        for ($day = $from; $day <= $to; $day = $day->addDay())
            if (in_array($day->isoWeekday(), $workdays, true) && !isset($holidays[$day->toDateString()])) $days++;
        return $days;
    }

    /** Balance row for the year. Created from the type's default quota when missing; null when the type has no default. */
    public static function ensure(int $employee, object $type, int $year, ?int $actor = null, bool $lock = false): ?object
    {
        $query = DB::table('balances')->where(['employee_id' => $employee, 'leave_type_id' => $type->id, 'year' => $year]);
        $balance = ($lock ? (clone $query)->lockForUpdate() : clone $query)->first();
        if ($balance || $type->default_days === null) return $balance;
        DB::table('balances')->insertOrIgnore(['employee_id' => $employee, 'leave_type_id' => $type->id, 'year' => $year,
            'entitled' => $type->default_days, 'carried' => 0, 'days' => 0]);
        $balance = ($lock ? (clone $query)->lockForUpdate() : clone $query)->first();
        if (!DB::table('leave_balance_entries')->where('balance_id', $balance->id)->exists())
            self::post($balance->id, 'Kuota', (int) $type->default_days, 'Kuota tahunan otomatis dari jenis cuti', $actor);
        return DB::table('balances')->find($balance->id);
    }

    /** Writes a ledger entry and keeps balances.days equal to the ledger total. */
    public static function post(int $balance, string $kind, int $days, ?string $notes, ?int $actor, ?int $leave = null): void
    {
        DB::table('leave_balance_entries')->insert(['balance_id' => $balance, 'kind' => $kind, 'days' => $days, 'leave_request_id' => $leave,
            'notes' => $notes, 'actor_id' => $actor, 'created_at' => now()]);
        DB::table('balances')->where('id', $balance)->update(['days' => DB::table('leave_balance_entries')->where('balance_id', $balance)->sum('days')]);
    }

    public static function pending(int $employee, object $type, int $year, ?int $except = null): int
    {
        return (int) DB::table('leave_requests')->where(['employee_id' => $employee, 'leave_type_id' => $type->id, 'status' => 'Menunggu'])
            ->whereYear('start_date', (string) $year)->when($except, fn ($q) => $q->where('id', '!=', $except))->sum('days');
    }

    /** Figures shown to employees and HR. */
    public static function present(?object $balance, object $type, int $employee, int $year): array
    {
        $entries = $balance ? DB::table('leave_balance_entries')->where('balance_id', $balance->id)->selectRaw('kind, sum(days) as total')->groupBy('kind')->pluck('total', 'kind') : collect();
        $pending = self::pending($employee, $type, $year);
        $remaining = (int) ($balance->days ?? ($type->default_days ?? 0));
        return ['balance_id' => $balance->id ?? null, 'leave_type_id' => $type->id, 'type' => $type->name, 'year' => $year,
            'count_basis' => $type->count_basis, 'allow_negative' => (bool) $type->allow_negative,
            'entitled' => (int) ($entries['Kuota'] ?? ($balance ? 0 : ($type->default_days ?? 0))), 'carried' => (int) ($entries['Carry over'] ?? 0),
            'adjusted' => (int) ($entries['Penyesuaian'] ?? 0), 'used' => -(int) ($entries['Pemakaian'] ?? 0),
            'pending' => $pending, 'remaining' => $remaining, 'available' => $remaining - $pending, 'provisioned' => (bool) $balance];
    }

    /** Balances of every active, balance-deducting type for one employee and year. */
    public static function summary(int $employee, int $year): array
    {
        return DB::table('leave_types')->where(['deducts_balance' => true, 'active' => true])->orderBy('name')->get()
            ->map(fn ($type) => self::present(DB::table('balances')->where(['employee_id' => $employee, 'leave_type_id' => $type->id, 'year' => $year])->first(), $type, $employee, $year))
            ->values()->all();
    }

    public static function message(object $type, int $year, array $figures, int $requested): string
    {
        return "Saldo {$type->name} {$year} tersisa {$figures['remaining']} hari"
            .($figures['pending'] ? " ({$figures['pending']} hari menunggu persetujuan)" : '')
            .". Pengajuan ini membutuhkan {$requested} hari.";
    }
}
