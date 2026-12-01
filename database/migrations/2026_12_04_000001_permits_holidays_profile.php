<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Personal permits on top of leave requests, company holidays (cuti bersama / libur nasional) and
 * employee profile fields.
 *
 * A permit is a leave request whose type has kind "permit": it needs a category and a photo and may
 * cover a few hours. Leave and permits keep sharing one table, one approval flow and one history.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('permit_categories', function (Blueprint $t) {
            $t->id();
            $t->string('name', 100)->unique();
            $t->string('description', 500)->nullable();
            $t->unsignedSmallInteger('sort_order')->default(0);
            $t->boolean('active')->default(true);
            $t->timestamps();
        });
        foreach (['Sakit', 'Keperluan keluarga', 'Keperluan pribadi', 'Keperluan mendesak', 'Lainnya'] as $i => $name)
            DB::table('permit_categories')->insertOrIgnore(['name' => $name, 'sort_order' => ($i + 1) * 10, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);

        Schema::table('leave_types', fn (Blueprint $t) => $t->string('kind', 10)->default('leave'));
        DB::table('leave_types')->where('name', 'Izin pribadi')->update(['kind' => 'permit']);

        Schema::table('leave_requests', function (Blueprint $t) {
            $t->foreignId('permit_category_id')->nullable()->constrained('permit_categories');
            $t->string('start_time', 5)->nullable();
            $t->string('end_time', 5)->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('cancelled_at')->nullable();
        });
        Schema::create('leave_attachments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('leave_request_id')->constrained()->cascadeOnDelete();
            $t->string('path');
            $t->string('mime', 40);
            $t->unsignedInteger('size');
            $t->unsignedInteger('width')->nullable();
            $t->unsignedInteger('height')->nullable();
            $t->string('sha256', 64);
            $t->foreignId('uploaded_by')->constrained('accounts');
            $t->timestamp('created_at')->nullable();
        });

        Schema::create('company_holidays', function (Blueprint $t) {
            $t->id();
            $t->string('name', 120);
            // cuti-bersama: company-wide day off; libur-nasional: public holiday. Weekly days off come from shift masters.
            $t->string('kind', 20)->default('cuti-bersama');
            $t->date('start_date');
            $t->date('end_date');
            $t->string('description', 500)->nullable();
            // all: every employee; custom: only employees matching one of the targets.
            $t->string('scope', 10)->default('all');
            $t->boolean('active')->default(true);
            $t->foreignId('created_by')->nullable()->constrained('accounts')->nullOnDelete();
            $t->timestamps();
            $t->index(['active', 'start_date', 'end_date']);
        });
        Schema::create('company_holiday_targets', function (Blueprint $t) {
            $t->id();
            $t->foreignId('holiday_id')->constrained('company_holidays')->cascadeOnDelete();
            $t->foreignId('department_id')->nullable()->constrained()->cascadeOnDelete();
            $t->foreignId('office_id')->nullable()->constrained()->cascadeOnDelete();
            $t->foreignId('position_id')->nullable()->constrained()->cascadeOnDelete();
            $t->foreignId('employee_id')->nullable()->constrained()->cascadeOnDelete();
            $t->index('holiday_id');
        });

        Schema::table('employees', function (Blueprint $t) {
            $t->string('phone', 30)->nullable();
            $t->string('address', 500)->nullable();
            $t->date('birth_date')->nullable();
            $t->string('gender', 12)->nullable();
            $t->string('photo_path')->nullable();
        });

        $after = fn (string $code) => DB::table('menus')->where('code', $code)->value('sort_order') ?? 50;
        $menus = [
            ['permit-categories', 'Cuti & izin', 'Kategori izin', $after('leave-types'), ['view', 'create', 'edit', 'delete']],
            ['holidays', 'Kehadiran', 'Cuti bersama & hari libur', $after('shifts'), ['view', 'create', 'edit', 'delete']],
        ];
        foreach ($menus as [$code, $group, $name, $order, $actions]) {
            DB::table('menus')->insertOrIgnore(['code' => $code, 'section' => 'HRIS', 'group_name' => $group, 'name' => $name, 'sort_order' => $order]);
            $menu = DB::table('menus')->where('code', $code)->value('id');
            foreach ($actions as $action) DB::table('permissions')->insertOrIgnore(['menu_id' => $menu, 'action' => $action]);
            foreach (['hr-staff', 'manager', 'administrator'] as $role) {
                $roleId = DB::table('roles')->where('code', $role)->value('id');
                if (!$roleId) continue;
                DB::table('role_menu_access')->insertOrIgnore(['role_id' => $roleId, 'menu_id' => $menu, 'all_records' => true, 'scope' => 'all']);
                $granted = $role === 'hr-staff' ? array_diff($actions, ['delete']) : $actions;
                foreach (DB::table('permissions')->where('menu_id', $menu)->whereIn('action', $granted)->pluck('id') as $pid)
                    DB::table('role_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $pid]);
            }
        }
    }

    public function down(): void
    {
        DB::table('menus')->whereIn('code', ['permit-categories', 'holidays'])->delete();
        Schema::table('employees', fn (Blueprint $t) => $t->dropColumn(['phone', 'address', 'birth_date', 'gender', 'photo_path']));
        Schema::dropIfExists('company_holiday_targets');
        Schema::dropIfExists('company_holidays');
        Schema::dropIfExists('leave_attachments');
        Schema::table('leave_requests', function (Blueprint $t) {
            $t->dropConstrainedForeignId('permit_category_id');
            $t->dropColumn(['start_time', 'end_time', 'created_at', 'cancelled_at']);
        });
        Schema::table('leave_types', fn (Blueprint $t) => $t->dropColumn('kind'));
        Schema::dropIfExists('permit_categories');
    }
};
