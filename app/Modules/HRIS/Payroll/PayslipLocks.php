<?php

namespace App\Modules\HRIS\Payroll;

use App\Core\Approval\Process;
use App\Core\Authorization\Access;
use App\Core\Authorization\Scope;
use App\Core\Notifications\Notify;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Payslip password.
 *
 * An employee's own payslips are returned with the amounts removed until the payslip password is
 * entered. A correct password unlocks the slips for UNLOCK_MINUTES on the session token that sent it,
 * so the web portal and the mobile app share one rule. The employee creates and changes the password
 * (changing needs the current one); a forgotten password goes through the approval inbox and, once
 * approved, is cleared so the employee creates a new one. A direct supervisor or HR can also set or
 * clear it from the portal.
 */
class PayslipLocks
{
    public const UNLOCK_MINUTES = 10;
    public const MAX_ATTEMPTS = 5;
    public const BLOCK_MINUTES = 15;
    private const AMOUNTS = ['base_pay','allowance','deduction','net_pay'];
    private const MESSAGES = ['required' => ':attribute wajib diisi.', 'min' => ':attribute minimal :min karakter.', 'max' => ':attribute maksimal :max karakter.',
        'confirmed' => 'Konfirmasi sandi tidak sama.', 'string' => ':attribute tidak valid.'];
    private const ATTRIBUTES = ['password' => 'Sandi slip gaji', 'current_password' => 'Sandi saat ini', 'reason' => 'Alasan'];

    /** Whether the current session token has entered the payslip password recently. */
    public static function unlocked(Request $r): bool
    {
        $until = DB::table('access_tokens')->where('digest', hash('sha256', $r->bearerToken() ?? ''))->value('payslip_unlocked_until');
        return $until && now()->lt($until);
    }

    /** Removes the amounts of the caller's own slips unless the session is unlocked. Other employees' slips are untouched. */
    public static function mask(Request $r, iterable $rows): iterable
    {
        $me = $r->user()->employee_id;
        $open = null;
        foreach ($rows as $row) {
            $row->locked = false;
            if (!$me || (int) $row->employee_id !== (int) $me) continue;
            $open ??= self::unlocked($r);
            if ($open) continue;
            $row->locked = true;
            foreach (self::AMOUNTS as $field) $row->$field = null;
        }
        return $rows;
    }

    // ----- Employee self-service (web portal as employee and the mobile app) -----

    public function status(Request $r)
    {
        $employee = $this->me($r);
        $lock = DB::table('payslip_locks as l')->leftJoin('accounts as a', 'a.id', '=', 'l.set_by')->where('l.employee_id', $employee)
            ->first(['l.self_set', 'l.updated_at', 'l.blocked_until', DB::raw('coalesce(a.name, a.email) as set_by_name')]);
        $until = DB::table('access_tokens')->where('digest', hash('sha256', $r->bearerToken() ?? ''))->value('payslip_unlocked_until');
        return [
            'has_password' => (bool) $lock,
            'self_set' => $lock ? (bool) $lock->self_set : null,
            'set_by' => $lock && !$lock->self_set ? $lock->set_by_name : null,
            'updated_at' => $lock->updated_at ?? null,
            'blocked_until' => $lock && $lock->blocked_until && now()->lt($lock->blocked_until) ? $this->iso($lock->blocked_until) : null,
            'unlocked_until' => $until && now()->lt($until) ? $this->iso($until) : null,
            'pending_reset' => DB::table('payslip_resets')->where(['employee_id' => $employee, 'status' => 'Menunggu'])->exists(),
            'unlock_minutes' => self::UNLOCK_MINUTES,
        ];
    }

    public function unlock(Request $r)
    {
        $employee = $this->me($r);
        $r->validate(['password' => 'required|string|max:72'], self::MESSAGES, self::ATTRIBUTES);
        $lock = DB::table('payslip_locks')->where('employee_id', $employee)->lockForUpdate()->first();
        abort_unless($lock, 409, 'Sandi slip gaji belum dibuat. Buat sandi terlebih dahulu.');
        if ($refused = $this->verify($lock, $r->input('password'))) return $refused;
        $this->open($r);
        Access::audit($r->user()->id, 'unlock', 'payslip-locks', (string) $employee);
        return $this->status($r);
    }

    public function relock(Request $r)
    {
        $this->me($r);
        DB::table('access_tokens')->where('digest', hash('sha256', $r->bearerToken() ?? ''))->update(['payslip_unlocked_until' => null]);
        return $this->status($r);
    }

