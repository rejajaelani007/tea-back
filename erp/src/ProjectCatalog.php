<?php

namespace Tea\ERP;

final class ProjectCatalog
{
    public const STAGES='Perakitan,Pengiriman,Pemasangan,Uji fungsi,Serah terima';
    public const GROUPS=[
        'Rekayasa'=>['offers'=>'Harga vendor','bom-lines'=>'Komponen BOM','sites'=>'Lokasi pelanggan','projects'=>'Proyek pemasangan','material-changes'=>'Perubahan kebutuhan'],
        'Pengadaan proyek'=>['project-orders'=>'Alokasi PO proyek','deliveries'=>'Pengiriman vendor','receipts'=>'Penerimaan & pemeriksaan','vendor-ledger'=>'Tagihan & kas vendor','vendor-terms'=>'Jadwal pembayaran vendor'],
        'Pelaksanaan'=>['issues'=>'Pemakaian komponen','stages'=>'Rencana tahap','completions'=>'Penyelesaian tahap','tool-movements'=>'Serah terima alat'],
        'Penagihan'=>['contract-terms'=>'Termin kontrak','customer-ledger'=>'Faktur & kas pelanggan'],
        'Biaya lapangan'=>['assignments'=>'Penugasan teknisi','expense-policies'=>'Kebijakan biaya','claims'=>'Klaim teknisi'],
    ];
    public const FORMS=[
        'offers'=>['product_id'=>'ref:products','supplier_id'=>'ref:suppliers','purchase_unit'=>'text','conversion'=>'positive','unit_price'=>'money','lead_days'=>'money'],
        'bom-lines'=>['finished_id'=>'ref:products','revision'=>'text','product_id'=>'ref:products','specification'=>'text','quantity'=>'positive','unit_price'=>'money'],
        'sites'=>['customer_id'=>'ref:customers','name'=>'text','address'=>'text','contact'=>'text'],
        'projects'=>['reference'=>'code','name'=>'text','sales_order_id'=>'ref:sales-orders','site_id'=>'ref:sites','revision'=>'text','warehouse_id'=>'ref:warehouses','manager_id'=>'ref:employees'],
        'material-changes'=>['reference'=>'code','project_id'=>'ref:projects','product_id'=>'ref:products','quantity'=>'signed','unit_price'=>'money','reason'=>'text'],
        'project-orders'=>['project_id'=>'ref:projects','purchase_order_id'=>'ref:purchase-orders'],
        'deliveries'=>['reference'=>'code','purchase_order_id'=>'ref:purchase-orders','work_date'=>'date','quantity'=>'positive'],
        'receipts'=>['reference'=>'code','purchase_order_id'=>'ref:purchase-orders','warehouse_id'=>'ref:warehouses','work_date'=>'date','kind'=>'enum:Diterima,Lolos inspeksi,Ditolak,Retur','quantity'=>'positive'],
        'vendor-ledger'=>['reference'=>'code','purchase_order_id'=>'ref:purchase-orders','work_date'=>'date','kind'=>'enum:Uang muka,Tagihan,Pelunasan,Nota kredit,Klaim refund,Refund diterima','amount'=>'positive'],
        'vendor-terms'=>['purchase_order_id'=>'ref:purchase-orders','name'=>'text','due_date'=>'date','amount'=>'positive'],
        'issues'=>['reference'=>'code','project_id'=>'ref:projects','product_id'=>'ref:products','work_date'=>'date','quantity'=>'positive'],
        'stages'=>['project_id'=>'ref:projects','name'=>'enum:'.self::STAGES,'target_date'=>'date','employee_id'=>'ref:employees'],
        'completions'=>['reference'=>'code','stage_id'=>'ref:stages','work_date'=>'date','evidence'=>'text'],
        'tool-movements'=>['reference'=>'code','asset_id'=>'ref:assets','project_id'=>'ref:projects','employee_id'=>'ref:employees','work_date'=>'date','kind'=>'enum:Pinjam,Kembali','location'=>'text'],
        'contract-terms'=>['project_id'=>'ref:projects','name'=>'text','trigger_stage'=>'enum:Kontrak,'.self::STAGES,'percent'=>'percent','due_date'=>'date'],
        'customer-ledger'=>['reference'=>'code','term_id'=>'ref:contract-terms','work_date'=>'date','kind'=>'enum:Faktur,Pembayaran,Refund keluar','amount'=>'positive'],
        'assignments'=>['reference'=>'code','project_id'=>'ref:projects','employee_id'=>'ref:employees','work_date'=>'date','advance'=>'money'],
        'expense-policies'=>['name'=>'text','mode'=>'enum:Aktual,Tunjangan tetap,Uang muka perjalanan','rate'=>'money','ceiling'=>'positive','proof_required'=>'bool'],
    ];
    public const EDITABLE=['offers','sites','bom-lines','stages','vendor-terms','expense-policies'];
}
