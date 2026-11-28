<?php

namespace Tea\ERP;

// Keys are fixed server-side. "ref" fields create foreign keys and populate selects.
final class Resources
{
    public const FORMS=[
        'categories'=>['name'=>'name'],
        'products'=>['code'=>'code','name'=>'name','category_id'=>'ref:categories','unit'=>'text'],
        'warehouses'=>['code'=>'code','name'=>'name','address'=>'text'],
        'suppliers'=>['code'=>'code','name'=>'name','contact'=>'text'],
        'customers'=>['code'=>'code','name'=>'name','contact'=>'text'],
        'assets'=>['code'=>'code','name'=>'name','acquired_on'=>'date','amount'=>'money','location'=>'text'],
        'journal'=>['reference'=>'code','work_date'=>'date','debit_account'=>'text','credit_account'=>'text','amount'=>'positive','description'=>'text'],
        'purchase-requests'=>['product_id'=>'ref:products','quantity'=>'positive','reason'=>'text'],
        'purchase-orders'=>['reference'=>'code','purchase_request_id'=>'ref:purchase-requests','supplier_id'=>'ref:suppliers','unit_price'=>'money','work_date'=>'date'],
        'sales-orders'=>['reference'=>'code','customer_id'=>'ref:customers','product_id'=>'ref:products','quantity'=>'positive','unit_price'=>'money','work_date'=>'date'],
        'adjustments'=>['warehouse_id'=>'ref:warehouses','product_id'=>'ref:products','quantity'=>'signed','reason'=>'text'],
        'transfers'=>['warehouse_id'=>'ref:warehouses','destination_id'=>'ref:warehouses','product_id'=>'ref:products','quantity'=>'positive','reason'=>'text'],
        'counts'=>['warehouse_id'=>'ref:warehouses','product_id'=>'ref:products','quantity'=>'money','reason'=>'text'],
    ];
}

