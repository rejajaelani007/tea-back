<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

Artisan::command('hris:account {code} {email}', function () {
    $id = DB::table('employees')->where('code',$this->argument('code'))->value('id');
    $email = strtolower(trim($this->argument('email')));
    if (!$id || !filter_var($email,FILTER_VALIDATE_EMAIL)) {
        $this->error('Periksa nomor karyawan dan alamat email.');
        return 1;
    }
    $password = $this->secret('Kata sandi awal (minimal 12 karakter)');
    if (!is_string($password) || strlen($password)<12) {
        $this->error('Kata sandi terlalu pendek.');
        return 1;
    }
    $created = DB::table('accounts')->insertOrIgnore(['employee_id'=>$id,'email'=>$email,
        'password'=>Hash::make($password),'role'=>'employee','role_id'=>DB::table('roles')->where('code','employee')->value('id')]);
    if (!$created) {
        $this->error('Akun atau alamat email sudah terdaftar.');
        return 1;
    }
    $this->info('Akun karyawan siap digunakan di aplikasi mobile.');
    return 0;
})->purpose('Aktifkan akses aplikasi untuk satu karyawan terdaftar.');
