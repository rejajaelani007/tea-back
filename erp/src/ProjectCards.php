<?php

namespace Tea\ERP;

use App\Core\Authorization\Access;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProjectCards
{
    public function show(Request $r,string $key,int $id)
    {
        Access::check($r,$key);
        $record=DB::table($key)->find($id); abort_unless($record,404);
        if($key==='projects'){
            $orders=DB::table('project_orders')->where('project_id',$id)->pluck('purchase_order_id')->map(fn($po)=>ProjectBooks::purchase($po));
            $approved=DB::table('field_claims as f')->join('assignments as a','a.id','=','f.assignment_id')
                ->where('a.project_id',$id)->whereIn('f.status',['Disetujui atasan','Terverifikasi','Diselesaikan'])->sum('approved');
            return ['name'=>$record->name,'needs'=>ProjectBooks::needs($record),'orders'=>$orders,'stages'=>ProjectBooks::milestones($id),
                'materials'=>(int)DB::table('issues')->where('project_id',$id)->sum('material_cost'),'approved'=>(int)$approved,'sales'=>ProjectBooks::sales($record)];
        }
        if($key==='customers'){
            $projects=DB::table('projects')->join('sales_orders as so','so.id','=','projects.sales_order_id')->where('so.customer_id',$id)->get(['projects.*']);
            return ['name'=>$record->name,'contact'=>$record->contact,'sites'=>DB::table('sites')->where('customer_id',$id)->get(),
                'contracts'=>$projects->map(fn($p)=>['name'=>$p->name]+ProjectBooks::sales($p)),
                'history'=>DB::table('customer_ledger as l')->join('contract_terms as t','t.id','=','l.term_id')->join('projects as p','p.id','=','t.project_id')
                ->join('sales_orders as so','so.id','=','p.sales_order_id')->where('so.customer_id',$id)->orderBy('l.work_date')->get(['l.*','p.reference as contract','t.name as term'])];
        }
        $ids=DB::table('purchase_orders')->where('supplier_id',$id)->pluck('id');
        $history=[];
        foreach(['deliveries','receipts','vendor_ledger'] as $table)
            foreach(DB::table($table.' as l')->join('purchase_orders as po','po.id','=','l.purchase_order_id')->whereIn('po.id',$ids)->get(['l.*','po.reference as po']) as $line)
                $history[]=['kind'=>$line->kind ?? 'Pengiriman','reference'=>$line->reference,'order'=>$line->po,'date'=>$line->work_date,'amount'=>$line->amount ?? null,'quantity'=>$line->quantity ?? null];
        return ['name'=>$record->name,'contact'=>$record->contact,'orders'=>$ids->map(fn($po)=>ProjectBooks::purchase($po)),'history'=>collect($history)->sortBy('date')->values()];
    }
}
