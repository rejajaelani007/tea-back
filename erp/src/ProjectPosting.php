<?php

namespace Tea\ERP;

use Illuminate\Support\Facades\DB;

final class ProjectPosting
{
    public static function guardEdit(string $key,object $old): void
    {
        if($key==='sales-orders') abort_if(DB::table('projects')->where('sales_order_id',$old->id)->exists(),409,'Pesanan sudah menjadi kontrak proyek.');
        if($key==='purchase-orders') foreach(['project_orders','receipts','deliveries','vendor_ledger','vendor_terms'] as $table)
            abort_if(DB::table($table)->where('purchase_order_id',$old->id)->exists(),409,'PO sudah memiliki transaksi.');
        if($key==='bom-lines') self::openRevision($old->finished_id,$old->revision);
        if($key==='stages') abort_if(DB::table('completions')->where('stage_id',$old->id)->exists(),409,'Tahap sudah selesai.');
        if($key==='sites') abort_if(DB::table('projects')->where('site_id',$old->id)->exists(),409,'Lokasi sudah terikat kontrak.');
        if(isset(ProjectCatalog::FORMS[$key])) abort_unless(in_array($key,ProjectCatalog::EDITABLE,true),409,'Dokumen sudah dibukukan.');
    }

    private static function openRevision(int $product,string $revision): void
    {
        abort_if(DB::table('projects')->join('sales_orders','sales_orders.id','=','projects.sales_order_id')->where(['product_id'=>$product,'revision'=>$revision])->exists(),409,'Revisi BOM digunakan proyek. Buat revisi baru atau dokumen perubahan kebutuhan proyek.');
    }

    public static function prepare(string $key,array &$d,?int $id): void
    {
        if($key==='expense-policies' && $d['mode']==='Tunjangan tetap') abort_if($d['rate']<1 || $d['rate']>$d['ceiling'],422,'Tarif tetap wajib positif dan dalam batas nominal.');
        if($key==='bom-lines'){
            $category=DB::table('products')->join('categories','categories.id','=','products.category_id')->where('products.id',$d['product_id'])->value('categories.name');
            abort_if($category==='Alat kerja',422,'Pinjam alat melalui serah terima alat.');
            self::openRevision($d['finished_id'],$d['revision']);
            abort_if($d['finished_id']==$d['product_id'],422,'Barang jadi tidak dapat menjadi komponennya sendiri.');
        }
        if($key==='projects'){
            $order=DB::table('sales_orders')->where('id',$d['sales_order_id'])->lockForUpdate()->first();
            abort_unless(DB::table('sites')->where(['id'=>$d['site_id'],'customer_id'=>$order->customer_id])->exists(),422,'Lokasi harus milik pelanggan pada pesanan.');
            abort_unless(DB::table('bom_lines')->where(['finished_id'=>$order->product_id,'revision'=>$d['revision']])->exists(),422,'BOM produk dan revisi belum tersedia.');
        }
        if(isset($d['purchase_order_id'])) self::procurement($key,$d,$id);
        if(isset($d['project_id'])){
            $project=DB::table('projects')->where('id',$d['project_id'])->lockForUpdate()->first();
            if(in_array($key,['issues','material-changes'])){
                abort_if(ProjectBooks::milestones($project->id)->where('name','Perakitan')->whereNotNull('actual')->isNotEmpty(),409,'Perakitan telah selesai.');
                $line=collect(ProjectBooks::needs($project))->firstWhere('product_id',$d['product_id']);
                $remaining=($line['required'] ?? 0)-($line['issued'] ?? 0);
                if($key==='issues'){
                    abort_if($d['quantity']>$remaining,422,'Pemakaian melebihi kebutuhan proyek.');
                    $booked=DB::table('issues')->where(['project_id'=>$project->id,'product_id'=>$d['product_id']])->sum('material_cost');
                    $cost=$line['estimated_cost']-$booked;
                    $d['material_cost']=(int)round($cost*($d['quantity']/$remaining));
                    Stock::post('adjustments',['product_id'=>$d['product_id'],'warehouse_id'=>$project->warehouse_id,'quantity'=>-$d['quantity']]);
                } else {
                    abort_if($remaining+$d['quantity']<0,422,'Perubahan mengurangi kebutuhan di bawah jumlah terpakai.');
                    $booked=DB::table('issues')->where(['project_id'=>$project->id,'product_id'=>$d['product_id']])->sum('material_cost');
                    abort_if(($line['estimated_cost'] ?? 0)+$d['quantity']*$d['unit_price']<$booked,422,'Perubahan biaya melampaui anggaran bahan yang belum terpakai.');
                }
            }
            if($key==='contract-terms'){
                abort_if(DB::table('contract_terms')->where('project_id',$project->id)->sum('percent')+$d['percent']>100,422,'Total termin melebihi 100%.');
            }
            if($key==='tool-movements'){
                DB::table('assets')->where('id',$d['asset_id'])->lockForUpdate()->first();
                $last=DB::table('tool_movements')->where('asset_id',$d['asset_id'])->orderByDesc('id')->first();
                $open=$last && $last->kind==='Pinjam';
                abort_if($d['kind']==='Pinjam'?$open:(!$open || $last->employee_id!=$d['employee_id'] || $last->project_id!=$d['project_id']),409,'Periksa status dan pemegang alat.');
                abort_if($last && $d['work_date']<$last->work_date,422,'Tanggal mendahului mutasi terakhir.');
                DB::table('assets')->where('id',$d['asset_id'])->update(['location'=>$d['location']]);
            }
        }
        if($key==='completions'){
            $stage=DB::table('stages')->find($d['stage_id']);
            $project=DB::table('projects')->where('id',$stage->project_id)->lockForUpdate()->first();
            $order=DB::table('sales_orders')->find($project->sales_order_id);
            $sequence=explode(',',ProjectCatalog::STAGES);
            $index=array_search($stage->name,$sequence,true);
            if($index>0){
                $previous=ProjectBooks::milestones($project->id)->firstWhere('name',$sequence[$index-1]);
                abort_unless($previous && $previous->actual && $previous->actual<=$d['work_date'],422,'Selesaikan tahap sebelumnya terlebih dahulu.');
            }
            if($index===0){
                foreach(ProjectBooks::needs($project) as $line) abort_if($line['required']!=$line['issued'],422,'Kebutuhan komponen belum terpenuhi.');
            }
            if($index<=1) Stock::post('adjustments',['warehouse_id'=>$project->warehouse_id,'product_id'=>$order->product_id,'quantity'=>($index===0?1:-1)*$order->quantity]);
        }
        if($key==='customer-ledger'){
            $term=DB::table('contract_terms')->where('id',$d['term_id'])->lockForUpdate()->first();
            $project=DB::table('projects')->find($term->project_id);
            $terms=ProjectBooks::sales($project)['terms'];
            abort_if((int)$terms->sum('percent')!==100,422,'Lengkapi termin kontrak hingga 100%.');
            $state=$terms->firstWhere('id',$term->id);
            if($d['kind']==='Faktur'){
                abort_if(!$state->eligible || $d['amount']>$state->value-$state->invoiced,422,'Nilai belum dapat ditagih pada termin ini.');
                $eligibleOn=$term->trigger_stage==='Kontrak'
                    ? DB::table('sales_orders')->where('id',$project->sales_order_id)->value('work_date')
                    : ProjectBooks::milestones($project->id)->firstWhere('name',$term->trigger_stage)->actual;
                abort_if($d['work_date']<$eligibleOn,422,'Tanggal faktur mendahului pemenuhan syarat termin.');
            }
            if($d['kind']==='Refund keluar') abort_if($d['amount']>max(0,$state->paid-$state->value),422,'Refund melampaui kelebihan bayar.');
        }
    }

