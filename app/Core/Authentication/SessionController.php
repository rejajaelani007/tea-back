<?php

namespace App\Core\Authentication;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class SessionController
{
    public function login(Request $r)
    {
        $data = $r->validate(['email'=>'required|email|max:255','password'=>'required|string|max:255']);
        $account = DB::table('accounts')->where('email',strtolower($data['email']))->first();
        abort_unless($account && $account->active && !$account->deleted_at && Hash::check($data['password'],$account->password),401,'Email atau kata sandi salah.');
        $token = Str::random(64);
        DB::table('access_tokens')->insert(['digest'=>hash('sha256',$token),'account_id'=>$account->id,'expires_at'=>now()->addHours(12)]);
        DB::table('accounts')->where('id',$account->id)->update(['last_login_at'=>now()]);
        \App\Core\Authorization\Access::audit($account->id,'login','auth');
        return ['token'=>$token,'role'=>$account->role];
    }

    public function logout(Request $r)
    {
        DB::table('access_tokens')->where('digest',hash('sha256',$r->bearerToken()))->delete();
        return response()->noContent();
    }

    public function update(Request $r)
    {
        $id=$r->user()->id;
        $r->merge(['email'=>strtolower(trim((string)$r->input('email')))]);
        $data=$r->validate(['name'=>'required|string|max:120','email'=>['required','email','max:255',\Illuminate\Validation\Rule::unique('accounts')->ignore($id)]]);
        DB::table('accounts')->where('id',$id)->update($data);
        return response()->noContent();
    }

    public function me(Request $r)
    {
        $employee=DB::table('employees')->find($r->user()->employee_id);
        $template=DB::table('shift_templates')->find($employee->shift_template_id ?? null);
        if($employee){
            $employee->department_name=DB::table('departments')->where('id',$employee->department_id)->value('name') ?? $employee->department;
            $employee->position_name=DB::table('positions')->where('id',$employee->position_id)->value('name') ?? $employee->position;
            $employee->office_name=DB::table('offices')->where('id',$employee->office_id)->value('name');
            // The storage key stays private; clients load the photo through its access-checked URL.
            $employee->photo_url=Profile::photoUrl($employee->id,$employee->photo_path ?? null);
            unset($employee->photo_path);
        }
        return ['shift_template'=>$template,'manager'=>DB::table('employees')->where('id',$employee->manager_id ?? null)->value('name'),'employee'=>$employee,'role'=>$r->user()->role,
            'account'=>['id'=>$r->user()->id,'name'=>$r->user()->name ?: $r->user()->email,'email'=>$r->user()->email,'department'=>$r->user()->department,'active'=>(bool)$r->user()->active,'last_login_at'=>$r->user()->last_login_at,'role'=>$r->user()->role_name,'root'=>(bool)$r->user()->is_root],
            'menus'=>$r->attributes->get('menus'),'settings'=>array_intersect_key($r->attributes->get('settings'),array_flip(['company_name','company_logo','timezone','date_format','time_format','notifications'])),
            'notifications'=>DB::table('approval_tasks as t')->join('approval_transactions as tx','tx.id','=','t.transaction_id')->whereIn('tx.type',array_keys($r->attributes->get('menus')))
                ->whereIn('t.account_id',array_merge([$r->user()->id],\App\Core\Approval\Routing::delegators($r->user()->id)))->whereColumn('t.round','tx.round')->where('t.status','Menunggu')->count(),
            'unread'=>DB::table('notifications')->where('account_id',$r->user()->id)->whereNull('read_at')->count(),
            'office'=>\App\Modules\HRIS\Offices\OfficeSchedule::present(\App\Modules\HRIS\Offices\OfficeSchedule::forEmployee($employee),$template),'timezone'=>config('hris.timezone')];
    }
}
