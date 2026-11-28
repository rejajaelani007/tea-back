<?php

namespace Tea\ERP;

use Illuminate\Support\Facades\DB;

final class ProjectBooks
{
    public static function purchase(int $id): array
    {
        $order=DB::table('purchase_orders')->find($id);
        abort_unless($order,404);
        $request=DB::table('purchase_requests')->find($order->purchase_request_id);
        $inspection=DB::table('receipts')->where('purchase_order_id',$id)->selectRaw('kind,sum(quantity) as total')->groupBy('kind')->pluck('total','kind');
        $ledger=DB::table('vendor_ledger')->where('purchase_order_id',$id)->selectRaw('kind,sum(amount) as total')->groupBy('kind')->pluck('total','kind');
        $accepted=$inspection->get('Lolos inspeksi',0);
        $returned=$inspection->get('Retur',0);
        $received=(int)$inspection->get('Diterima',0);
        $pending=$received-$accepted-$inspection->get('Ditolak',0);
        $dp=(int)$ledger->get('Uang muka',0);
        $billed=$ledger->get('Tagihan',0)-$ledger->get('Nota kredit',0);
        $paid=$dp+$ledger->get('Pelunasan',0);
        $refund=$ledger->get('Klaim refund',0)-$ledger->get('Refund diterima',0);
        $net=$paid-$ledger->get('Klaim refund',0)-$billed;
        $terms=DB::table('vendor_terms')->where('purchase_order_id',$id)->orderBy('due_date')->orderBy('id')->get(['name','due_date','amount']);
        $value=$request->quantity*$order->unit_price;
        $complete=(int)$terms->sum('amount')===$value;
        $cashAvailable=$paid-$ledger->get('Klaim refund',0);
        foreach($terms as $term){
            $term->paid=$complete?min($term->amount,$cashAvailable):null;
            $term->remaining=$complete?$term->amount-$term->paid:null;
            $cashAvailable-=$term->paid ?? 0;
        }
        return ['order'=>$order->reference,'product_id'=>$request->product_id,'product'=>DB::table('products')->where('id',$request->product_id)->value('name'),
            'ordered'=>$request->quantity,'received'=>$received,'accepted'=>$accepted-$returned,'inspection'=>$pending,
            'awaiting'=>$request->quantity-$accepted+$returned-$pending,'order_value'=>$request->quantity*$order->unit_price,
            'deposit'=>$dp,'invoiced'=>$billed,'paid'=>$paid,'advance_balance'=>max(0,$net),'payable'=>max(0,-$net),'refund_due'=>$refund,
            'due_dates'=>$terms,'next_due'=>$terms->first(fn($t)=>$t->remaining===null || $t->remaining>0)->due_date ?? null];
    }

    public static function needs(object $project): array
    {
        $order=DB::table('sales_orders')->find($project->sales_order_id);
        $rows=[];
        $add=function($line,$qty) use(&$rows){
            $key=$line->product_id;
            $rows[$key] ??= ['product_id'=>$key,'product'=>DB::table('products')->where('id',$key)->value('name'),'required'=>0,'estimated_cost'=>0];
            $rows[$key]['required']+=$qty;
            $rows[$key]['estimated_cost']+=$qty*$line->unit_price;
        };
        foreach(DB::table('bom_lines')->where(['finished_id'=>$order->product_id,'revision'=>$project->revision])->get() as $line) $add($line,$line->quantity*$order->quantity);
        foreach(DB::table('material_changes')->where('project_id',$project->id)->get() as $line) $add($line,$line->quantity);
        foreach($rows as &$row){
            $item=DB::table('products')->find($row['product_id']);
            $row['code']=$item->code; $row['unit']=$item->unit;
            $row['specification']=DB::table('bom_lines')->where(['finished_id'=>$order->product_id,'revision'=>$project->revision,'product_id'=>$item->id])->value('specification');
            $row['vendors']=DB::table('offers')->join('suppliers','suppliers.id','=','offers.supplier_id')->where('offers.product_id',$item->id)->distinct()->pluck('suppliers.name')->implode(', ');
            $row['issued']=(int)DB::table('issues')->where(['project_id'=>$project->id,'product_id'=>$row['product_id']])->sum('quantity');
            $available=DB::table('stock_balances')->where(['warehouse_id'=>$project->warehouse_id,'product_id'=>$row['product_id']])->value('quantity') ?? 0;
            $row['shortage']=max(0,$row['required']-$row['issued']-$available);
        }
        return array_values($rows);
    }

    public static function milestones(int $id)
    {
        return DB::table('stages as s')->leftJoin('completions as c','c.stage_id','=','s.id')->join('employees as e','e.id','=','s.employee_id')
            ->where('s.project_id',$id)->get(['s.name','s.target_date','e.name as owner','c.work_date as actual','c.evidence'])
            ->sortBy(fn($row)=>array_search($row->name,explode(',',ProjectCatalog::STAGES),true))->values();
    }

    public static function sales(object $project): array
    {
        $order=DB::table('sales_orders')->find($project->sales_order_id);
        $value=$order->quantity*$order->unit_price;
        $done=self::milestones($project->id)->whereNotNull('actual')->pluck('name')->all();
        $earned=$invoiced=$paid=$deposit=$receivable=$refund=0;
        $terms=DB::table('contract_terms')->where('project_id',$project->id)->orderBy('due_date')->orderBy('id')->get();
        $allocated=0;
        $full=(int)$terms->sum('percent')===100;
        foreach($terms as $index=>$term){
            $term->value=intdiv($value,100)*$term->percent+intdiv(($value%100)*$term->percent,100);
            if($full && $index===$terms->count()-1) $term->value=$value-$allocated;
            $allocated+=$term->value;
            $term->eligible=$term->trigger_stage==='Kontrak' || in_array($term->trigger_stage,$done,true);
            $entries=DB::table('customer_ledger')->where('term_id',$term->id)->selectRaw('kind,sum(amount) as total')->groupBy('kind')->pluck('total','kind');
            $term->invoiced=(int)$entries->get('Faktur',0);
            $term->paid=$entries->get('Pembayaran',0)-$entries->get('Refund keluar',0);
            $earned+=$term->eligible?$term->value:0;
            if($term->trigger_stage==='Kontrak') $deposit+=$term->paid;
            $invoiced+=$term->invoiced; $paid+=$term->paid;
            $receivable+=max(0,$term->invoiced-$term->paid);
            $refund+=max(0,$term->paid-$term->value);
        }
        return ['contract_value'=>$value,'deposit_received'=>$deposit,'earned'=>$earned,'billable'=>$earned-$invoiced,'not_due'=>$value-$earned,
            'invoiced'=>$invoiced,'paid'=>$paid,'receivable'=>$receivable,'refund_due'=>$refund,'terms'=>$terms];
    }
}
