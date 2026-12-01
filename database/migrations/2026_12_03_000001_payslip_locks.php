<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Payslip password. An employee's own slips stay masked until the payslip password is entered;
 * the unlock lasts a few minutes on the session token that entered it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payslip_locks', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->unique()->constrained()->cascadeOnDelete();
            $t->string('password');
            // Account that set the current password; self_set is false when a supervisor or HR chose it.
            $t->foreignId('set_by')->nullable()->constrained('accounts')->nullOnDelete();
            $t->boolean('self_set')->default(true);
            $t->unsignedSmallInteger('failed_attempts')->default(0);
            $t->timestamp('blocked_until')->nullable();
            $t->timestamp('updated_at')->nullable();
        });
        Schema::create('payslip_resets', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $t->foreignId('requester_id')->constrained('accounts');
            $t->string('reason', 500)->nullable();
            $t->string('status')->default('Menunggu');
            $t->timestamp('created_at')->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->index(['employee_id', 'status']);
        });
        Schema::table('access_tokens', fn (Blueprint $t) => $t->timestamp('payslip_unlocked_until')->nullable());

        $order = (DB::table('menus')->where('code', 'payroll')->value('sort_order') ?? 50);
        DB::table('menus')->insertOrIgnore(['code' => 'payslip-locks', 'section' => 'HRIS', 'group_name' => 'Penggajian', 'name' => 'Kunci slip gaji', 'sort_order' => $order]);
        $menu = DB::table('menus')->where('code', 'payslip-locks')->value('id');
        foreach (['view', 'edit', 'approve', 'reject'] as $action) DB::table('permissions')->insertOrIgnore(['menu_id' => $menu, 'action' => $action]);
        // Supervisors manage their direct reports; HR, managers and administrators manage everyone.
        foreach (['hr-staff' => 'all', 'manager' => 'all', 'administrator' => 'all', 'supervisor' => 'team'] as $role => $scope) {
            $roleId = DB::table('roles')->where('code', $role)->value('id');
            if (!$roleId) continue;
            DB::table('role_menu_access')->insertOrIgnore(['role_id' => $roleId, 'menu_id' => $menu, 'all_records' => $scope === 'all', 'scope' => $scope]);
            foreach (DB::table('permissions')->where('menu_id', $menu)->pluck('id') as $pid)
                DB::table('role_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $pid]);
        }

        // Forgotten-password requests: the direct supervisor decides, HR when the supervisor cannot.
        if (!DB::table('approval_workflows')->where('type', 'payslip-locks')->exists()) {
            $workflow = DB::table('approval_workflows')->insertGetId(['type' => 'payslip-locks', 'enabled' => true, 'name' => 'Standar', 'priority' => 1000]);
            DB::table('approval_workflow_steps')->insert(['workflow_id' => $workflow, 'level' => 1, 'mode' => 'any', 'manager' => true, 'manager_level' => 1,
                'name' => 'Atasan langsung', 'fallback_role_id' => DB::table('roles')->where('code', 'hr-staff')->value('id') ?? DB::table('roles')->where('code', 'manager')->value('id')]);
        }
    }

    public function down(): void
    {
        $workflows = DB::table('approval_workflows')->where('type', 'payslip-locks')->pluck('id');
        DB::table('approval_workflow_steps')->whereIn('workflow_id', $workflows)->delete();
        DB::table('approval_workflows')->whereIn('id', $workflows)->delete();
        DB::table('menus')->where('code', 'payslip-locks')->delete();
        Schema::table('access_tokens', fn (Blueprint $t) => $t->dropColumn('payslip_unlocked_until'));
        Schema::dropIfExists('payslip_resets');
        Schema::dropIfExists('payslip_locks');
    }
};
