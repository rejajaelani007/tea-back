<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Configurable leave types and balances with a ledger.
 * balances.days stays the remaining balance so older readers keep working. Every change to it is a ledger entry.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('leave_types',function(Blueprint $t){
            $t->boolean('deducts_balance')->default(false);
            $t->unsignedInteger('default_days')->nullable();
            $t->string('count_basis',12)->default('calendar');
            $t->boolean('allow_negative')->default(false);
            $t->unsignedInteger('max_days_per_request')->nullable();
            $t->string('description',500)->nullable();
            $t->boolean('active')->default(true);
        });
        // Annual leave follows the statutory minimum of 12 working days. HR can change it in the portal.
        DB::table('leave_types')->where('name','Cuti tahunan')->update(['deducts_balance'=>true,'default_days'=>12,'count_basis'=>'workdays']);
        $annual=DB::table('leave_types')->where('name','Cuti tahunan')->value('id');

        Schema::table('leave_requests',function(Blueprint $t){
            $t->foreignId('leave_type_id')->nullable()->constrained('leave_types');
            $t->unsignedInteger('days')->nullable();
        });
        foreach(DB::table('leave_types')->get() as $type) DB::table('leave_requests')->where('type',$type->name)->update(['leave_type_id'=>$type->id]);

        Schema::table('balances',function(Blueprint $t){
            $t->dropUnique(['employee_id','year']);
            $t->foreignId('leave_type_id')->nullable()->constrained('leave_types');
            $t->bigInteger('entitled')->default(0);
            $t->bigInteger('carried')->default(0);
            $t->string('notes',500)->nullable();
            $t->unique(['employee_id','leave_type_id','year']);
        });
        Schema::create('leave_balance_entries',function(Blueprint $t){
            $t->id();
            $t->foreignId('balance_id')->constrained('balances');
            $t->string('kind',30);
            $t->bigInteger('days');
            $t->foreignId('leave_request_id')->nullable()->constrained('leave_requests');
            $t->string('notes',500)->nullable();
            $t->foreignId('actor_id')->nullable()->constrained('accounts');
            $t->timestamp('created_at');
            $t->index('balance_id');
        });

        // Existing rows held only the remaining days. Approved annual leave was already deducted with calendar days,
        // so the original quota is rebuilt as remaining + those days and the history is written to the ledger.
        foreach(DB::table('balances')->get() as $balance){
            $used=[];
            if($annual) foreach(DB::table('leave_requests')->where(['employee_id'=>$balance->employee_id,'type'=>'Cuti tahunan','status'=>'Disetujui'])->get() as $leave){
                $start=CarbonImmutable::parse($leave->start_date); $end=CarbonImmutable::parse($leave->end_date);
                if($start->year>$balance->year || $end->year<$balance->year) continue;
                $low=$start->max($start->setDate($balance->year,1,1)); $high=$end->min($end->setDate($balance->year,12,31));
                $used[$leave->id]=1+(int)$low->diffInDays($high);
            }
            $entitled=$balance->days+array_sum($used);
            DB::table('balances')->where('id',$balance->id)->update(['leave_type_id'=>$annual,'entitled'=>$entitled]);
            DB::table('leave_balance_entries')->insert(['balance_id'=>$balance->id,'kind'=>'Kuota','days'=>$entitled,'notes'=>'Saldo awal hasil migrasi','created_at'=>now()]);
            foreach($used as $leave=>$days) DB::table('leave_balance_entries')->insert(['balance_id'=>$balance->id,'kind'=>'Pemakaian','days'=>-$days,
                'leave_request_id'=>$leave,'notes'=>'Cuti disetujui sebelum migrasi','created_at'=>now()]);
        }
        foreach(DB::table('leave_requests')->whereNull('days')->get() as $leave)
            DB::table('leave_requests')->where('id',$leave->id)->update(['days'=>1+(int)CarbonImmutable::parse($leave->start_date)->diffInDays(CarbonImmutable::parse($leave->end_date))]);
    }

    public function down(): void
    {
        Schema::dropIfExists('leave_balance_entries');
        Schema::table('balances',function(Blueprint $t){
            $t->dropUnique(['employee_id','leave_type_id','year']);
            $t->dropConstrainedForeignId('leave_type_id');
            $t->dropColumn(['entitled','carried','notes']);
            $t->unique(['employee_id','year']);
        });
        Schema::table('leave_requests',function(Blueprint $t){ $t->dropConstrainedForeignId('leave_type_id'); $t->dropColumn('days'); });
        Schema::table('leave_types',fn(Blueprint $t)=>$t->dropColumn(['deducts_balance','default_days','count_basis','allow_negative','max_days_per_request','description','active']));
    }
};
