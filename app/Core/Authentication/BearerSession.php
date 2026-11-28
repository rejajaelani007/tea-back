<?php

namespace App\Core\Authentication;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BearerSession
{
    public function handle(Request $request, Closure $next)
    {
        $account = DB::table('access_tokens')->join('accounts','accounts.id','=','access_tokens.account_id')
            ->where('digest',hash('sha256',$request->bearerToken() ?? ''))->where('expires_at','>',now())
            ->join('roles','roles.id','=','accounts.role_id')->where('accounts.active',true)->whereNull('accounts.deleted_at')
            ->first(['accounts.id','accounts.employee_id','accounts.role_id','accounts.name','accounts.email','accounts.department','accounts.active','accounts.last_login_at','roles.code as role','roles.name as role_name','roles.is_root']);
        abort_unless($account,401,'Sesi berakhir. Silakan masuk kembali.');
        $request->setUserResolver(fn () => $account);
        $request->attributes->set('menus',\App\Core\Authorization\Access::menus($account));
        $settings=DB::table('system_settings')->where('enabled',true)->pluck('value','key')->all();
        $request->attributes->set('settings',$settings);
        if(isset($settings['timezone'])) config(['hris.timezone'=>$settings['timezone']]);
        if ($request->isMethodSafe()) return $next($request);
        return DB::transaction(function() use ($request,$next,$account){
            $response=$next($request);
            if ($response->isSuccessful())
                \App\Core\Authorization\Access::audit($account->id,$request->method(),$request->path(),isset($response->original->id)?(string)$response->original->id:null);
            return $response;
        });
    }
}
