<?php

namespace App\Core\Authorization;

class Catalog
{
    // Sections and groups provide navigation. Leaf keys also identify server capabilities.
    public const GROUPS = [
        'Workspace' => [
            'Dashboard' => ['dashboard'=>'Ringkasan','personal'=>'Dashboard saya','activity'=>'Aktivitas saya'],
        ],
        'HRIS' => [
            'Karyawan'=>['employees'=>'Direktori karyawan','departments'=>'Departemen','positions'=>'Jabatan','contracts'=>'Kontrak kerja'],
            'Kehadiran'=>['attendance'=>'Riwayat presensi','shifts'=>'Jadwal & shift','holidays'=>'Cuti bersama & hari libur','corrections'=>'Koreksi presensi'],
            'Cuti & izin'=>['leave'=>'Pengajuan cuti','leave-types'=>'Jenis cuti','permit-categories'=>'Kategori izin','balances'=>'Saldo cuti'],
            'Penggajian'=>['pay-periods'=>'Periode gaji','salary-components'=>'Komponen gaji','payroll'=>'Pemrosesan & slip gaji','payslip-locks'=>'Kunci slip gaji'],
            'Pengembangan'=>['recruitment'=>'Rekrutmen','performance'=>'Evaluasi & KPI'],
        ],
        'ERP' => [
            'Persediaan'=>['products'=>'Daftar produk','categories'=>'Kategori produk','stock'=>'Saldo stok','adjustments'=>'Penyesuaian stok'],
            'Gudang'=>['warehouses'=>'Daftar gudang','transfers'=>'Transfer gudang','counts'=>'Stock opname'],
            'Pembelian'=>['purchase-requests'=>'Permintaan pembelian','purchase-orders'=>'Pesanan pembelian','suppliers'=>'Pemasok'],
            'Penjualan'=>['sales-orders'=>'Pesanan penjualan','customers'=>'Pelanggan'],
            'Aset & keuangan'=>['assets'=>'Register aset','journal'=>'Jurnal akuntansi'],
        ],
        'Sistem' => [
            'Akses pengguna'=>['users'=>'User Management','roles'=>'Role Management','permissions'=>'Permission Management','menus'=>'Menu Management'],
            'Persetujuan'=>['inbox'=>'Tugas & riwayat approval','workflows'=>'Approval Workflow'],
            'Konfigurasi'=>['company'=>'Pengaturan perusahaan','settings'=>'Pengaturan umum','audit'=>'Audit Log'],
        ],
    ];

    // Earlier migrations create these actions for every legacy menu. Newer menus register only the actions they use.
    public const ACTIONS = ['view','create','edit','delete','approve','reject','export','print'];
    public const ALL_ACTIONS = ['view','create','edit','delete','approve','reject','revise','pay','export','print'];
    public const CONTROL = ['users','roles','permissions','menus','workflows','company','settings','audit'];
    public const REQUESTS = ['leave','corrections','purchase-requests'];
    // Request types handled by the approval engine. Reimbursements have their own module and rule-based routing.
    public const APPROVALS = ['leave','corrections','purchase-requests','reimbursements','payslip-locks'];
}

