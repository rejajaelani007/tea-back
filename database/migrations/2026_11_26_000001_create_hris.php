<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('employees', function (Blueprint $t) {
            $t->id();
            $t->string('code')->unique();
            $t->string('name');
            $t->string('department');
            $t->string('position');
            $t->string('contract_type');
            $t->date('contract_start');
            $t->date('contract_end')->nullable();
            $t->foreignId('manager_id')->nullable()->constrained('employees');
        });
        Schema::create('accounts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->unique()->constrained();
            $t->string('email')->unique();
            $t->string('password');
            $t->string('role');
        });
        Schema::create('access_tokens', function (Blueprint $t) {
            $t->string('digest', 64)->primary();
            $t->foreignId('account_id')->constrained();
            $t->timestamp('expires_at');
        });
        Schema::create('shifts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained();
            $t->date('work_date');
            $t->string('label');
            $t->string('start_time', 5);
            $t->string('end_time', 5);
            $t->unique(['employee_id','work_date']);
        });
        Schema::create('punches', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained();
            $t->foreignId('shift_id')->constrained();
            $t->uuid('client_uuid');
            $t->string('digest', 64);
            $t->string('kind');
            $t->timestamp('captured_at',3);
            $t->timestamp('received_at');
            $t->double('latitude');
            $t->double('longitude');
            $t->double('accuracy_m');
            $t->integer('late_minutes')->default(0);
            $t->integer('overtime_minutes')->default(0);
            $t->unique(['employee_id','client_uuid']);
            $t->unique(['shift_id','kind']);
        });
        Schema::create('punch_photos', function (Blueprint $t) {
            $t->foreignId('punch_id')->primary()->constrained('punches');
            $t->longText('jpeg_base64');
        });
        Schema::create('leave_requests', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained();
            $t->foreignId('approver_id')->constrained('employees');
            $t->string('type');
            $t->date('start_date');
            $t->date('end_date');
            $t->string('reason', 500);
            $t->string('status')->default('Menunggu');
            $t->timestamp('decided_at')->nullable();
        });
        Schema::create('payslips', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained();
            $t->string('period', 7);
            foreach (['base_pay','allowance','deduction','net_pay'] as $field) {
                $t->bigInteger($field);
            }
            $t->unique(['employee_id','period']);
        });
        Schema::create('candidates', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('position');
            $t->string('stage')->default('Lamaran');
        });
        Schema::create('evaluations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained();
            $t->string('period', 7);
            $t->string('indicator');
            $t->decimal('target',12,2);
            $t->decimal('actual',12,2);
            $t->string('unit',30);
            $t->string('feedback',500);
            $t->unique(['employee_id','period','indicator']);
        });
    }

    public function down(): void
    {
        foreach (['evaluations','candidates','payslips','leave_requests','punch_photos','punches','shifts','access_tokens','accounts','employees'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
