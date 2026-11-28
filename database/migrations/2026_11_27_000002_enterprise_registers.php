<?php

use App\Core\Authorization\Catalog;
use App\Core\Authorization\Registers;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        foreach((Registers::HR + \Tea\ERP\Resources::FORMS) as $key=>$fields){
            Schema::create(Registers::table($key),function(Blueprint $t) use($key,$fields){
                $t->id();
                foreach($fields as $field=>$type){
                    if(str_starts_with($type,'ref:')) $t->foreignId($field)->constrained(Registers::table(substr($type,4)));
                    elseif(in_array($type,['money','positive','signed','year'])) $t->bigInteger($field);
                    elseif($type==='date') $t->date($field);
                    elseif($type==='datetime') $t->dateTime($field);
                    else $t->string($field);
                    if($type==='code' || ($type==='name' && count($fields)===1)) $t->unique($field);
                }
                if($key==='balances') $t->unique(['employee_id','year']);
                if($key==='purchase-orders') $t->unique('purchase_request_id');
                if($key==='pay-periods') $t->unique('period');
                if(in_array($key,Catalog::REQUESTS)) {
                    $t->foreignId('requester_id')->constrained('accounts'); $t->string('status')->index();
                }
            });
        }
        Schema::create('stock_balances',function(Blueprint $t){
            $t->id(); $t->foreignId('product_id')->constrained(); $t->foreignId('warehouse_id')->constrained();
            $t->bigInteger('quantity'); $t->unique(['product_id','warehouse_id']);
        });
        foreach(['department'=>'departments','position'=>'positions'] as $column=>$table)
            foreach(DB::table('employees')->distinct()->pluck($column) as $name) DB::table($table)->insert(['name'=>$name]);
        foreach(['Cuti tahunan','Izin pribadi'] as $name) DB::table('leave_types')->insert(['name'=>$name]);
    }
    public function down(): void
    {
        Schema::dropIfExists('stock_balances');
        foreach(array_reverse(array_keys((Registers::HR + \Tea\ERP\Resources::FORMS))) as $key) Schema::dropIfExists(Registers::table($key));
    }
};

