<?php

namespace App\Modules\HRIS\Leave;

use App\Core\Authorization\Access;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Categories of personal permits (Sakit, Keperluan keluarga, ...), managed by HR. Used categories can only be deactivated. */
class PermitCategories
{
    public const FIELDS = ['name' => 'text', 'description' => 'optional-text', 'sort_order' => 'optional-money', 'active' => 'bool'];

    public function index(Request $r)
    {
        Access::check($r, 'permit-categories');
        $usage = DB::table('leave_requests')->whereNotNull('permit_category_id')->selectRaw('permit_category_id, count(*) as total')
            ->groupBy('permit_category_id')->pluck('total', 'permit_category_id');
        return DB::table('permit_categories')->orderBy('sort_order')->orderBy('name')->get(['id', 'name', 'description', 'sort_order', 'active'])
            ->each(fn ($row) => $row->usage = (int) ($usage[$row->id] ?? 0));
    }

    /** Active categories for the request forms. */
    public static function options(): array
    {
        return DB::table('permit_categories')->where('active', true)->orderBy('sort_order')->orderBy('name')->get(['id', 'name', 'description'])->all();
    }

    public function save(Request $r, ?int $id = null)
    {
        Access::check($r, 'permit-categories', $id ? 'edit' : 'create');
        abort_if($id && !DB::table('permit_categories')->where('id', $id)->exists(), 404);
        foreach (['description', 'sort_order'] as $field) if ($r->input($field) === '') $r->merge([$field => null]);
        $data = $r->validate(['name' => ['required', 'string', 'max:100', Rule::unique('permit_categories', 'name')->ignore($id)],
            'description' => 'nullable|string|max:500', 'sort_order' => 'nullable|integer|between:0,9999', 'active' => 'required|boolean'],
            ['name.unique' => 'Kategori dengan nama ini sudah ada.', 'required' => ':attribute wajib diisi.'], ['name' => 'Nama kategori']);
        $data['active'] = filter_var($data['active'], FILTER_VALIDATE_BOOLEAN);
        $data['sort_order'] = (int) ($data['sort_order'] ?? 0);
        if ($id) DB::table('permit_categories')->where('id', $id)->update($data + ['updated_at' => now()]);
        else $id = DB::table('permit_categories')->insertGetId($data + ['created_at' => now(), 'updated_at' => now()]);
        return DB::table('permit_categories')->find($id);
    }

    public function remove(Request $r, int $id)
    {
        Access::check($r, 'permit-categories', 'delete');
        abort_unless(DB::table('permit_categories')->where('id', $id)->exists(), 404);
        abort_if(DB::table('leave_requests')->where('permit_category_id', $id)->exists(), 409,
            'Kategori sudah dipakai pada pengajuan izin. Nonaktifkan agar histori pengajuan tetap utuh.');
        DB::table('permit_categories')->where('id', $id)->delete();
        return response()->noContent();
    }
}
