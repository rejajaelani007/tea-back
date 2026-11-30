<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class SuperadminSeeder extends Seeder
{
    public function run(): void
    {
        $email=strtolower((string)env('ENTERPRISE_ADMIN_EMAIL',app()->environment(['local','testing'])?'superadmin@tea.test':''));
        if (!$email) return;
        if(DB::table('accounts')->where('email',$email)->exists()) return;
        $password=env('ENTERPRISE_ADMIN_PASSWORD');
        $minimumLength = app()->environment('development') ? 9 : 16;
        if (!is_string($password) || strlen($password) < $minimumLength || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \RuntimeException("Tetapkan ENTERPRISE_ADMIN_EMAIL dan ENTERPRISE_ADMIN_PASSWORD (minimal $minimumLength karakter).");
        }
        $role=DB::table('roles')->where('is_root',true)->first();
        DB::table('accounts')->insert(['name'=>'Superadmin','email'=>$email,'role_id'=>$role->id,'role'=>$role->code,'password'=>Hash::make($password)]);
    }
}