    /** Creates the first password, or changes it with the current one. */
    public function change(Request $r)
    {
        $employee = $this->me($r);
        $data = $r->validate(['current_password' => 'nullable|string|max:72', 'password' => 'required|string|min:6|max:72|confirmed'], self::MESSAGES, self::ATTRIBUTES);
        $lock = DB::table('payslip_locks')->where('employee_id', $employee)->lockForUpdate()->first();
        if ($lock) {
            if (blank($data['current_password'] ?? null)) return $this->refuse('current_password', 'Masukkan sandi slip gaji saat ini.');
            if ($refused = $this->verify($lock, $data['current_password'], 'current_password')) return $refused;
        }
        $login = DB::table('accounts')->where('id', $r->user()->id)->value('password');
        if ($login && Hash::check($data['password'], $login)) return $this->refuse('password', 'Gunakan sandi slip gaji yang berbeda dari sandi login.');
        $this->store($employee, $data['password'], $r->user()->id, true);
        // The employee has just proven the password, so open the slips right away.
        $this->open($r);
        Access::audit($r->user()->id, $lock ? 'change' : 'create', 'payslip-locks', (string) $employee);
        return $this->status($r);
    }

    /** Forgotten password: an approval request; approval clears the password so the employee creates a new one. */
    public function requestReset(Request $r)
    {
        $employee = $this->me($r);
        $data = $r->validate(['reason' => 'nullable|string|max:500'], self::MESSAGES, self::ATTRIBUTES);
        // Locking the password row serialises concurrent requests of the same employee.
        abort_unless(DB::table('payslip_locks')->where('employee_id', $employee)->lockForUpdate()->first(), 422, 'Sandi slip gaji belum dibuat, jadi tidak perlu direset.');
        abort_if(DB::table('payslip_resets')->where(['employee_id' => $employee, 'status' => 'Menunggu'])->exists(), 409, 'Pengajuan reset sandi masih menunggu persetujuan.');
        $id = DB::table('payslip_resets')->insertGetId(['employee_id' => $employee, 'requester_id' => $r->user()->id,
            'reason' => $data['reason'] ?? null, 'status' => 'Menunggu', 'created_at' => now()]);
        Process::begin('payslip-locks', $id, $r->user());
        return $this->status($r);
    }

    // ----- Supervisor and HR (menu "Kunci slip gaji") -----

    public function index(Request $r)
    {
        Access::check($r, 'payslip-locks');
        $query = DB::table('employees as e')->leftJoin('payslip_locks as l', 'l.employee_id', '=', 'e.id')->leftJoin('accounts as a', 'a.id', '=', 'l.set_by')
            ->leftJoin('departments as d', 'd.id', '=', 'e.department_id')->where('e.id', '!=', $r->user()->employee_id ?? 0);
        Scope::apply($query, 'e.id', $r, 'payslip-locks');
        $pending = DB::table('payslip_resets')->where('status', 'Menunggu')->pluck('employee_id')->flip();
        return $query->orderBy('e.name')->get(['e.id', 'e.code', 'e.name', DB::raw('coalesce(d.name, e.department) as department'),
            'l.id as lock_id', 'l.self_set', 'l.updated_at', 'l.blocked_until', DB::raw('coalesce(a.name, a.email) as set_by_name')])
            ->map(function ($row) use ($pending) {
                $row->has_password = (bool) $row->lock_id;
                $row->blocked = $row->blocked_until && now()->lt($row->blocked_until);
                $row->pending_reset = $pending->has($row->id);
                unset($row->lock_id);
                return $row;
            })->values();
    }

    /** Sets a password for an employee; the employee is told who set it and advised to change it. */
    public function assign(Request $r, int $id)
    {
        $this->authorizeTarget($r, $id);
        $data = $r->validate(['password' => 'required|string|min:6|max:72|confirmed'], self::MESSAGES, self::ATTRIBUTES);
        DB::table('payslip_locks')->where('employee_id', $id)->lockForUpdate()->first();
        $this->store($id, $data['password'], $r->user()->id, false);
        $this->notifyEmployee($id, 'Sandi slip gaji Anda telah diatur oleh '.($r->user()->name ?: $r->user()->email),
            'Gunakan sandi yang diberikan untuk membuka slip gaji, lalu ganti dengan sandi Anda sendiri.');
        return response()->json(['id' => $id]);
    }

    /** Clears the password; the employee creates a new one the next time the slips are opened. */
    public function clear(Request $r, int $id)
    {
        $this->authorizeTarget($r, $id);
        abort_unless(DB::table('payslip_locks')->where('employee_id', $id)->delete(), 404, 'Karyawan ini belum memiliki sandi slip gaji.');
        self::closeSessions($id);
        $this->notifyEmployee($id, 'Sandi slip gaji Anda telah direset', 'Buat sandi baru saat membuka slip gaji berikutnya.');
        return response()->noContent();
    }

    // ----- Approval engine hooks -----

