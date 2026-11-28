<?php

namespace App\Core\Authorization;

require_once base_path('erp/src/Resources.php');

require_once base_path('erp/src/Stock.php');

require_once base_path('erp/src/ProjectCatalog.php');
require_once base_path('erp/src/ProjectBooks.php');
require_once base_path('erp/src/ProjectPosting.php');

use Tea\ERP\ProjectCatalog;
use Tea\ERP\ProjectPosting;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Tea\ERP\Resources;

class Registers
{
    public const HR=[
        'departments'=>['name'=>'name'],'positions'=>['name'=>'name'],'leave-types'=>['name'=>'name'],
        'balances'=>['employee_id'=>'ref:employees','year'=>'year','days'=>'money'],
        'pay-periods'=>['period'=>'month','description'=>'text'],'salary-components'=>['name'=>'name','kind'=>'enum:Tunjangan,Potongan,Gaji pokok'],
        'corrections'=>['shift_id'=>'ref:shifts','kind'=>'enum:in,out','requested_at'=>'datetime','reason'=>'text'],
    ];
    public static function forms(): array { return self::HR + Resources::FORMS + ProjectCatalog::FORMS; }
    public static function table(string $key): string
    {
        abort_unless(isset(self::forms()[$key]) || in_array($key,['employees','shifts']),404);
        return str_replace('-','_',$key);
    }

    public function listing(Request $r,string $key)
    {
        Access::check($r,$key);
        if($key==='stock') return DB::table('stock_balances')->join('products','products.id','=','stock_balances.product_id')
            ->join('warehouses','warehouses.id','=','stock_balances.warehouse_id')->get(['stock_balances.id','products.name as product','warehouses.name as warehouse','quantity']);
        if($key==='contracts') return Scope::apply(DB::table('employees'),'id',$r,'contracts')->orderBy('name')->get(['id','name','department','position','contract_type','contract_start','contract_end']);
        $query=DB::table(self::table($key));
        if(in_array($key,Catalog::REQUESTS) && !$r->attributes->get('menus')[$key]['all']) $query->where('requester_id',$r->user()->id);
        if($key==='balances') Scope::apply($query,'employee_id',$r,'balances');
        return $query->orderByDesc('id')->get();
    }

