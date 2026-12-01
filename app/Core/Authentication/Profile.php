<?php

namespace App\Core\Authentication;

use App\Core\Authorization\Access;
use App\Core\Authorization\Scope;
use App\Shared\Uploads;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Self-service profile. Employees may change their contact details, photo and password; identity and job
 * data (name, number, position, department, office, contract) stay with HR in the employee directory.
 */
class Profile
{
    public const SELF_FIELDS = ['phone', 'address'];

    public function update(Request $r)
    {
        $employee = $this->employee($r);
        foreach (self::SELF_FIELDS as $field) if ($r->input($field) === '') $r->merge([$field => null]);
        $data = $r->validate(['phone' => ['nullable', 'string', 'max:30', 'regex:/^\+?[0-9 ()\-]{6,30}$/'], 'address' => 'nullable|string|max:500'],
            ['phone.regex' => 'Nomor telepon hanya boleh berisi angka, spasi, tanda +, - atau kurung (minimal 6 karakter).', 'max' => ':attribute terlalu panjang.'],
            ['phone' => 'Nomor telepon', 'address' => 'Alamat']);
        DB::table('employees')->where('id', $employee)->update($data);
        return response()->json(['id' => $employee]);
    }

    public function password(Request $r)
    {
        $data = $r->validate(['current_password' => 'required|string|max:72', 'password' => 'required|string|min:12|max:72|confirmed|different:current_password'],
            ['required' => ':attribute wajib diisi.', 'min' => ':attribute minimal :min karakter.', 'confirmed' => 'Konfirmasi sandi baru tidak sama.',
                'different' => 'Sandi baru harus berbeda dari sandi saat ini.'], ['current_password' => 'Sandi saat ini', 'password' => 'Sandi baru']);
        $hash = DB::table('accounts')->where('id', $r->user()->id)->value('password');
        // A wrong current password answers 422 without throwing, so the request transaction is not the reason it fails.
        if (!Hash::check($data['current_password'], $hash))
            return response()->json(['message' => 'Sandi saat ini salah.', 'errors' => ['current_password' => ['Sandi saat ini salah.']]], 422);
        DB::table('accounts')->where('id', $r->user()->id)->update(['password' => Hash::make($data['password'])]);
        // Other signed-in devices must log in again with the new password.
        DB::table('access_tokens')->where('account_id', $r->user()->id)->where('digest', '!=', hash('sha256', $r->bearerToken() ?? ''))->delete();
        Access::audit($r->user()->id, 'password', 'me');
        return response()->noContent();
    }

    public function upload(Request $r)
    {
        $employee = $this->employee($r);
        $r->validate(['photo' => 'required|file'], ['photo.required' => 'Pilih foto profil.']);
        $file = Uploads::inspect($r->file('photo'), 'photo');
        $old = DB::table('employees')->where('id', $employee)->lockForUpdate()->value('photo_path');
        $path = Uploads::store("employees/$employee/photo-".bin2hex(random_bytes(6)), $file);
        DB::table('employees')->where('id', $employee)->update(['photo_path' => $path]);
        if ($old) Uploads::delete($old);
        return response()->json(['id' => $employee, 'photo_url' => self::photoUrl($employee, $path)]);
    }

    public function removePhoto(Request $r)
    {
        $employee = $this->employee($r);
        $old = DB::table('employees')->where('id', $employee)->lockForUpdate()->value('photo_path');
        DB::table('employees')->where('id', $employee)->update(['photo_path' => null]);
        if ($old) Uploads::delete($old);
        return response()->noContent();
    }

    /** Profile photo for the employee themself and for anyone whose employee directory scope covers them. */
    public function photo(Request $r, int $id)
    {
        $allowed = (int) $r->user()->employee_id === $id || ($r->user()->is_root ?? false)
            || (Access::can($r, 'employees') && Scope::allows($r, 'employees', $id));
        abort_unless($allowed, 404);
        $path = DB::table('employees')->where('id', $id)->value('photo_path');
        abort_unless($path, 404);
        return response(Uploads::read($path), 200, Uploads::headers(str_ends_with($path, '.png') ? 'image/png' : 'image/jpeg', "foto-$id"));
    }

    /** Versioned URL, so a new photo is not served from a cached copy of the old one. */
    public static function photoUrl(int $employee, ?string $path): ?string
    {
        return $path ? "employees/$employee/photo?v=".substr(hash('sha256', $path), 0, 10) : null;
    }

    private function employee(Request $r): int
    {
        abort_unless($r->user()->employee_id, 422, 'Akun ini belum terhubung dengan profil karyawan.');
        return (int) $r->user()->employee_id;
    }
}