    private static function procurement(string $key,array $d,?int $id): void
    {
        $po=DB::table('purchase_orders')->where('id',$d['purchase_order_id'])->lockForUpdate()->first();
        $s=ProjectBooks::purchase($po->id);
        abort_if(isset($d['work_date']) && $d['work_date']<$po->work_date,422,'Tanggal dokumen mendahului PO.');
        if($key==='project-orders'){
            $project=DB::table('projects')->find($d['project_id']);
            abort_unless(collect(ProjectBooks::needs($project))->contains('product_id',$s['product_id']),422,'Barang pada PO tidak tercantum dalam kebutuhan proyek.');
        }
        if($key==='deliveries'){
            $sent=DB::table('deliveries')->where('purchase_order_id',$po->id)->sum('quantity');
            $replace=DB::table('receipts')->where('purchase_order_id',$po->id)->whereIn('kind',['Ditolak','Retur'])->sum('quantity');
            abort_if($sent+$d['quantity']>$s['ordered']+$replace,422,'Pengiriman melebihi jumlah pesanan.');
        }
        if($key==='receipts'){
            $limit=match($d['kind']){'Lolos inspeksi','Ditolak'=>$s['inspection'],'Retur'=>$s['accepted'],default=>$s['awaiting']};
            abort_if($d['quantity']>$limit,422,'Jumlah melebihi saldo penerimaan atau pemeriksaan.');
            if($d['kind']!=='Diterima'){
                $byWarehouse=DB::table('receipts')->where(['purchase_order_id'=>$po->id,'warehouse_id'=>$d['warehouse_id']])->selectRaw('kind,sum(quantity) as qty')->groupBy('kind')->pluck('qty','kind');
                $available=$d['kind']==='Retur'?$byWarehouse->get('Lolos inspeksi',0)-$byWarehouse->get('Retur',0):$byWarehouse->get('Diterima',0)-$byWarehouse->get('Lolos inspeksi',0)-$byWarehouse->get('Ditolak',0);
                abort_if($d['quantity']>$available,422,'Saldo di gudang ini tidak mencukupi.');
            }
            if(in_array($d['kind'],['Lolos inspeksi','Retur'])) Stock::post('adjustments',['warehouse_id'=>$d['warehouse_id'],'product_id'=>$s['product_id'],'quantity'=>($d['kind']==='Retur'?-1:1)*$d['quantity']]);
        }
        if($key==='vendor-ledger'){
            $limit=match($d['kind']){
                'Tagihan'=>max(0,$s['accepted']*$po->unit_price-$s['invoiced']),
                'Nota kredit'=>$s['invoiced'],'Klaim refund'=>$s['advance_balance'],'Refund diterima'=>$s['refund_due'],
                default=>null
            };
            abort_if($limit!==null && $d['amount']>$limit,422,'Nilai melebihi saldo dokumen yang dapat direkonsiliasi.');
        }
        if($key==='vendor-terms'){
            $prior=DB::table('vendor_terms')->where('purchase_order_id',$po->id)->when($id,fn($q)=>$q->where('id','!=',$id))->sum('amount');
            abort_if($prior+$d['amount']>$s['order_value'],422,'Jadwal pembayaran melebihi nilai PO.');
        }
    }
}
