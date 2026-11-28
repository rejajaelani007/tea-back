<?php

namespace App\Core\Authorization;

use Closure;
use Illuminate\Http\Request;

class RequirePermission
{
    public function handle(Request $request, Closure $next,string $menu,string $action='view')
    {
        Access::check($request,$menu,$action);
        return $next($request);
    }
}