    public static function finish(int $id, string $status): void
    {
        $reset = DB::table('payslip_resets')->find($id);
        DB::table('payslip_resets')->where('id', $id)->update(['status' => $status, 'decided_at' => now()]);
        if (!$reset) return;
        if ($status === 'Disetujui') {
            DB::table('payslip_locks')->where('employee_id', $reset->employee_id)->delete();
            self::closeSessions($reset->employee_id);
        }
        Notify::send([$reset->requester_id], 'payslip.reset', $status === 'Disetujui'
            ? 'Pengajuan reset sandi slip gaji disetujui' : 'Pengajuan reset sandi slip gaji ditolak',
            $status === 'Disetujui' ? 'Buat sandi baru saat membuka slip gaji.' : 'Gunakan sandi lama atau hubungi atasan/HR.', 'payroll');
    }

    /** Readable inbox detail of a reset request. */
    public static function summary(int $id): ?array
    {
        $row = DB::table('payslip_resets as r')->join('employees as e', 'e.id', '=', 'r.employee_id')->where('r.id', $id)
            ->first(['e.name as employee_name', 'e.code', 'r.reason', 'r.status', 'r.created_at']);
        return $row ? (array) $row : null;
    }

    // ----- Internals -----

    private function me(Request $r): int
    {
        Access::check($r, 'payroll');
        $employee = $r->user()->employee_id;
        abort_unless($employee, 422, 'Akun ini belum terhubung dengan profil karyawan.');
        return (int) $employee;
    }

    /**
     * Checks a password against the lock, counting failures. Returns a 422 response on failure: the
     * request runs in a transaction that an exception would roll back, losing the failure count.
     */
    private function verify(object $lock, string $password, string $field = 'password')
    {
        if ($lock->blocked_until && now()->lt($lock->blocked_until))
            return $this->refuse($field, 'Terlalu banyak percobaan. Coba lagi setelah pukul '.now()->parse($lock->blocked_until)->timezone(config('hris.timezone'))->format('H:i').'.', 429);
        if (Hash::check($password, $lock->password)) {
            if ($lock->failed_attempts || $lock->blocked_until) DB::table('payslip_locks')->where('id', $lock->id)->update(['failed_attempts' => 0, 'blocked_until' => null]);
            return null;
        }
        $failed = $lock->failed_attempts + 1;
        if ($failed >= self::MAX_ATTEMPTS) {
            DB::table('payslip_locks')->where('id', $lock->id)->update(['failed_attempts' => 0, 'blocked_until' => now()->addMinutes(self::BLOCK_MINUTES)]);
            return $this->refuse($field, 'Sandi slip gaji salah. Slip dikunci '.self::BLOCK_MINUTES.' menit karena terlalu banyak percobaan.', 429);
        }
        DB::table('payslip_locks')->where('id', $lock->id)->update(['failed_attempts' => $failed]);
        return $this->refuse($field, 'Sandi slip gaji salah. Sisa '.(self::MAX_ATTEMPTS - $failed).' percobaan.');
    }

    private function refuse(string $field, string $message, int $status = 422)
    {
        return response()->json(['message' => $message, 'errors' => [$field => [$message]]], $status);
    }

    private function store(int $employee, string $password, int $actor, bool $self): void
    {
        DB::table('payslip_locks')->updateOrInsert(['employee_id' => $employee], ['password' => Hash::make($password), 'set_by' => $actor,
            'self_set' => $self, 'failed_attempts' => 0, 'blocked_until' => null, 'updated_at' => now()]);
        // A new password ends unlocks made with the previous one on other devices.
        self::closeSessions($employee);
    }

    private function open(Request $r): void
    {
        DB::table('access_tokens')->where('digest', hash('sha256', $r->bearerToken() ?? ''))
            ->update(['payslip_unlocked_until' => now()->addMinutes(self::UNLOCK_MINUTES)]);
    }

    private static function closeSessions(int $employee): void
    {
        DB::table('access_tokens')->whereIn('account_id', DB::table('accounts')->select('id')->where('employee_id', $employee))
            ->whereNotNull('payslip_unlocked_until')->update(['payslip_unlocked_until' => null]);
    }

    private function authorizeTarget(Request $r, int $id): void
    {
        Access::check($r, 'payslip-locks', 'edit');
        abort_unless(DB::table('employees')->where('id', $id)->exists(), 404);
        abort_if($id === (int) $r->user()->employee_id, 422, 'Atur sandi slip gaji Anda sendiri melalui menu slip gaji.');
        abort_unless(Scope::allows($r, 'payslip-locks', $id), 403, 'Karyawan berada di luar cakupan akses Anda.');
    }

    private function notifyEmployee(int $employee, string $title, string $body): void
    {
        Notify::send(DB::table('accounts')->where('employee_id', $employee)->whereNull('deleted_at')->pluck('id')->all(), 'payslip.lock', $title, $body, 'payroll');
    }

    private function iso($value): string
    {
        return now()->parse($value)->toISOString();
    }
}
