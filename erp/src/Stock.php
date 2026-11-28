<?php

namespace Tea\ERP;

use Illuminate\Support\Facades\DB;

class Stock
{
    public static function post(string $type,array $data): void
    {
        $warehouse=(int)$data['warehouse_id'];
        $destination=(int)($data['destination_id'] ?? 0);
        abort_if($warehouse===$destination,422,'Gudang asal dan tujuan harus berbeda.');
        $ids=array_filter([$warehouse,$destination]); sort($ids);
        foreach($ids as $id){
            DB::table('stock_balances')->insertOrIgnore(['product_id'=>$data['product_id'],'warehouse_id'=>$id,'quantity'=>0]);
        }
        $rows=DB::table('stock_balances')->where('product_id',$data['product_id'])->whereIn('warehouse_id',$ids)
            ->orderBy('warehouse_id')->lockForUpdate()->get()->keyBy('warehouse_id');
        $quantity=(int)$data['quantity'];
        $next=match($type){'counts'=>$quantity,'transfers'=>$rows[$warehouse]->quantity-$quantity,default=>$rows[$warehouse]->quantity+$quantity};
        abort_if($next<0,409,'Stok gudang tidak mencukupi.');
        DB::table('stock_balances')->where('id',$rows[$warehouse]->id)->update(['quantity'=>$next]);
        if($destination) DB::table('stock_balances')->where('id',$rows[$destination]->id)->increment('quantity',$quantity);
    }
}

