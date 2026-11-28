<?php

namespace App\Core\Notifications;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * In-app notifications for the portal bell and the mobile app. A notification only carries a link;
 * opening it loads the record again through the normal, access-checked endpoint.
 */
class Notify
{
    public static function send(array $accounts,string $type,string $title,?string $body=null,?string $link=null): void
    {
        $now=now();
        $rows=array_map(fn($id)=>['account_id'=>$id,'type'=>$type,'title'=>mb_substr($title,0,160),'body'=>$body ? mb_substr($body,0,500) : null,
            'link'=>$link,'created_at'=>$now],array_values(array_unique(array_filter($accounts))));
        if($rows) DB::table('notifications')->insert($rows);
    }

    public function index(Request $r)
    {
        $query=DB::table('notifications')->where('account_id',$r->user()->id);
        return ['unread'=>(clone $query)->whereNull('read_at')->count(),
            'data'=>$query->orderByDesc('id')->limit(min(100,max(1,$r->integer('limit',30))))->get(['id','type','title','body','link','read_at','created_at'])];
    }

    public function read(Request $r,?int $id=null)
    {
        $query=DB::table('notifications')->where('account_id',$r->user()->id)->whereNull('read_at');
        if($id) $query->where('id',$id);
        $query->update(['read_at'=>now()]);
        return response()->noContent();
    }
}