    public function save(Request $r,string $key,?int $id=null)
    {
        Access::check($r,$key,$id?'edit':'create');
        $table=self::table($key);
        $fields=self::forms()[$key] ?? abort(404);
        $posted=in_array($key,['transfers','adjustments','counts','journal','purchase-requests','corrections']);
        abort_if($id && $posted,409,'Dokumen yang sudah diajukan atau dibukukan bersifat final.');
        if($id) abort_unless(DB::table($table)->find($id),404);
        $rules=[];
        foreach($fields as $field=>$type){
            $rule=match(true){
                str_starts_with($type,'ref:')=>'integer|exists:'.self::table(substr($type,4)).',id',
                str_starts_with($type,'enum:')=>'string|in:'.substr($type,5),
                $type==='date'=>'date_format:Y-m-d',$type==='datetime'=>'date',$type==='month'=>'date_format:Y-m',
                $type==='year'=>'integer|between:1900,2200',$type==='positive'=>'integer|between:1,1000000000',
                $type==='percent'=>'integer|between:1,100',$type==='bool'=>'boolean',
                $type==='signed'=>'integer|not_in:0|between:-1000000000,1000000000',$type==='money'=>'integer|between:0,1000000000',
                default=>'string|max:180'
            };
            $rules[$field]='required|'.$rule;
            if(in_array($type,['name','code']) && ($type==='code' || count($fields)===1)) $rules[$field].='|unique:'.$table.','.$field.','.($id ?? 'NULL');
        }
        $offer=null;
        if($key==='purchase-orders' && $r->filled('offer_id')){
            $r->validate(['offer_id'=>'required|integer|exists:offers,id']);
            $offer=DB::table('offers')->find($r->integer('offer_id'));
            $r->merge(['unit_price'=>intdiv($offer->unit_price,$offer->conversion)]);
        }
        $data=$r->validate($rules);
        foreach ($fields as $field => $type) {
            if ($type === 'bool') $data[$field] = (bool) $data[$field];
        }
        if($offer){
            $request=DB::table('purchase_requests')->find($data['purchase_request_id']);
            abort_unless($offer->supplier_id==$data['supplier_id'] && $offer->product_id==$request->product_id,422,'Penawaran harus sesuai pemasok dan barang.');
            abort_if($request->quantity%$offer->conversion || $offer->unit_price%$offer->conversion,422,'Kuantitas harus kelipatan kemasan dengan harga rupiah bulat per satuan dasar.');
            $data+=['offer_id'=>$offer->id,'conversion'=>$offer->conversion,'purchase_unit'=>$offer->purchase_unit,'pack_price'=>$offer->unit_price,'lead_days'=>$offer->lead_days];
        } elseif($key==='purchase-orders') $data+=['offer_id'=>null,'conversion'=>1,'purchase_unit'=>null,'pack_price'=>null,'lead_days'=>null];
        if($key==='balances'){
            \App\Shared\EmployeeRecords::authorizeEmployee($r,$key,$data['employee_id']);
            if($id) \App\Shared\EmployeeRecords::authorizeEmployee($r,$key,DB::table($table)->where('id',$id)->value('employee_id'));
        }
        if($key==='journal') abort_if($data['debit_account']===$data['credit_account'],422,'Akun debit dan kredit harus berbeda.');
        if($key==='corrections') {
            abort_if(DB::table('corrections')->where(['shift_id'=>$data['shift_id'],'kind'=>$data['kind'],'requester_id'=>$r->user()->id,'status'=>'Menunggu'])->exists(),409,'Koreksi serupa sedang diproses.');
            $shift=DB::table('shifts')->find($data['shift_id']);
            abort_unless($shift && $shift->employee_id==$r->user()->employee_id,403);
            $time=\Carbon\CarbonImmutable::parse($data['requested_at'],config('hris.timezone'));
            [$start,$end]=\App\Modules\HRIS\Shift\ShiftTime::bounds($shift);
            abort_if($time<$start->subDay() || $time>$end->addDay(),422,'Waktu koreksi di luar jadwal.');
            $data['requested_at']=$time->utc()->toDateTimeString();
        }
        if($key==='purchase-orders') abort_unless(DB::table('purchase_requests')->where('id',$data['purchase_request_id'])->where('status','Disetujui')->exists(),422,'Permintaan pembelian harus disetujui.');
        try {
            return DB::transaction(function() use($key,$table,$data,$r,$id){
                if($id) ProjectPosting::guardEdit($key,DB::table($table)->where('id',$id)->lockForUpdate()->first());
                if(isset(ProjectCatalog::FORMS[$key])) ProjectPosting::prepare($key,$data,$id);
                if(in_array($key,Catalog::REQUESTS)) $data+=['requester_id'=>$r->user()->id,'status'=>'Menunggu'];
                if($id){
                    if(in_array($key,['departments','positions'])){
                        $column=$key==='departments'?'department':'position';
                        DB::table('employees')->where($column,DB::table($table)->where('id',$id)->value('name'))->update([$column=>$data['name']]);
                    }
                    DB::table($table)->where('id',$id)->update($data);
                } else {
                    $id=DB::table($table)->insertGetId($data);
                    if(in_array($key,['adjustments','transfers','counts'])) \Tea\ERP\Stock::post($key,$data);
                    if(in_array($key,Catalog::REQUESTS)) \App\Core\Approval\Process::begin($key,$id,$r->user());
                }
                return DB::table($table)->find($id);
            });
        } catch(QueryException $e){ if($e instanceof \Illuminate\Database\UniqueConstraintViolationException) abort(409,'Catatan sudah ada.'); throw $e; }
    }

    public function remove(Request $r,string $key,int $id)
    {
        Access::check($r,$key,'delete');
        abort_unless(isset(self::forms()[$key]),405);
        abort_if(in_array($key,['adjustments','transfers','counts','journal','purchase-requests','corrections']),409,'Dokumen yang dibukukan memiliki riwayat permanen.');
        $table=self::table($key);
        if($key==='balances') \App\Shared\EmployeeRecords::authorizeEmployee($r,$key,DB::table($table)->where('id',$id)->value('employee_id'));
        if(in_array($key,['departments','positions','leave-types'])){
            [$target,$column]=match($key){'departments'=>['employees','department'],'positions'=>['employees','position'],default=>['leave_requests','type']};
            abort_if(DB::table($target)->where($column,DB::table($table)->where('id',$id)->value('name'))->exists(),409,'Data masih digunakan.');
        }
        $row=DB::table($table)->where('id',$id)->lockForUpdate()->first();
        abort_unless($row,404);
        ProjectPosting::guardEdit($key,$row);
        try { abort_unless(DB::table($table)->where('id',$id)->delete(),404); }
        catch(QueryException $e){ if(str_starts_with((string)$e->getCode(),'23')) abort(409,'Data masih digunakan.'); throw $e; }
        return response()->noContent();
    }
}

