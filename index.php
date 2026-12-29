<?php
declare(strict_types=1);

/**
 * ============================================================================
 * SISTEM INFORMASI KOPERASI DESA MERAH PUTIH (KDMP)
 * File: index.php
 * Fungsi: Tampilan UI responsif, navigasi modul, pembacaan data (Read),
 *         serta eksekusi laporan analitik DQL.
 *         Seluruh aksi Tambah/Edit/Hapus (POST) diproses di file proses.php.
 * ============================================================================
 */

require_once 'koneksi.php';

/**
 * Escape teks untuk mencegah XSS pada output HTML.
 */
function e(mixed $value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

/**
 * Membuat kode master berurutan berbasis MAX(primary_key) + 1
 * agar tidak bentrok dengan UNIQUE KEY meskipun ada data yang dihapus.
 */
function nextMasterCode(PDO $pdo, string $table, string $pkColumn, string $prefix, int $padLength = 3): string
{
    $nextId = (int)$pdo->query("SELECT COALESCE(MAX(`{$pkColumn}`), 0) + 1 FROM `{$table}`")->fetchColumn();
    return $prefix . '-' . str_pad((string)$nextId, $padLength, '0', STR_PAD_LEFT);
}

/* ============================================================================
 * 1. INISIALISASI TAB AKTIF, FLASH MESSAGE, & KODE OTOMATIS
 * ============================================================================ */

$allowedTabs = ['dashboard', 'anggota', 'simpanan', 'pinjaman', 'sembako', 'pengurus'];
$tab = $_GET['tab'] ?? 'dashboard';
if (!in_array($tab, $allowedTabs, true)) {
    $tab = 'dashboard';
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$nextNomorAnggota = nextMasterCode($pdo, 'anggota_desa', 'id_anggota', 'KDMP', 3);
$nextKodeProduk   = nextMasterCode($pdo, 'unit_usaha_sembako', 'id_produk', 'SMB', 3);
$nextNipPengurus  = nextMasterCode($pdo, 'pengurus', 'id_pengurus', 'PGR', 2);

/* ============================================================================
 * 2. PENGAMBILAN DATA MASTER & TRANSAKSI
 * ============================================================================ */

$anggotaList = $pdo->query("
    SELECT a.*,
        COALESCE((SELECT SUM(CASE WHEN jenis_mutasi='setor' THEN nominal ELSE -nominal END)
                  FROM transaksi_simpanan WHERE id_anggota = a.id_anggota AND id_jenis_simpanan IN (1,2)), 0) AS saldo_pokok_wajib,
        COALESCE((SELECT SUM(CASE WHEN jenis_mutasi='setor' THEN nominal ELSE -nominal END)
                  FROM transaksi_simpanan WHERE id_anggota = a.id_anggota AND id_jenis_simpanan = 3), 0) AS saldo_sukarela
    FROM anggota_desa a
    ORDER BY a.id_anggota ASC
")->fetchAll();

$pengurusList    = $pdo->query("SELECT * FROM pengurus ORDER BY id_pengurus ASC")->fetchAll();
$activeOfficers  = array_values(array_filter($pengurusList, fn($p) => (int)$p['status_aktif'] === 1));
$ketuaList       = array_values(array_filter($activeOfficers, fn($p) => $p['jabatan'] === 'Ketua'));
$financeOfficers = array_values(array_filter($activeOfficers, fn($p) => in_array($p['jabatan'], ['Bendahara', 'Admin Simpan Pinjam'], true)));
$cashierList     = array_values(array_filter($activeOfficers, fn($p) => $p['jabatan'] === 'Kasir Sembako'));

$jenisSimpananList = $pdo->query("SELECT * FROM jenis_simpanan ORDER BY id_jenis_simpanan ASC")->fetchAll();

$transaksiSimpananList = $pdo->query("
    SELECT ts.*, a.nomor_anggota, a.nama_lengkap, js.nama_simpanan, js.kode_jenis, p.nama_pengurus
    FROM transaksi_simpanan ts
    JOIN anggota_desa a ON ts.id_anggota = a.id_anggota
    JOIN jenis_simpanan js ON ts.id_jenis_simpanan = js.id_jenis_simpanan
    JOIN pengurus p ON ts.id_pengurus = p.id_pengurus
    ORDER BY ts.tanggal_transaksi DESC
")->fetchAll();

$pinjamanList = $pdo->query("
    SELECT pp.*, a.nomor_anggota, a.nama_lengkap, p.nama_pengurus AS verifikator
    FROM pengajuan_pinjaman pp
    JOIN anggota_desa a ON pp.id_anggota = a.id_anggota
    LEFT JOIN pengurus p ON pp.id_pengurus_verifikator = p.id_pengurus
    ORDER BY pp.id_pinjaman DESC
")->fetchAll();

$angsuranList = $pdo->query("
    SELECT ang.*, pp.nomor_pinjaman, a.nama_lengkap, p.nama_pengurus
    FROM angsuran ang
    JOIN pengajuan_pinjaman pp ON ang.id_pinjaman = pp.id_pinjaman
    JOIN anggota_desa a ON pp.id_anggota = a.id_anggota
    JOIN pengurus p ON ang.id_pengurus = p.id_pengurus
    ORDER BY ang.tanggal_bayar DESC
")->fetchAll();

$produkList = $pdo->query("SELECT * FROM unit_usaha_sembako ORDER BY id_produk ASC")->fetchAll();

$transaksiSembakoList = $pdo->query("
    SELECT ts.*, a.nama_lengkap, a.nomor_anggota, p.nama_pengurus, item.item_dibeli
    FROM transaksi_sembako ts
    JOIN anggota_desa a ON ts.id_anggota = a.id_anggota
    JOIN pengurus p ON ts.id_pengurus = p.id_pengurus
    LEFT JOIN (
        SELECT d.id_transaksi_sembako,
               GROUP_CONCAT(CONCAT(u.nama_barang, ' (', d.qty, ' ', u.satuan, ')') SEPARATOR ', ') AS item_dibeli
        FROM detail_transaksi_sembako d
        JOIN unit_usaha_sembako u ON u.id_produk = d.id_produk
        GROUP BY d.id_transaksi_sembako
    ) item ON item.id_transaksi_sembako = ts.id_transaksi_sembako
    ORDER BY ts.tanggal_belanja DESC
")->fetchAll();

/* ============================================================================
 * 3. STATISTIK DASHBOARD & QUERY ANALITIK DQL
 * ============================================================================ */

$rataRataPinjaman = (float)$pdo->query("SELECT COALESCE(AVG(jumlah_pinjaman), 0) FROM pengajuan_pinjaman WHERE status_pinjaman = 'aktif'")->fetchColumn();

$dqlPinjamanDiatasRata = $pdo->query("
    SELECT a.nomor_anggota, a.nama_lengkap, a.dusun, a.rw, pp.nomor_pinjaman, pp.jumlah_pinjaman, pp.sisa_tagihan, pp.keperluan
    FROM anggota_desa a
    JOIN pengajuan_pinjaman pp ON a.id_anggota = pp.id_anggota
    WHERE pp.status_pinjaman = 'aktif'
      AND pp.jumlah_pinjaman > (
          SELECT AVG(jumlah_pinjaman)
          FROM pengajuan_pinjaman
          WHERE status_pinjaman = 'aktif'
      )
    ORDER BY pp.jumlah_pinjaman DESC
")->fetchAll();

$minSaldoFilter = isset($_GET['min_saldo']) && is_numeric($_GET['min_saldo'])
    ? max(0, (float)$_GET['min_saldo'])
    : 500000;

$dqlFilterStartedAt = microtime(true);
$dqlFilterError = null;
$dqlRekapWilayah = [];
try {
    $stmtDql2 = $pdo->prepare("
        SELECT a.dusun, a.rw, a.rt,
               COUNT(DISTINCT a.id_anggota) AS jumlah_anggota,
               SUM(CASE WHEN ts.jenis_mutasi = 'setor' THEN ts.nominal ELSE -ts.nominal END) AS total_simpanan_wilayah
        FROM anggota_desa a
        JOIN transaksi_simpanan ts ON a.id_anggota = ts.id_anggota
        GROUP BY a.dusun, a.rw, a.rt
        HAVING total_simpanan_wilayah >= ?
        ORDER BY total_simpanan_wilayah DESC
    ");
    $stmtDql2->execute([$minSaldoFilter]);
    $dqlRekapWilayah = $stmtDql2->fetchAll();
} catch (PDOException $e) {
    error_log('DQL rekap wilayah gagal: ' . $e->getMessage());
    $dqlFilterError = 'Query rekap wilayah gagal dijalankan. Periksa struktur tabel dan log server.';
}
$dqlFilterDurationMs = round((microtime(true) - $dqlFilterStartedAt) * 1000, 2);

$dqlProdukTerjual = $pdo->query("
    SELECT u.id_produk, u.kode_barang, u.nama_barang, u.stok,
           COALESCE(SUM(d.qty), 0) AS total_terjual,
           COALESCE(SUM(d.subtotal), 0) AS omzet_produk
    FROM detail_transaksi_sembako d
    RIGHT JOIN unit_usaha_sembako u ON u.id_produk = d.id_produk
    GROUP BY u.id_produk, u.kode_barang, u.nama_barang, u.stok
    ORDER BY total_terjual DESC, u.nama_barang
")->fetchAll();

$dqlProdukDiatasHargaRata = $pdo->query("
    SELECT id_produk, kode_barang, nama_barang, harga_anggota
    FROM unit_usaha_sembako
    WHERE harga_anggota > (SELECT AVG(harga_anggota) FROM unit_usaha_sembako)
    ORDER BY harga_anggota DESC
")->fetchAll();

$dqlAnggotaPinjamanAktif = $pdo->query("
    SELECT id_anggota, nomor_anggota, nama_lengkap, dusun
    FROM anggota_desa
    WHERE id_anggota IN (SELECT id_anggota FROM pengajuan_pinjaman WHERE status_pinjaman = 'aktif')
    ORDER BY nama_lengkap
")->fetchAll();

$dqlProdukPernahTerjual = $pdo->query("
    SELECT id_produk, kode_barang, nama_barang, stok
    FROM unit_usaha_sembako
    WHERE id_produk IN (SELECT DISTINCT id_produk FROM detail_transaksi_sembako)
    ORDER BY nama_barang
")->fetchAll();

$totalAnggotaAktif  = (int)$pdo->query("SELECT COUNT(*) FROM anggota_desa WHERE status_anggota = 'aktif'")->fetchColumn();
$totalDanaSimpanan  = (float)$pdo->query("SELECT COALESCE(SUM(CASE WHEN jenis_mutasi='setor' THEN nominal ELSE -nominal END), 0) FROM transaksi_simpanan")->fetchColumn();
$totalPinjamanAktif = (float)$pdo->query("SELECT COALESCE(SUM(sisa_tagihan), 0) FROM pengajuan_pinjaman WHERE status_pinjaman = 'aktif'")->fetchColumn();
$totalOmzetSembako  = (float)$pdo->query("SELECT COALESCE(SUM(total_belanja), 0) FROM transaksi_sembako")->fetchColumn();
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Koperasi Desa Merah Putih (KDMP)</title>

    <!-- Tailwind CSS, Font Awesome, & DataTables -->
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <link rel="stylesheet" href="https://cdn.datatables.net/1.13.7/css/jquery.dataTables.min.css">

    <style>
        :root { color-scheme: light; }
        body {
            background: #f4f6fb;
            font-family: Inter, ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
        }
        .bg-merah-putih {
            background: linear-gradient(125deg, #7f1d1d 0%, #b91c1c 52%, #dc2626 100%);
        }
        .page-shell { max-width: 1440px; }
        .panel {
            background: #fff;
            border: 1px solid #e8edf4;
            border-radius: 1.1rem;
            box-shadow: 0 8px 28px rgba(15, 23, 42, .045);
        }
        .metric-card {
            position: relative;
            overflow: hidden;
            transition: transform .18s ease, box-shadow .18s ease;
        }
        .metric-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 14px 32px rgba(15, 23, 42, .09);
        }
        .metric-card:after {
            content: "";
            position: absolute;
            width: 90px;
            height: 90px;
            right: -28px;
            bottom: -38px;
            border-radius: 999px;
            background: currentColor;
            opacity: .045;
        }
        nav a { transition: background .18s ease, color .18s ease, transform .18s ease; }
        nav a:hover { transform: translateY(-1px); }
        input, select, textarea { transition: border-color .15s ease, box-shadow .15s ease; }
        input:focus, select:focus, textarea:focus {
            outline: none;
            border-color: #dc2626 !important;
            box-shadow: 0 0 0 3px rgba(220, 38, 38, .12);
        }
        button { transition: transform .15s ease, filter .15s ease; }
        button:hover { filter: brightness(.97); }
        button:active { transform: scale(.98); }

        /* Styling & Responsivitas DataTables: pisahkan kontrol dari area scroll horizontal */
        .dataTables_wrapper { color: #475569; font-size: .82rem; }
        .dt-top {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: .75rem;
            margin-bottom: .9rem;
        }
        .dt-bottom {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: .75rem;
            margin-top: .9rem;
        }
        .dt-table {
            width: 100%;
            overflow-x: auto;
            -webkit-overflow-scrolling: touch;
            border: 1px solid #f1f5f9;
            border-radius: .85rem;
        }
        .dataTables_wrapper .dataTables_length,
        .dataTables_wrapper .dataTables_filter,
        .dataTables_wrapper .dataTables_info,
        .dataTables_wrapper .dataTables_paginate {
            float: none !important;
            text-align: left !important;
            padding-top: 0 !important;
            margin: 0 !important;
        }
        .dataTables_wrapper .dataTables_filter label {
            display: flex;
            align-items: center;
            gap: .5rem;
            font-weight: 500;
        }
        .dataTables_wrapper .dataTables_filter input,
        .dataTables_wrapper .dataTables_length select {
            border: 1px solid #dbe2ea;
            border-radius: .65rem;
            padding: .45rem .7rem;
            background: #fff;
            margin-left: 0 !important;
        }
        .dataTables_wrapper .dataTables_paginate .paginate_button {
            border-radius: .55rem !important;
            padding: .35rem .65rem !important;
        }
        table.dataTable {
            border-collapse: separate !important;
            border-spacing: 0;
            width: 100% !important;
            margin: 0 !important;
        }
        table.dataTable thead th {
            background: #fff7f7;
            color: #991b1b;
            border-bottom: 1px solid #fee2e2 !important;
            font-size: .72rem;
            text-transform: uppercase;
            letter-spacing: .045em;
            white-space: nowrap;
        }
        table.dataTable tbody tr:hover { background: #fffafa !important; }

        /* Penyesuaian layar sempit (HP) */
        @media (max-width: 640px) {
            .dt-top, .dt-bottom { flex-direction: column; align-items: stretch; }
            .dataTables_wrapper .dataTables_filter label { width: 100%; }
            .dataTables_wrapper .dataTables_filter input { width: 100%; flex: 1; }
            .dataTables_wrapper .dataTables_paginate {
                display: flex;
                flex-wrap: wrap;
                justify-content: center;
                gap: .25rem;
            }
        }

        .nav-scroll::-webkit-scrollbar { height: 4px; }
        .nav-scroll::-webkit-scrollbar-thumb { background: #e2e8f0; border-radius: 999px; }

        .toast { animation: toast-in .22s ease-out; }
        @keyframes toast-in {
            from { opacity: 0; transform: translateY(-10px); }
            to { opacity: 1; transform: translateY(0); }
        }
        @media (prefers-reduced-motion: reduce) {
            *, *:before, *:after { animation-duration: .01ms !important; transition-duration: .01ms !important; }
        }
    </style>
</head>
<body class="text-slate-800 antialiased">

<!-- HEADER BRANDING (Non-sticky agar ruang layar HP tetap lega) -->
<header class="bg-merah-putih text-white shadow-md">
    <div class="page-shell mx-auto px-4 py-3.5 sm:py-4 flex items-center justify-between gap-3">
        <div class="flex items-center gap-3 min-w-0">
            <div class="w-10 h-10 sm:w-12 sm:h-12 shrink-0 rounded-full bg-white flex flex-col overflow-hidden border-2 border-amber-300 shadow">
                <div class="h-1/2 bg-red-600"></div>
                <div class="h-1/2 bg-white"></div>
            </div>
            <div class="min-w-0">
                <h1 class="text-base sm:text-xl md:text-2xl font-extrabold tracking-wide truncate">KOPERASI DESA MERAH PUTIH</h1>
                <p class="text-[11px] sm:text-xs text-red-100 truncate">Sistem Informasi Simpanan, Pinjaman &amp; Unit Usaha Sembako Desa</p>
            </div>
        </div>
        <div class="hidden md:flex items-center gap-2 text-xs bg-red-900/50 px-3 py-2 rounded-lg border border-red-400/30 shrink-0">
            <i class="fa-solid fa-shield-halved text-amber-300"></i>
            <span>Mandiri • Gotong Royong • Sejahtera</span>
        </div>
    </div>
</header>

<!-- NAVIGASI TAB (Sticky hanya pada navbar) -->
<nav class="bg-white text-slate-700 shadow-sm sticky top-0 z-40 border-b border-slate-200/80">
    <div class="page-shell mx-auto px-3 sm:px-4 flex overflow-x-auto nav-scroll space-x-1 py-2 text-xs sm:text-sm font-semibold">
        <?php
        $menus = [
            'dashboard' => ['icon' => 'fa-chart-pie', 'label' => 'Dashboard & DQL'],
            'anggota'   => ['icon' => 'fa-users', 'label' => 'Anggota Desa'],
            'simpanan'  => ['icon' => 'fa-piggy-bank', 'label' => 'Simpanan'],
            'pinjaman'  => ['icon' => 'fa-hand-holding-dollar', 'label' => 'Pinjaman & Angsuran'],
            'sembako'   => ['icon' => 'fa-store', 'label' => 'Unit Sembako'],
            'pengurus'  => ['icon' => 'fa-user-tie', 'label' => 'Data Pengurus'],
        ];
        foreach ($menus as $key => $m):
            $active = ($tab === $key) ? 'bg-red-600 text-white shadow-sm' : 'hover:bg-red-50 hover:text-red-700 text-slate-600';
        ?>
            <a href="?tab=<?= $key ?>" class="px-3.5 py-2 rounded-lg whitespace-nowrap transition flex items-center gap-2 <?= $active ?>">
                <i class="fa-solid <?= $m['icon'] ?>"></i> <?= $m['label'] ?>
            </a>
        <?php endforeach; ?>
    </div>
</nav>

<main class="page-shell mx-auto px-3 sm:px-4 py-5 sm:py-7">

    <!-- FLASH NOTIFICATION SERVER -->
    <?php if ($flash): ?>
        <?php
        $bgFlash = $flash['tipe'] === 'success' ? 'bg-emerald-50 border-emerald-400 text-emerald-800' :
                  ($flash['tipe'] === 'warning' ? 'bg-amber-50 border-amber-400 text-amber-800' : 'bg-red-50 border-red-400 text-red-800');
        ?>
        <div id="serverFlash" role="status" aria-live="polite" class="mb-5 p-4 rounded-xl border shadow-sm flex items-center justify-between gap-4 <?= $bgFlash ?>">
            <div class="flex items-center gap-3 min-w-0">
                <i class="fa-solid <?= $flash['tipe'] === 'success' ? 'fa-circle-check' : ($flash['tipe'] === 'warning' ? 'fa-triangle-exclamation' : 'fa-circle-xmark') ?> text-xl shrink-0"></i>
                <div class="min-w-0">
                    <p class="font-bold text-sm"><?= $flash['tipe'] === 'success' ? 'Berhasil' : ($flash['tipe'] === 'warning' ? 'Perhatian' : 'Gagal') ?></p>
                    <p class="text-sm break-words"><?= e($flash['pesan']) ?></p>
                </div>
            </div>
            <button type="button" onclick="this.parentElement.remove()" aria-label="Tutup notifikasi" class="text-sm font-bold opacity-60 hover:opacity-100 px-2 py-1">✕</button>
        </div>
    <?php endif; ?>


    <!-- ====================================================================
         TAB 1: DASHBOARD & ANALITIK DQL KHUSUS
         ==================================================================== -->
    <?php if ($tab === 'dashboard'): ?>
        <section class="panel p-4 sm:p-5 mb-6 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
            <div>
                <p class="text-xs font-bold uppercase tracking-widest text-red-600">Ringkasan Sistem</p>
                <h2 class="text-xl sm:text-2xl font-extrabold text-slate-900 mt-1">Dashboard Koperasi</h2>
                <p class="text-xs sm:text-sm text-slate-500 mt-1">Pantau anggota, simpanan, pinjaman, dan aktivitas unit usaha dalam satu tempat.</p>
            </div>
            <div class="inline-flex items-center self-start sm:self-auto gap-2 text-xs font-semibold text-emerald-700 bg-emerald-50 border border-emerald-100 rounded-full px-3.5 py-2">
                <span class="w-2 h-2 rounded-full bg-emerald-500"></span> Database terhubung
            </div>
        </section>

        <!-- KARTU METRIK UTAMA -->
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 sm:gap-5 mb-6 sm:mb-8">
            <div class="metric-card bg-white p-5 rounded-2xl shadow-sm border border-slate-100 border-t-4 border-red-600">
                <p class="text-xs font-bold uppercase text-slate-400">Anggota Desa Aktif</p>
                <div class="flex items-center justify-between mt-2 gap-2">
                    <h2 class="text-2xl sm:text-3xl font-extrabold text-slate-800"><?= $totalAnggotaAktif ?> <span class="text-sm font-normal text-slate-500">Warga</span></h2>
                    <span class="p-3 bg-red-100 text-red-600 rounded-xl shrink-0"><i class="fa-solid fa-users text-xl"></i></span>
                </div>
            </div>
            <div class="metric-card bg-white p-5 rounded-2xl shadow-sm border border-slate-100 border-t-4 border-emerald-600">
                <p class="text-xs font-bold uppercase text-slate-400">Total Saldo Simpanan</p>
                <div class="flex items-center justify-between mt-2 gap-2">
                    <h2 class="text-xl sm:text-2xl font-extrabold text-emerald-700 break-words"><?= rupiah($totalDanaSimpanan) ?></h2>
                    <span class="p-3 bg-emerald-100 text-emerald-600 rounded-xl shrink-0"><i class="fa-solid fa-vault text-xl"></i></span>
                </div>
            </div>
            <div class="metric-card bg-white p-5 rounded-2xl shadow-sm border border-slate-100 border-t-4 border-amber-500">
                <p class="text-xs font-bold uppercase text-slate-400">Sisa Piutang Pinjaman</p>
                <div class="flex items-center justify-between mt-2 gap-2">
                    <h2 class="text-xl sm:text-2xl font-extrabold text-amber-700 break-words"><?= rupiah($totalPinjamanAktif) ?></h2>
                    <span class="p-3 bg-amber-100 text-amber-600 rounded-xl shrink-0"><i class="fa-solid fa-hand-holding-dollar text-xl"></i></span>
                </div>
            </div>
            <div class="metric-card bg-white p-5 rounded-2xl shadow-sm border border-slate-100 border-t-4 border-rose-600">
                <p class="text-xs font-bold uppercase text-slate-400">Omzet Unit Sembako</p>
                <div class="flex items-center justify-between mt-2 gap-2">
                    <h2 class="text-xl sm:text-2xl font-extrabold text-rose-700 break-words"><?= rupiah($totalOmzetSembako) ?></h2>
                    <span class="p-3 bg-rose-100 text-rose-600 rounded-xl shrink-0"><i class="fa-solid fa-basket-shopping text-xl"></i></span>
                </div>
            </div>
        </div>

        <!-- ATURAN BISNIS -->
        <div class="bg-white rounded-2xl shadow-sm border border-red-100 p-5 sm:p-6 mb-6">
            <h3 class="text-base sm:text-lg font-bold text-red-700 mb-3 flex items-center gap-2">
                <i class="fa-solid fa-scale-balanced"></i> Aturan Bisnis Koperasi Desa Merah Putih (Terintegrasi Sistem)
            </h3>
            <div class="grid grid-cols-1 md:grid-cols-3 gap-4 text-sm">
                <div class="p-4 bg-red-50/70 rounded-xl border border-red-100">
                    <span class="font-bold text-red-800 block mb-1">1. Keanggotaan Wajib</span>
                    Warga desa wajib terdaftar sebagai anggota berstatus <b>Aktif</b> untuk dapat mengakses layanan simpan pinjam maupun belanja di unit sembako.
                </div>
                <div class="p-4 bg-red-50/70 rounded-xl border border-red-100">
                    <span class="font-bold text-red-800 block mb-1">2. Angsuran Bertahap</span>
                    Satu pengajuan pinjaman dicicil melalui beberapa transaksi angsuran yang secara otomatis memangkas sisa tagihan hingga lunas.
                </div>
                <div class="p-4 bg-red-50/70 rounded-xl border border-red-100">
                    <span class="font-bold text-red-800 block mb-1">3. Plafon &amp; Bunga Berbasis Simpanan</span>
                    Batas maksimal pinjaman adalah <b>3x Saldo Simpanan Pokok + Wajib</b>, dengan suku bunga menurun semakin besar saldo simpanannya.
                </div>
            </div>
        </div>

        <!-- STATUS EKSEKUSI QUERY DQL -->
        <div class="panel px-4 sm:px-5 py-4 mb-6 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
            <div class="flex items-center gap-3">
                <span class="w-10 h-10 shrink-0 rounded-xl bg-blue-50 text-blue-700 grid place-items-center">
                    <i class="fa-solid fa-database"></i>
                </span>
                <div>
                    <p class="font-bold text-sm sm:text-base text-slate-800">Status Eksekusi Query DQL</p>
                    <p class="text-xs text-slate-500">Laporan analitik basis data dieksekusi langsung saat dashboard dimuat.</p>
                </div>
            </div>
            <div class="flex flex-wrap gap-2 text-xs">
                <?php if ($dqlFilterError): ?>
                    <span class="rounded-full bg-red-50 text-red-700 px-3 py-1.5 font-bold">
                        <i class="fa-solid fa-circle-xmark mr-1"></i> Query gagal
                    </span>
                <?php else: ?>
                    <span class="rounded-full bg-emerald-50 text-emerald-700 px-3 py-1.5 font-bold">
                        <i class="fa-solid fa-check mr-1"></i> Query berhasil
                    </span>
                <?php endif; ?>
                <span class="rounded-full bg-slate-100 text-slate-600 px-3 py-1.5">Filter wilayah: <?= count($dqlRekapWilayah) ?> baris</span>
                <span class="rounded-full bg-slate-100 text-slate-600 px-3 py-1.5"><?= number_format($dqlFilterDurationMs, 2, ',', '.') ?> ms</span>
            </div>
        </div>

        <!-- DQL WAJIB 1 & 2 -->
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
            <div class="bg-white rounded-2xl shadow-sm border border-slate-200 p-4 sm:p-6">
                <div class="mb-4">
                    <span class="text-xs font-bold uppercase tracking-wider px-2.5 py-1 rounded bg-red-100 text-red-700">DQL Wajib #1 • Subquery AVG</span>
                    <h3 class="text-base sm:text-lg font-bold text-slate-800 mt-2">Anggota dengan Pinjaman Aktif di Atas Rata-Rata</h3>
                    <p class="text-xs text-slate-500 mt-1">Rata-rata pinjaman aktif saat ini: <strong class="text-red-600"><?= rupiah($rataRataPinjaman) ?></strong></p>
                </div>
                <table class="w-full text-sm text-left datatable">
                    <thead>
                        <tr>
                            <th class="p-3">No. Anggota</th>
                            <th class="p-3">Nama Anggota</th>
                            <th class="p-3">Wilayah</th>
                            <th class="p-3">Pinjaman</th>
                            <th class="p-3">Sisa Tagihan</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        <?php foreach ($dqlPinjamanDiatasRata as $row): ?>
                        <tr>
                            <td class="p-3 font-semibold text-red-700 whitespace-nowrap"><?= e($row['nomor_anggota']) ?></td>
                            <td class="p-3 font-medium"><?= e($row['nama_lengkap']) ?></td>
                            <td class="p-3 text-xs whitespace-nowrap"><?= e($row['dusun'] . ' / ' . $row['rw']) ?></td>
                            <td class="p-3 font-bold text-slate-800 whitespace-nowrap"><?= rupiah($row['jumlah_pinjaman']) ?></td>
                            <td class="p-3 text-amber-700 font-semibold whitespace-nowrap"><?= rupiah($row['sisa_tagihan']) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <div class="bg-white rounded-2xl shadow-sm border border-slate-200 p-4 sm:p-6">
                <div class="flex flex-col sm:flex-row sm:items-end justify-between gap-3 mb-4">
                    <div>
                        <span class="text-xs font-bold uppercase tracking-wider px-2.5 py-1 rounded bg-red-100 text-red-700">DQL Wajib #2 • GROUP BY &amp; HAVING</span>
                        <h3 class="text-base sm:text-lg font-bold text-slate-800 mt-2">Rekap Simpanan per Dusun / RW / RT</h3>
                    </div>
                    <form method="GET" class="flex flex-wrap items-center gap-2 text-xs">
                        <input type="hidden" name="tab" value="dashboard">
                        <label class="text-slate-500 font-medium">HAVING ≥</label>
                        <input type="number" name="min_saldo" value="<?= e($minSaldoFilter) ?>" min="0" step="50000" class="w-28 border rounded-lg px-2.5 py-1.5">
                        <button type="submit" class="bg-red-600 text-white px-3 py-1.5 rounded-lg font-semibold hover:bg-red-700">
                            <i class="fa-solid fa-play mr-1"></i> Jalankan
                        </button>
                    </form>
                </div>
                <table class="w-full text-sm text-left datatable">
                    <thead>
                        <tr>
                            <th class="p-3">Dusun</th>
                            <th class="p-3">RW</th>
                            <th class="p-3">RT</th>
                            <th class="p-3">Penabung</th>
                            <th class="p-3">Total Simpanan</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        <?php foreach ($dqlRekapWilayah as $wil): ?>
                        <tr>
                            <td class="p-3 font-semibold"><?= e($wil['dusun']) ?></td>
                            <td class="p-3 whitespace-nowrap"><?= e($wil['rw']) ?></td>
                            <td class="p-3 whitespace-nowrap"><?= e($wil['rt']) ?></td>
                            <td class="p-3 whitespace-nowrap"><?= (int)$wil['jumlah_anggota'] ?> Orang</td>
                            <td class="p-3 font-bold text-emerald-700 whitespace-nowrap"><?= rupiah($wil['total_simpanan_wilayah']) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- DQL TAMBAHAN (RIGHT JOIN & SUBQUERIES) -->
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-6 mt-6">
            <section class="panel p-4 sm:p-5">
                <div class="flex items-center justify-between gap-2 mb-3">
                    <h3 class="font-bold text-sm sm:text-base text-slate-800">DQL: RIGHT JOIN — Produk &amp; Penjualan</h3>
                    <span class="text-xs bg-slate-100 rounded-full px-2.5 py-1 shrink-0"><?= count($dqlProdukTerjual) ?> baris</span>
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full text-xs">
                        <thead>
                            <tr class="text-slate-500 border-b">
                                <th class="text-left p-2">Produk</th>
                                <th class="text-right p-2">Terjual</th>
                                <th class="text-right p-2">Omzet</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($dqlProdukTerjual as $item): ?>
                            <tr class="border-t">
                                <td class="p-2"><?= e($item['nama_barang']) ?></td>
                                <td class="p-2 text-right whitespace-nowrap"><?= (int)$item['total_terjual'] ?></td>
                                <td class="p-2 text-right font-semibold whitespace-nowrap"><?= rupiah($item['omzet_produk']) ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>

            <section class="panel p-4 sm:p-5">
                <div class="flex items-center justify-between gap-2 mb-3">
                    <h3 class="font-bold text-sm sm:text-base text-slate-800">DQL: Single-Row Subquery — Harga &gt; Rata-Rata</h3>
                    <span class="text-xs bg-slate-100 rounded-full px-2.5 py-1 shrink-0"><?= count($dqlProdukDiatasHargaRata) ?> baris</span>
                </div>
                <div class="divide-y">
                    <?php foreach ($dqlProdukDiatasHargaRata as $item): ?>
                    <div class="flex justify-between gap-3 py-2 text-xs">
                        <span><?= e($item['nama_barang']) ?></span>
                        <strong class="whitespace-nowrap text-slate-800"><?= rupiah($item['harga_anggota']) ?></strong>
                    </div>
                    <?php endforeach; ?>
                </div>
            </section>

            <section class="panel p-4 sm:p-5">
                <div class="flex items-center justify-between gap-2 mb-3">
                    <h3 class="font-bold text-sm sm:text-base text-slate-800">DQL: Multiple-Row Subquery — Anggota Pinjaman Aktif</h3>
                    <span class="text-xs bg-slate-100 rounded-full px-2.5 py-1 shrink-0"><?= count($dqlAnggotaPinjamanAktif) ?> baris</span>
                </div>
                <div class="divide-y">
                    <?php foreach ($dqlAnggotaPinjamanAktif as $item): ?>
                    <div class="py-2 text-xs"><?= e($item['nomor_anggota'] . ' — ' . $item['nama_lengkap'] . ' (' . $item['dusun'] . ')') ?></div>
                    <?php endforeach; ?>
                </div>
            </section>

            <section class="panel p-4 sm:p-5">
                <div class="flex items-center justify-between gap-2 mb-3">
                    <h3 class="font-bold text-sm sm:text-base text-slate-800">DQL: Multiple-Row Subquery — Produk Pernah Terjual</h3>
                    <span class="text-xs bg-slate-100 rounded-full px-2.5 py-1 shrink-0"><?= count($dqlProdukPernahTerjual) ?> baris</span>
                </div>
                <div class="divide-y">
                    <?php foreach ($dqlProdukPernahTerjual as $item): ?>
                    <div class="py-2 text-xs"><?= e($item['kode_barang'] . ' — ' . $item['nama_barang']) ?></div>
                    <?php endforeach; ?>
                </div>
            </section>
        </div>
    <?php endif; ?>


    <!-- ====================================================================
         TAB 2: ANGGOTA DESA (Tambah, Edit Biodata, Toggle Status, Hapus)
         ==================================================================== -->
    <?php if ($tab === 'anggota'): ?>
        <div class="bg-white rounded-2xl shadow-sm border border-slate-200 p-4 sm:p-6">
            <div class="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4 mb-6">
                <div>
                    <h2 class="text-lg sm:text-xl font-bold text-slate-800">Daftar Anggota Koperasi Desa</h2>
                    <p class="text-xs text-slate-500">Kelola registrasi, pembaruan biodata, status keanggotaan, dan plafon pinjaman otomatis.</p>
                </div>
                <button type="button" onclick="openModal('modalTambahAnggota')" class="w-full sm:w-auto justify-center bg-red-600 hover:bg-red-700 text-white px-4 py-2.5 rounded-xl text-sm font-semibold shadow flex items-center gap-2">
                    <i class="fa-solid fa-user-plus"></i> Tambah Anggota Baru
                </button>
            </div>

            <table class="w-full text-sm text-left datatable">
                <thead>
                    <tr>
                        <th class="p-3">No. Anggota</th>
                        <th class="p-3">NIK</th>
                        <th class="p-3">Nama Lengkap</th>
                        <th class="p-3">L/P</th>
                        <th class="p-3">Alamat</th>
                        <th class="p-3">Pokok + Wajib</th>
                        <th class="p-3">Plafon (3x)</th>
                        <th class="p-3">Status</th>
                        <th class="p-3 text-center">Aksi</th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <?php foreach ($anggotaList as $a): ?>
                    <tr>
                        <td class="p-3 font-bold text-red-700 whitespace-nowrap"><?= e($a['nomor_anggota']) ?></td>
                        <td class="p-3 font-mono text-xs whitespace-nowrap"><?= e($a['nik']) ?></td>
                        <td class="p-3 font-semibold min-w-[150px]">
                            <?= e($a['nama_lengkap']) ?>
                            <br><span class="text-xs font-normal text-slate-400"><?= e($a['no_hp'] ?: '-') ?></span>
                        </td>
                        <td class="p-3"><?= e($a['jenis_kelamin']) ?></td>
                        <td class="p-3 whitespace-nowrap"><?= e("{$a['dusun']}, {$a['rw']}/{$a['rt']}") ?></td>
                        <td class="p-3 font-semibold text-emerald-700 whitespace-nowrap"><?= rupiah($a['saldo_pokok_wajib']) ?></td>
                        <td class="p-3 font-semibold text-blue-700 whitespace-nowrap"><?= rupiah($a['saldo_pokok_wajib'] * 3) ?></td>
                        <td class="p-3">
                            <span class="px-2.5 py-1 rounded-full text-xs font-bold <?= $a['status_anggota'] === 'aktif' ? 'bg-emerald-100 text-emerald-700' : 'bg-slate-200 text-slate-600' ?>">
                                <?= strtoupper(e($a['status_anggota'])) ?>
                            </span>
                        </td>
                        <td class="p-3 text-center whitespace-nowrap">
                            <div class="inline-flex items-center gap-1">
                                <button type="button"
                                    title="Edit Biodata Anggota"
                                    onclick="openEditAnggota(this)"
                                    data-id="<?= (int)$a['id_anggota'] ?>"
                                    data-nomor="<?= e($a['nomor_anggota']) ?>"
                                    data-nik="<?= e($a['nik']) ?>"
                                    data-nama="<?= e($a['nama_lengkap']) ?>"
                                    data-jk="<?= e($a['jenis_kelamin']) ?>"
                                    data-nohp="<?= e($a['no_hp']) ?>"
                                    data-dusun="<?= e($a['dusun']) ?>"
                                    data-rw="<?= e($a['rw']) ?>"
                                    data-rt="<?= e($a['rt']) ?>"
                                    data-tgl="<?= e($a['tanggal_daftar']) ?>"
                                    data-status="<?= e($a['status_anggota']) ?>"
                                    class="px-2.5 py-1.5 bg-blue-100 text-blue-700 hover:bg-blue-200 rounded-lg text-xs font-semibold">
                                    <i class="fa-solid fa-pen-to-square"></i> Edit
                                </button>
                                <form action="proses.php" method="POST" class="inline">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="aksi" value="toggle_status_anggota">
                                    <input type="hidden" name="id" value="<?= (int)$a['id_anggota'] ?>">
                                    <button type="submit" title="Ubah Status Aktif/Nonaktif" class="px-2.5 py-1.5 bg-amber-100 text-amber-700 hover:bg-amber-200 rounded-lg text-xs font-semibold">
                                        Status
                                    </button>
                                </form>
                                <form action="proses.php" method="POST" class="inline" data-confirm="Hapus anggota <?= e($a['nama_lengkap']) ?> secara permanen? Penghapusan hanya berhasil jika belum memiliki riwayat transaksi.">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="aksi" value="hapus_anggota">
                                    <input type="hidden" name="id" value="<?= (int)$a['id_anggota'] ?>">
                                    <button type="submit" title="Hapus Anggota" class="px-2.5 py-1.5 bg-red-100 text-red-700 hover:bg-red-200 rounded-lg text-xs font-semibold">
                                        <i class="fa-solid fa-trash"></i>
                                    </button>
                                </form>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <!-- MODAL TAMBAH ANGGOTA -->
        <div id="modalTambahAnggota" class="modal-backdrop hidden fixed inset-0 bg-slate-900/60 backdrop-blur-[2px] z-50 flex items-center justify-center p-3 sm:p-4 overflow-y-auto">
            <div class="bg-white rounded-2xl max-w-lg w-full max-h-[90vh] flex flex-col shadow-2xl overflow-hidden my-auto">
                <div class="flex justify-between items-center border-b px-5 py-4 shrink-0">
                    <h3 class="text-base sm:text-lg font-bold text-red-700">Registrasi Anggota Desa Baru</h3>
                    <button type="button" onclick="closeModal('modalTambahAnggota')" class="text-slate-400 hover:text-slate-700 px-2 py-1">✕</button>
                </div>
                <form action="proses.php" method="POST" class="flex flex-col overflow-hidden">
                    <div class="p-5 space-y-3.5 text-sm overflow-y-auto">
                        <?= csrfField() ?>
                        <input type="hidden" name="aksi" value="tambah_anggota">
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label class="font-semibold block mb-1">Nomor Anggota</label>
                                <input type="text" name="nomor_anggota" value="<?= e($nextNomorAnggota) ?>" required class="w-full border rounded-lg p-2.5">
                            </div>
                            <div>
                                <label class="font-semibold block mb-1">NIK (16 Digit)</label>
                                <input type="text" name="nik" maxlength="16" pattern="\d{16}" required placeholder="351501..." class="w-full border rounded-lg p-2.5">
                            </div>
                        </div>
                        <div>
                            <label class="font-semibold block mb-1">Nama Lengkap</label>
                            <input type="text" name="nama_lengkap" required class="w-full border rounded-lg p-2.5">
                        </div>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label class="font-semibold block mb-1">Jenis Kelamin</label>
                                <select name="jenis_kelamin" class="w-full border rounded-lg p-2.5">
                                    <option value="L">Laki-laki (L)</option>
                                    <option value="P">Perempuan (P)</option>
                                </select>
                            </div>
                            <div>
                                <label class="font-semibold block mb-1">No. HP</label>
                                <input type="text" name="no_hp" placeholder="0812..." class="w-full border rounded-lg p-2.5">
                            </div>
                        </div>
                        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                            <div>
                                <label class="font-semibold block mb-1">Dusun</label>
                                <input type="text" name="dusun" placeholder="Dusun Krajan" required class="w-full border rounded-lg p-2.5">
                            </div>
                            <div>
                                <label class="font-semibold block mb-1">RW</label>
                                <input type="text" name="rw" placeholder="RW 01" required class="w-full border rounded-lg p-2.5">
                            </div>
                            <div>
                                <label class="font-semibold block mb-1">RT</label>
                                <input type="text" name="rt" placeholder="RT 01" required class="w-full border rounded-lg p-2.5">
                            </div>
                        </div>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label class="font-semibold block mb-1">Tanggal Daftar</label>
                                <input type="date" name="tanggal_daftar" value="<?= date('Y-m-d') ?>" required class="w-full border rounded-lg p-2.5">
                            </div>
                            <div>
                                <label class="font-semibold block mb-1">Status</label>
                                <select name="status_anggota" class="w-full border rounded-lg p-2.5">
                                    <option value="aktif">Aktif</option>
                                    <option value="nonaktif">Nonaktif</option>
                                </select>
                            </div>
                        </div>
                    </div>
                    <div class="border-t bg-slate-50 px-5 py-3.5 flex justify-end gap-2 shrink-0">
                        <button type="button" onclick="closeModal('modalTambahAnggota')" class="px-4 py-2 rounded-lg border bg-white text-sm">Batal</button>
                        <button type="submit" class="px-4 py-2 rounded-lg bg-red-600 text-white text-sm font-semibold hover:bg-red-700">Simpan Anggota</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- MODAL EDIT ANGGOTA -->
        <div id="modalEditAnggota" class="modal-backdrop hidden fixed inset-0 bg-slate-900/60 backdrop-blur-[2px] z-50 flex items-center justify-center p-3 sm:p-4 overflow-y-auto">
            <div class="bg-white rounded-2xl max-w-lg w-full max-h-[90vh] flex flex-col shadow-2xl overflow-hidden my-auto">
                <div class="flex justify-between items-center border-b px-5 py-4 shrink-0">
                    <h3 class="text-base sm:text-lg font-bold text-blue-700">Edit Biodata Anggota Desa</h3>
                    <button type="button" onclick="closeModal('modalEditAnggota')" class="text-slate-400 hover:text-slate-700 px-2 py-1">✕</button>
                </div>
                <form action="proses.php" method="POST" class="flex flex-col overflow-hidden">
                    <div class="p-5 space-y-3.5 text-sm overflow-y-auto">
                        <?= csrfField() ?>
                        <input type="hidden" name="aksi" value="edit_anggota">
                        <input type="hidden" name="id_anggota" id="edit_ang_id">
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label class="font-semibold block mb-1">Nomor Anggota</label>
                                <input type="text" name="nomor_anggota" id="edit_ang_nomor" required class="w-full border rounded-lg p-2.5">
                            </div>
                            <div>
                                <label class="font-semibold block mb-1">NIK (16 Digit)</label>
                                <input type="text" name="nik" id="edit_ang_nik" maxlength="16" pattern="\d{16}" required class="w-full border rounded-lg p-2.5">
                            </div>
                        </div>
                        <div>
                            <label class="font-semibold block mb-1">Nama Lengkap</label>
                            <input type="text" name="nama_lengkap" id="edit_ang_nama" required class="w-full border rounded-lg p-2.5">
                        </div>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label class="font-semibold block mb-1">Jenis Kelamin</label>
                                <select name="jenis_kelamin" id="edit_ang_jk" class="w-full border rounded-lg p-2.5">
                                    <option value="L">Laki-laki (L)</option>
                                    <option value="P">Perempuan (P)</option>
                                </select>
                            </div>
                            <div>
                                <label class="font-semibold block mb-1">No. HP</label>
                                <input type="text" name="no_hp" id="edit_ang_nohp" class="w-full border rounded-lg p-2.5">
                            </div>
                        </div>
                        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                            <div>
                                <label class="font-semibold block mb-1">Dusun</label>
                                <input type="text" name="dusun" id="edit_ang_dusun" required class="w-full border rounded-lg p-2.5">
                            </div>
                            <div>
                                <label class="font-semibold block mb-1">RW</label>
                                <input type="text" name="rw" id="edit_ang_rw" required class="w-full border rounded-lg p-2.5">
                            </div>
                            <div>
                                <label class="font-semibold block mb-1">RT</label>
                                <input type="text" name="rt" id="edit_ang_rt" required class="w-full border rounded-lg p-2.5">
                            </div>
                        </div>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label class="font-semibold block mb-1">Tanggal Daftar</label>
                                <input type="date" name="tanggal_daftar" id="edit_ang_tgl" required class="w-full border rounded-lg p-2.5">
                            </div>
                            <div>
                                <label class="font-semibold block mb-1">Status</label>
                                <select name="status_anggota" id="edit_ang_status" class="w-full border rounded-lg p-2.5">
                                    <option value="aktif">Aktif</option>
                                    <option value="nonaktif">Nonaktif</option>
                                </select>
                            </div>
                        </div>
                    </div>
                    <div class="border-t bg-slate-50 px-5 py-3.5 flex justify-end gap-2 shrink-0">
                        <button type="button" onclick="closeModal('modalEditAnggota')" class="px-4 py-2 rounded-lg border bg-white text-sm">Batal</button>
                        <button type="submit" class="px-4 py-2 rounded-lg bg-blue-600 text-white text-sm font-semibold hover:bg-blue-700">Simpan Perubahan</button>
                    </div>
                </form>
            </div>
        </div>
    <?php endif; ?>


    <!-- ====================================================================
         TAB 3: SIMPANAN (Edit Aturan Jenis Simpanan & Catat Setor/Tarik)
         ==================================================================== -->
    <?php if ($tab === 'simpanan'): ?>
        <div class="grid grid-cols-1 md:grid-cols-3 gap-4 mb-6">
            <?php foreach ($jenisSimpananList as $js): ?>
            <div class="bg-white p-4 rounded-xl border-l-4 border-red-600 shadow-sm flex flex-col justify-between gap-3">
                <div>
                    <div class="flex justify-between items-center gap-2">
                        <span class="font-bold text-slate-800"><?= e($js['nama_simpanan']) ?></span>
                        <span class="text-xs font-bold px-2 py-0.5 bg-red-100 text-red-700 rounded"><?= e($js['kode_jenis']) ?></span>
                    </div>
                    <p class="text-lg font-extrabold text-red-600 mt-1">
                        <?= (float)$js['nominal_wajib'] > 0 ? rupiah($js['nominal_wajib']) : 'Nominal Bebas' ?>
                    </p>
                    <p class="text-xs text-slate-500 mt-1"><?= e($js['keterangan']) ?></p>
                </div>
                <div class="flex justify-end">
                    <button type="button"
                        onclick="openEditJenisSimpanan(this)"
                        data-id="<?= (int)$js['id_jenis_simpanan'] ?>"
                        data-kode="<?= e($js['kode_jenis']) ?>"
                        data-nama="<?= e($js['nama_simpanan']) ?>"
                        data-nominal="<?= e($js['nominal_wajib']) ?>"
                        data-keterangan="<?= e($js['keterangan']) ?>"
                        class="text-xs font-semibold text-blue-700 bg-blue-50 hover:bg-blue-100 px-3 py-1.5 rounded-lg">
                        <i class="fa-solid fa-pen-to-square mr-1"></i> Edit Aturan
                    </button>
                </div>
            </div>
            <?php endforeach; ?>
        </div>

        <div class="bg-white rounded-2xl shadow-sm border border-slate-200 p-4 sm:p-6">
            <div class="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4 mb-6">
                <div>
                    <h2 class="text-lg sm:text-xl font-bold text-slate-800">Riwayat Mutasi Simpanan Anggota</h2>
                    <p class="text-xs text-slate-500">Menampilkan seluruh transaksi setor &amp; penarikan simpanan (riwayat dilindungi untuk jejak audit).</p>
                </div>
                <button type="button" onclick="openModal('modalSimpanan')" class="w-full sm:w-auto justify-center bg-red-600 hover:bg-red-700 text-white px-4 py-2.5 rounded-xl text-sm font-semibold shadow flex items-center gap-2">
                    <i class="fa-solid fa-plus-minus"></i> Catat Setor / Tarik Simpanan
                </button>
            </div>

            <table class="w-full text-sm text-left datatable">
                <thead>
                    <tr>
                        <th class="p-3">Kode</th>
                        <th class="p-3">Tanggal</th>
                        <th class="p-3">Anggota</th>
                        <th class="p-3">Jenis Simpanan</th>
                        <th class="p-3">Mutasi</th>
                        <th class="p-3">Nominal</th>
                        <th class="p-3">Keterangan</th>
                        <th class="p-3">Petugas</th>
                        <th class="p-3 text-center">Audit</th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <?php foreach ($transaksiSimpananList as $ts): ?>
                    <tr>
                        <td class="p-3 font-mono font-bold text-xs whitespace-nowrap"><?= e($ts['kode_transaksi']) ?></td>
                        <td class="p-3 text-xs whitespace-nowrap"><?= date('d/m/Y H:i', strtotime($ts['tanggal_transaksi'])) ?></td>
                        <td class="p-3 font-semibold whitespace-nowrap"><?= e($ts['nama_lengkap']) ?></td>
                        <td class="p-3 whitespace-nowrap"><?= e($ts['nama_simpanan']) ?></td>
                        <td class="p-3">
                            <span class="px-2 py-0.5 rounded text-xs font-bold uppercase <?= $ts['jenis_mutasi'] === 'setor' ? 'bg-emerald-100 text-emerald-700' : 'bg-rose-100 text-rose-700' ?>">
                                <?= e($ts['jenis_mutasi']) ?>
                            </span>
                        </td>
                        <td class="p-3 font-bold whitespace-nowrap <?= $ts['jenis_mutasi'] === 'setor' ? 'text-emerald-700' : 'text-rose-700' ?>">
                            <?= ($ts['jenis_mutasi'] === 'setor' ? '+' : '-') . rupiah($ts['nominal']) ?>
                        </td>
                        <td class="p-3 text-xs text-slate-600 min-w-[160px]"><?= e($ts['keterangan']) ?></td>
                        <td class="p-3 text-xs whitespace-nowrap"><?= e($ts['nama_pengurus']) ?></td>
                        <td class="p-3 text-center whitespace-nowrap">
                            <span class="px-2 py-1 text-xs text-slate-400"><i class="fa-solid fa-lock mr-1"></i>Terkunci</span>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <!-- MODAL TRANSAKSI SIMPANAN -->
        <div id="modalSimpanan" class="modal-backdrop hidden fixed inset-0 bg-slate-900/60 backdrop-blur-[2px] z-50 flex items-center justify-center p-3 sm:p-4 overflow-y-auto">
            <div class="bg-white rounded-2xl max-w-md w-full max-h-[90vh] flex flex-col shadow-2xl overflow-hidden my-auto">
                <div class="flex justify-between items-center border-b px-5 py-4 shrink-0">
                    <h3 class="text-base sm:text-lg font-bold text-red-700">Transaksi Simpanan Anggota</h3>
                    <button type="button" onclick="closeModal('modalSimpanan')" class="text-slate-400 hover:text-slate-700 px-2 py-1">✕</button>
                </div>
                <form action="proses.php" method="POST" class="flex flex-col overflow-hidden">
                    <div class="p-5 space-y-3.5 text-sm overflow-y-auto">
                        <?= csrfField() ?>
                        <input type="hidden" name="aksi" value="tambah_simpanan">
                        <div>
                            <label class="font-semibold block mb-1">Pilih Anggota Aktif</label>
                            <select name="id_anggota" required class="w-full border rounded-lg p-2.5">
                                <?php foreach ($anggotaList as $a): if ($a['status_anggota'] === 'aktif'): ?>
                                    <option value="<?= (int)$a['id_anggota'] ?>"><?= e($a['nomor_anggota'] . ' - ' . $a['nama_lengkap']) ?> (Sukarela: <?= rupiah($a['saldo_sukarela']) ?>)</option>
                                <?php endif; endforeach; ?>
                            </select>
                        </div>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label class="font-semibold block mb-1">Jenis Simpanan</label>
                                <select name="id_jenis_simpanan" id="simpanan_jenis" onchange="syncSimpananForm()" class="w-full border rounded-lg p-2.5">
                                    <?php foreach ($jenisSimpananList as $js): ?>
                                        <option value="<?= (int)$js['id_jenis_simpanan'] ?>"
                                            data-kode="<?= e($js['kode_jenis']) ?>"
                                            data-nominal="<?= e($js['nominal_wajib']) ?>">
                                            <?= e($js['nama_simpanan']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div>
                                <label class="font-semibold block mb-1">Jenis Mutasi</label>
                                <select name="jenis_mutasi" id="simpanan_mutasi" class="w-full border rounded-lg p-2.5">
                                    <option value="setor">Setor (+)</option>
                                    <option value="tarik">Tarik (- Sukarela)</option>
                                </select>
                            </div>
                        </div>
                        <div>
                            <label class="font-semibold block mb-1">Nominal (Rp)</label>
                            <input type="number" name="nominal" id="simpanan_nominal" min="1000" step="1000" required class="w-full border rounded-lg p-2.5">
                            <p id="simpanan_hint" class="text-xs text-slate-500 mt-1"></p>
                        </div>
                        <div>
                            <label class="font-semibold block mb-1">Pengurus Pencatat</label>
                            <select name="id_pengurus" required class="w-full border rounded-lg p-2.5">
                                <?php foreach ($financeOfficers as $p): ?>
                                    <option value="<?= (int)$p['id_pengurus'] ?>"><?= e($p['nama_pengurus'] . ' (' . $p['jabatan'] . ')') ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label class="font-semibold block mb-1">Keterangan</label>
                            <input type="text" name="keterangan" placeholder="Setoran rutin bulanan..." class="w-full border rounded-lg p-2.5">
                        </div>
                    </div>
                    <div class="border-t bg-slate-50 px-5 py-3.5 flex justify-end gap-2 shrink-0">
                        <button type="button" onclick="closeModal('modalSimpanan')" class="px-4 py-2 rounded-lg border bg-white text-sm">Batal</button>
                        <button type="submit" class="px-4 py-2 rounded-lg bg-red-600 text-white text-sm font-semibold hover:bg-red-700">Simpan Transaksi</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- MODAL EDIT JENIS SIMPANAN -->
        <div id="modalEditJenisSimpanan" class="modal-backdrop hidden fixed inset-0 bg-slate-900/60 backdrop-blur-[2px] z-50 flex items-center justify-center p-3 sm:p-4 overflow-y-auto">
            <div class="bg-white rounded-2xl max-w-md w-full max-h-[90vh] flex flex-col shadow-2xl overflow-hidden my-auto">
                <div class="flex justify-between items-center border-b px-5 py-4 shrink-0">
                    <h3 class="text-base sm:text-lg font-bold text-blue-700">Edit Kategori Simpanan</h3>
                    <button type="button" onclick="closeModal('modalEditJenisSimpanan')" class="text-slate-400 hover:text-slate-700 px-2 py-1">✕</button>
                </div>
                <form action="proses.php" method="POST" class="flex flex-col overflow-hidden">
                    <div class="p-5 space-y-3.5 text-sm overflow-y-auto">
                        <?= csrfField() ?>
                        <input type="hidden" name="aksi" value="edit_jenis_simpanan">
                        <input type="hidden" name="id_jenis_simpanan" id="edit_js_id">
                        <div>
                            <label class="font-semibold block mb-1">Kode Jenis (Tetap)</label>
                            <input type="text" id="edit_js_kode" readonly class="w-full border rounded-lg p-2.5 bg-slate-100 text-slate-600 font-mono">
                        </div>
                        <div>
                            <label class="font-semibold block mb-1">Nama Simpanan</label>
                            <input type="text" name="nama_simpanan" id="edit_js_nama" required class="w-full border rounded-lg p-2.5">
                        </div>
                        <div>
                            <label class="font-semibold block mb-1">Nominal Baku (Rp, isi 0 jika bebas)</label>
                            <input type="number" name="nominal_wajib" id="edit_js_nominal" min="0" step="1000" required class="w-full border rounded-lg p-2.5">
                        </div>
                        <div>
                            <label class="font-semibold block mb-1">Keterangan</label>
                            <textarea name="keterangan" id="edit_js_ket" rows="3" class="w-full border rounded-lg p-2.5"></textarea>
                        </div>
                    </div>
                    <div class="border-t bg-slate-50 px-5 py-3.5 flex justify-end gap-2 shrink-0">
                        <button type="button" onclick="closeModal('modalEditJenisSimpanan')" class="px-4 py-2 rounded-lg border bg-white text-sm">Batal</button>
                        <button type="submit" class="px-4 py-2 rounded-lg bg-blue-600 text-white text-sm font-semibold hover:bg-blue-700">Simpan Aturan</button>
                    </div>
                </form>
            </div>
        </div>
    <?php endif; ?>


    <!-- ====================================================================
         TAB 4: PINJAMAN & ANGSURAN (Ajukan, Revisi, Verifikasi, Angsuran)
         ==================================================================== -->
    <?php if ($tab === 'pinjaman'): ?>
        <div class="bg-white rounded-2xl shadow-sm border border-slate-200 p-4 sm:p-6 mb-6 sm:mb-8">
            <div class="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4 mb-6">
                <div>
                    <h2 class="text-lg sm:text-xl font-bold text-slate-800">Data Pengajuan Pinjaman Anggota</h2>
                    <p class="text-xs text-slate-500">Plafon otomatis = 3x Saldo Simpanan Pokok &amp; Wajib. Pengajuan berstatus DIAJUKAN dapat direvisi sebelum diverifikasi Ketua.</p>
                </div>
                <div class="flex flex-wrap gap-2 w-full sm:w-auto">
                    <button type="button" onclick="openModal('modalPinjaman')" class="flex-1 sm:flex-none justify-center bg-red-600 hover:bg-red-700 text-white px-4 py-2.5 rounded-xl text-sm font-semibold shadow flex items-center gap-2">
                        <i class="fa-solid fa-file-signature"></i> Ajukan Pinjaman
                    </button>
                    <button type="button" onclick="openModal('modalAngsuran')" class="flex-1 sm:flex-none justify-center bg-emerald-600 hover:bg-emerald-700 text-white px-4 py-2.5 rounded-xl text-sm font-semibold shadow flex items-center gap-2">
                        <i class="fa-solid fa-money-bill-wave"></i> Bayar Angsuran
                    </button>
                </div>
            </div>

            <table class="w-full text-sm text-left datatable">
                <thead>
                    <tr>
                        <th class="p-3">No. Pinjaman</th>
                        <th class="p-3">Anggota</th>
                        <th class="p-3">Plafon Maks</th>
                        <th class="p-3">Pinjaman Pokok</th>
                        <th class="p-3">Bunga / Tenor</th>
                        <th class="p-3">Total Tagihan</th>
                        <th class="p-3">Sisa Tagihan</th>
                        <th class="p-3">Status</th>
                        <th class="p-3 text-center">Aksi</th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <?php foreach ($pinjamanList as $pj): ?>
                    <tr>
                        <td class="p-3 font-bold text-red-700 whitespace-nowrap">
                            <?= e($pj['nomor_pinjaman']) ?>
                            <br><span class="text-xs font-normal text-slate-400"><?= e($pj['tanggal_pengajuan']) ?></span>
                        </td>
                        <td class="p-3 font-semibold min-w-[150px]">
                            <?= e($pj['nama_lengkap']) ?>
                            <br><span class="text-xs font-normal text-slate-500"><?= e($pj['keperluan']) ?></span>
                        </td>
                        <td class="p-3 text-xs text-slate-600 whitespace-nowrap"><?= rupiah($pj['batas_maksimal_pinjaman']) ?></td>
                        <td class="p-3 font-bold whitespace-nowrap"><?= rupiah($pj['jumlah_pinjaman']) ?></td>
                        <td class="p-3 text-xs whitespace-nowrap"><?= e($pj['suku_bunga_persen']) ?>% / <?= (int)$pj['tenor_bulan'] ?> Bln</td>
                        <td class="p-3 font-semibold whitespace-nowrap"><?= rupiah($pj['total_tagihan']) ?></td>
                        <td class="p-3 font-extrabold text-amber-700 whitespace-nowrap"><?= rupiah($pj['sisa_tagihan']) ?></td>
                        <td class="p-3">
                            <span class="px-2.5 py-1 rounded-full text-xs font-bold uppercase <?= $pj['status_pinjaman'] === 'lunas' ? 'bg-emerald-100 text-emerald-700' : ($pj['status_pinjaman'] === 'ditolak' ? 'bg-red-100 text-red-700' : ($pj['status_pinjaman'] === 'diajukan' ? 'bg-blue-100 text-blue-700' : 'bg-amber-100 text-amber-800')) ?>">
                                <?= e($pj['status_pinjaman']) ?>
                            </span>
                        </td>
                        <td class="p-3 text-center">
                            <?php if ($pj['status_pinjaman'] === 'diajukan'): ?>
                                <div class="flex flex-col gap-1.5 min-w-[135px]">
                                    <button type="button"
                                        onclick="openEditPinjaman(this)"
                                        data-id="<?= (int)$pj['id_pinjaman'] ?>"
                                        data-nomor="<?= e($pj['nomor_pinjaman']) ?>"
                                        data-nama="<?= e($pj['nama_lengkap']) ?>"
                                        data-jumlah="<?= e($pj['jumlah_pinjaman']) ?>"
                                        data-tenor="<?= (int)$pj['tenor_bulan'] ?>"
                                        data-keperluan="<?= e($pj['keperluan']) ?>"
                                        class="px-2 py-1 bg-blue-100 text-blue-700 hover:bg-blue-200 rounded text-xs font-semibold">
                                        <i class="fa-solid fa-pen-to-square mr-1"></i> Revisi
                                    </button>
                                    <form action="proses.php" method="POST" class="flex flex-col gap-1">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="aksi" value="verifikasi_pinjaman">
                                        <input type="hidden" name="id_pinjaman" value="<?= (int)$pj['id_pinjaman'] ?>">
                                        <select name="id_pengurus" required class="border rounded p-1 text-xs">
                                            <option value="">Pilih Ketua</option>
                                            <?php foreach ($ketuaList as $ketua): ?>
                                                <option value="<?= (int)$ketua['id_pengurus'] ?>"><?= e($ketua['nama_pengurus']) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                        <div class="grid grid-cols-2 gap-1">
                                            <button type="submit" name="keputusan" value="aktif" class="px-2 py-1 bg-emerald-100 text-emerald-700 hover:bg-emerald-200 rounded text-xs font-semibold">Setujui</button>
                                            <button type="submit" name="keputusan" value="ditolak" class="px-2 py-1 bg-red-100 text-red-700 hover:bg-red-200 rounded text-xs font-semibold">Tolak</button>
                                        </div>
                                    </form>
                                </div>
                            <?php else: ?>
                                <span class="text-xs text-slate-400 whitespace-nowrap"><i class="fa-solid fa-lock mr-1"></i>Terkunci</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <!-- RIWAYAT ANGSURAN -->
        <div class="bg-white rounded-2xl shadow-sm border border-slate-200 p-4 sm:p-6">
            <h3 class="text-base sm:text-lg font-bold text-slate-800 mb-4">Riwayat Pembayaran Angsuran Cicilan</h3>
            <table class="w-full text-sm text-left datatable">
                <thead>
                    <tr>
                        <th class="p-3">Kode Angsuran</th>
                        <th class="p-3">No. Pinjaman</th>
                        <th class="p-3">Anggota</th>
                        <th class="p-3">Cicilan</th>
                        <th class="p-3">Tanggal Bayar</th>
                        <th class="p-3">Pokok + Bunga</th>
                        <th class="p-3">Denda</th>
                        <th class="p-3">Total Bayar</th>
                        <th class="p-3">Keterangan</th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <?php foreach ($angsuranList as $ang): ?>
                    <tr>
                        <td class="p-3 font-mono font-bold text-xs whitespace-nowrap"><?= e($ang['kode_angsuran']) ?></td>
                        <td class="p-3 font-semibold text-red-700 whitespace-nowrap"><?= e($ang['nomor_pinjaman']) ?></td>
                        <td class="p-3 whitespace-nowrap"><?= e($ang['nama_lengkap']) ?></td>
                        <td class="p-3 whitespace-nowrap"><span class="px-2 py-0.5 bg-blue-100 text-blue-700 rounded font-bold text-xs">Ke-<?= (int)$ang['angsuran_ke'] ?></span></td>
                        <td class="p-3 text-xs whitespace-nowrap"><?= date('d/m/Y H:i', strtotime($ang['tanggal_bayar'])) ?></td>
                        <td class="p-3 text-xs whitespace-nowrap"><?= rupiah($ang['bayar_pokok']) ?> + <?= rupiah($ang['bayar_bunga']) ?></td>
                        <td class="p-3 text-xs whitespace-nowrap"><?= rupiah($ang['denda']) ?></td>
                        <td class="p-3 font-bold text-emerald-700 whitespace-nowrap"><?= rupiah($ang['total_bayar']) ?></td>
                        <td class="p-3 text-xs text-slate-500 min-w-[140px]"><?= e($ang['keterangan']) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <!-- MODAL AJUKAN PINJAMAN -->
        <div id="modalPinjaman" class="modal-backdrop hidden fixed inset-0 bg-slate-900/60 backdrop-blur-[2px] z-50 flex items-center justify-center p-3 sm:p-4 overflow-y-auto">
            <div class="bg-white rounded-2xl max-w-md w-full max-h-[90vh] flex flex-col shadow-2xl overflow-hidden my-auto">
                <div class="flex justify-between items-center border-b px-5 py-4 shrink-0">
                    <h3 class="text-base sm:text-lg font-bold text-red-700">Form Pengajuan Pinjaman</h3>
                    <button type="button" onclick="closeModal('modalPinjaman')" class="text-slate-400 hover:text-slate-700 px-2 py-1">✕</button>
                </div>
                <form action="proses.php" method="POST" class="flex flex-col overflow-hidden">
                    <div class="p-5 space-y-3.5 text-sm overflow-y-auto">
                        <?= csrfField() ?>
                        <input type="hidden" name="aksi" value="tambah_pinjaman">
                        <div>
                            <label class="font-semibold block mb-1">Anggota Peminjam (Info Plafon Otomatis)</label>
                            <select name="id_anggota" required class="w-full border rounded-lg p-2.5">
                                <?php foreach ($anggotaList as $a): if ($a['status_anggota'] === 'aktif'): ?>
                                    <option value="<?= (int)$a['id_anggota'] ?>">
                                        <?= e($a['nama_lengkap']) ?> (Maks: <?= rupiah($a['saldo_pokok_wajib'] * 3) ?>)
                                    </option>
                                <?php endif; endforeach; ?>
                            </select>
                        </div>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label class="font-semibold block mb-1">Jumlah Pinjaman (Rp)</label>
                                <input type="number" name="jumlah_pinjaman" min="100000" step="50000" required class="w-full border rounded-lg p-2.5">
                            </div>
                            <div>
                                <label class="font-semibold block mb-1">Tenor (Bulan)</label>
                                <input type="number" name="tenor_bulan" value="6" min="1" max="60" required class="w-full border rounded-lg p-2.5">
                            </div>
                        </div>
                        <div>
                            <label class="font-semibold block mb-1">Keperluan Usaha / Produktif</label>
                            <input type="text" name="keperluan" required placeholder="Contoh: Modal pupuk & benih" class="w-full border rounded-lg p-2.5">
                        </div>
                        <p class="text-xs text-slate-500 bg-slate-50 p-3 rounded-lg border">Pengajuan akan berstatus <b>DIAJUKAN</b> dan menunggu verifikasi persetujuan dari Ketua.</p>
                    </div>
                    <div class="border-t bg-slate-50 px-5 py-3.5 flex justify-end gap-2 shrink-0">
                        <button type="button" onclick="closeModal('modalPinjaman')" class="px-4 py-2 rounded-lg border bg-white text-sm">Batal</button>
                        <button type="submit" class="px-4 py-2 rounded-lg bg-red-600 text-white text-sm font-semibold hover:bg-red-700">Proses Pinjaman</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- MODAL REVISI PINJAMAN DIAJUKAN -->
        <div id="modalEditPinjaman" class="modal-backdrop hidden fixed inset-0 bg-slate-900/60 backdrop-blur-[2px] z-50 flex items-center justify-center p-3 sm:p-4 overflow-y-auto">
            <div class="bg-white rounded-2xl max-w-md w-full max-h-[90vh] flex flex-col shadow-2xl overflow-hidden my-auto">
                <div class="flex justify-between items-center border-b px-5 py-4 shrink-0">
                    <h3 class="text-base sm:text-lg font-bold text-blue-700">Revisi Pengajuan Pinjaman</h3>
                    <button type="button" onclick="closeModal('modalEditPinjaman')" class="text-slate-400 hover:text-slate-700 px-2 py-1">✕</button>
                </div>
                <form action="proses.php" method="POST" class="flex flex-col overflow-hidden">
                    <div class="p-5 space-y-3.5 text-sm overflow-y-auto">
                        <?= csrfField() ?>
                        <input type="hidden" name="aksi" value="edit_pinjaman">
                        <input type="hidden" name="id_pinjaman" id="edit_pj_id">
                        <div class="bg-blue-50 border border-blue-100 rounded-lg p-3 text-xs text-blue-800">
                            <p class="font-bold" id="edit_pj_label"></p>
                            <p class="mt-0.5">Bunga &amp; total tagihan akan dihitung ulang otomatis sesuai plafon saldo saat ini.</p>
                        </div>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label class="font-semibold block mb-1">Jumlah Pinjaman (Rp)</label>
                                <input type="number" name="jumlah_pinjaman" id="edit_pj_jumlah" min="100000" step="50000" required class="w-full border rounded-lg p-2.5">
                            </div>
                            <div>
                                <label class="font-semibold block mb-1">Tenor (Bulan)</label>
                                <input type="number" name="tenor_bulan" id="edit_pj_tenor" min="1" max="60" required class="w-full border rounded-lg p-2.5">
                            </div>
                        </div>
                        <div>
                            <label class="font-semibold block mb-1">Keperluan</label>
                            <input type="text" name="keperluan" id="edit_pj_keperluan" required class="w-full border rounded-lg p-2.5">
                        </div>
                    </div>
                    <div class="border-t bg-slate-50 px-5 py-3.5 flex justify-end gap-2 shrink-0">
                        <button type="button" onclick="closeModal('modalEditPinjaman')" class="px-4 py-2 rounded-lg border bg-white text-sm">Batal</button>
                        <button type="submit" class="px-4 py-2 rounded-lg bg-blue-600 text-white text-sm font-semibold hover:bg-blue-700">Simpan Revisi</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- MODAL BAYAR ANGSURAN -->
        <div id="modalAngsuran" class="modal-backdrop hidden fixed inset-0 bg-slate-900/60 backdrop-blur-[2px] z-50 flex items-center justify-center p-3 sm:p-4 overflow-y-auto">
            <div class="bg-white rounded-2xl max-w-md w-full max-h-[90vh] flex flex-col shadow-2xl overflow-hidden my-auto">
                <div class="flex justify-between items-center border-b px-5 py-4 shrink-0">
                    <h3 class="text-base sm:text-lg font-bold text-emerald-700">Input Pembayaran Angsuran</h3>
                    <button type="button" onclick="closeModal('modalAngsuran')" class="text-slate-400 hover:text-slate-700 px-2 py-1">✕</button>
                </div>
                <form action="proses.php" method="POST" class="flex flex-col overflow-hidden">
                    <div class="p-5 space-y-3.5 text-sm overflow-y-auto">
                        <?= csrfField() ?>
                        <input type="hidden" name="aksi" value="tambah_angsuran">
                        <div>
                            <label class="font-semibold block mb-1">Pilih Pinjaman Aktif</label>
                            <select name="id_pinjaman" required class="w-full border rounded-lg p-2.5">
                                <?php foreach ($pinjamanList as $pj): if ($pj['status_pinjaman'] === 'aktif'): ?>
                                    <option value="<?= (int)$pj['id_pinjaman'] ?>">
                                        <?= e($pj['nomor_pinjaman'] . ' - ' . $pj['nama_lengkap']) ?> (Sisa: <?= rupiah($pj['sisa_tagihan']) ?>)
                                    </option>
                                <?php endif; endforeach; ?>
                            </select>
                        </div>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label class="font-semibold block mb-1">Bayar Pokok (Rp)</label>
                                <input type="number" name="bayar_pokok" min="0" step="1000" value="0" required class="w-full border rounded-lg p-2.5">
                            </div>
                            <div>
                                <label class="font-semibold block mb-1">Bayar Bunga (Rp)</label>
                                <input type="number" name="bayar_bunga" min="0" step="500" value="0" required class="w-full border rounded-lg p-2.5">
                            </div>
                        </div>
                        <div>
                            <label class="font-semibold block mb-1">Denda Keterlambatan (Rp)</label>
                            <input type="number" name="denda" min="0" step="500" value="0" class="w-full border rounded-lg p-2.5">
                        </div>
                        <div>
                            <label class="font-semibold block mb-1">Petugas Penerima</label>
                            <select name="id_pengurus" required class="w-full border rounded-lg p-2.5">
                                <?php foreach ($financeOfficers as $p): ?>
                                    <option value="<?= (int)$p['id_pengurus'] ?>"><?= e($p['nama_pengurus'] . ' (' . $p['jabatan'] . ')') ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label class="font-semibold block mb-1">Keterangan</label>
                            <input type="text" name="keterangan" placeholder="Cicilan bulanan..." class="w-full border rounded-lg p-2.5">
                        </div>
                    </div>
                    <div class="border-t bg-slate-50 px-5 py-3.5 flex justify-end gap-2 shrink-0">
                        <button type="button" onclick="closeModal('modalAngsuran')" class="px-4 py-2 rounded-lg border bg-white text-sm">Batal</button>
                        <button type="submit" class="px-4 py-2 rounded-lg bg-emerald-600 text-white text-sm font-semibold hover:bg-emerald-700">Simpan Angsuran</button>
                    </div>
                </form>
            </div>
        </div>
    <?php endif; ?>


    <!-- ====================================================================
         TAB 5: UNIT USAHA SEMBAKO (Tambah, Edit Harga/Detail, Stok, Hapus, Kasir)
         ==================================================================== -->
    <?php if ($tab === 'sembako'): ?>
        <div class="bg-white rounded-2xl shadow-sm border border-slate-200 p-4 sm:p-6 mb-6 sm:mb-8">
            <div class="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4 mb-6">
                <div>
                    <h2 class="text-lg sm:text-xl font-bold text-slate-800">Stok Barang Unit Usaha Sembako Desa</h2>
                    <p class="text-xs text-slate-500">Kelola katalog produk, edit harga anggota, sesuaikan stok cepat, atau proses transaksi kasir.</p>
                </div>
                <div class="flex flex-wrap gap-2 w-full sm:w-auto">
                    <button type="button" onclick="openModal('modalProduk')" class="flex-1 sm:flex-none justify-center bg-red-600 hover:bg-red-700 text-white px-4 py-2.5 rounded-xl text-sm font-semibold shadow flex items-center gap-2">
                        <i class="fa-solid fa-box-open"></i> Tambah Produk
                    </button>
                    <button type="button" onclick="openModal('modalKasir')" class="flex-1 sm:flex-none justify-center bg-amber-600 hover:bg-amber-700 text-white px-4 py-2.5 rounded-xl text-sm font-semibold shadow flex items-center gap-2">
                        <i class="fa-solid fa-cart-shopping"></i> Kasir Belanja
                    </button>
                </div>
            </div>

            <table class="w-full text-sm text-left datatable">
                <thead>
                    <tr>
                        <th class="p-3">Kode</th>
                        <th class="p-3">Nama Produk</th>
                        <th class="p-3">Kategori</th>
                        <th class="p-3">Harga Anggota</th>
                        <th class="p-3">Stok</th>
                        <th class="p-3">Penyesuaian Stok</th>
                        <th class="p-3 text-center">Aksi</th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <?php foreach ($produkList as $prd): ?>
                    <tr>
                        <td class="p-3 font-mono font-bold text-red-700 whitespace-nowrap"><?= e($prd['kode_barang']) ?></td>
                        <td class="p-3 font-semibold min-w-[170px]"><?= e($prd['nama_barang']) ?></td>
                        <td class="p-3 whitespace-nowrap"><span class="px-2 py-0.5 bg-slate-100 rounded text-xs"><?= e($prd['kategori']) ?></span></td>
                        <td class="p-3 font-bold text-slate-800 whitespace-nowrap"><?= rupiah($prd['harga_anggota']) ?> / <?= e($prd['satuan']) ?></td>
                        <td class="p-3 whitespace-nowrap">
                            <span class="px-3 py-1 rounded-full text-xs font-extrabold <?= (int)$prd['stok'] > 10 ? 'bg-emerald-100 text-emerald-700' : 'bg-red-100 text-red-700' ?>">
                                <?= (int)$prd['stok'] ?> <?= e($prd['satuan']) ?>
                            </span>
                        </td>
                        <td class="p-3 whitespace-nowrap">
                            <form action="proses.php" method="POST" class="inline-flex items-center gap-1">
                                <?= csrfField() ?>
                                <input type="hidden" name="aksi" value="update_stok">
                                <input type="hidden" name="id_produk" value="<?= (int)$prd['id_produk'] ?>">
                                <input type="number" name="jumlah" value="1" min="1" class="w-14 border rounded px-2 py-1 text-xs">
                                <button type="submit" name="operasi" value="tambah" title="Tambah Stok" class="px-2 py-1 bg-emerald-600 text-white rounded text-xs font-bold hover:bg-emerald-700">+</button>
                                <button type="submit" name="operasi" value="kurang" title="Kurangi Stok" class="px-2 py-1 bg-amber-500 text-white rounded text-xs font-bold hover:bg-amber-600">-</button>
                            </form>
                        </td>
                        <td class="p-3 text-center whitespace-nowrap">
                            <div class="inline-flex items-center gap-1">
                                <button type="button"
                                    title="Edit Detail & Harga Produk"
                                    onclick="openEditProduk(this)"
                                    data-id="<?= (int)$prd['id_produk'] ?>"
                                    data-kode="<?= e($prd['kode_barang']) ?>"
                                    data-nama="<?= e($prd['nama_barang']) ?>"
                                    data-kategori="<?= e($prd['kategori']) ?>"
                                    data-satuan="<?= e($prd['satuan']) ?>"
                                    data-harga="<?= e($prd['harga_anggota']) ?>"
                                    data-stok="<?= (int)$prd['stok'] ?>"
                                    class="px-2.5 py-1.5 bg-blue-100 text-blue-700 hover:bg-blue-200 rounded-lg text-xs font-semibold">
                                    <i class="fa-solid fa-pen-to-square"></i> Edit
                                </button>
                                <form action="proses.php" method="POST" class="inline" data-confirm="Hapus produk <?= e($prd['nama_barang']) ?> secara permanen? Penghapusan hanya berhasil jika produk belum pernah terjual.">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="aksi" value="hapus_produk">
                                    <input type="hidden" name="id" value="<?= (int)$prd['id_produk'] ?>">
                                    <button type="submit" title="Hapus Produk" class="px-2.5 py-1.5 bg-red-100 text-red-700 hover:bg-red-200 rounded-lg text-xs font-semibold">
                                        <i class="fa-solid fa-trash"></i>
                                    </button>
                                </form>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <!-- RIWAYAT BELANJA SEMBAKO -->
        <div class="bg-white rounded-2xl shadow-sm border border-slate-200 p-4 sm:p-6">
            <h3 class="text-base sm:text-lg font-bold text-slate-800 mb-4">Riwayat Belanja Unit Usaha Sembako</h3>
            <table class="w-full text-sm text-left datatable">
                <thead>
                    <tr>
                        <th class="p-3">Nomor Nota</th>
                        <th class="p-3">Tanggal</th>
                        <th class="p-3">Anggota Pembeli</th>
                        <th class="p-3">Item Dibeli</th>
                        <th class="p-3">Total Belanja</th>
                        <th class="p-3">Metode Bayar</th>
                        <th class="p-3">Kasir</th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <?php foreach ($transaksiSembakoList as $tsm): ?>
                    <tr>
                        <td class="p-3 font-mono font-bold text-red-700 whitespace-nowrap"><?= e($tsm['nomor_nota']) ?></td>
                        <td class="p-3 text-xs whitespace-nowrap"><?= date('d/m/Y H:i', strtotime($tsm['tanggal_belanja'])) ?></td>
                        <td class="p-3 font-semibold whitespace-nowrap"><?= e($tsm['nama_lengkap']) ?></td>
                        <td class="p-3 text-xs min-w-[180px]"><?= e($tsm['item_dibeli']) ?></td>
                        <td class="p-3 font-bold text-emerald-700 whitespace-nowrap"><?= rupiah($tsm['total_belanja']) ?></td>
                        <td class="p-3 whitespace-nowrap"><span class="px-2 py-0.5 bg-blue-50 text-blue-700 rounded text-xs font-semibold"><?= e($tsm['metode_pembayaran']) ?></span></td>
                        <td class="p-3 text-xs whitespace-nowrap"><?= e($tsm['nama_pengurus']) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <!-- MODAL TAMBAH PRODUK -->
        <div id="modalProduk" class="modal-backdrop hidden fixed inset-0 bg-slate-900/60 backdrop-blur-[2px] z-50 flex items-center justify-center p-3 sm:p-4 overflow-y-auto">
            <div class="bg-white rounded-2xl max-w-md w-full max-h-[90vh] flex flex-col shadow-2xl overflow-hidden my-auto">
                <div class="flex justify-between items-center border-b px-5 py-4 shrink-0">
                    <h3 class="text-base sm:text-lg font-bold text-red-700">Tambah Produk Unit Usaha Baru</h3>
                    <button type="button" onclick="closeModal('modalProduk')" class="text-slate-400 hover:text-slate-700 px-2 py-1">✕</button>
                </div>
                <form action="proses.php" method="POST" class="flex flex-col overflow-hidden">
                    <div class="p-5 space-y-3.5 text-sm overflow-y-auto">
                        <?= csrfField() ?>
                        <input type="hidden" name="aksi" value="tambah_produk">
                        <div>
                            <label class="font-semibold block mb-1">Kode Barang</label>
                            <input type="text" name="kode_barang" value="<?= e($nextKodeProduk) ?>" required class="w-full border rounded-lg p-2.5">
                        </div>
                        <div>
                            <label class="font-semibold block mb-1">Nama Barang</label>
                            <input type="text" name="nama_barang" required placeholder="Contoh: Pupuk Urea Bersubsidi 50 Kg" class="w-full border rounded-lg p-2.5">
                        </div>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label class="font-semibold block mb-1">Kategori</label>
                                <select name="kategori" class="w-full border rounded-lg p-2.5">
                                    <option value="Sembako">Sembako</option>
                                    <option value="Kebutuhan Rumah Tangga">Kebutuhan Rumah Tangga</option>
                                    <option value="Sarana Tani">Sarana Tani</option>
                                </select>
                            </div>
                            <div>
                                <label class="font-semibold block mb-1">Satuan</label>
                                <input type="text" name="satuan" placeholder="Kg / Sak / Liter" required class="w-full border rounded-lg p-2.5">
                            </div>
                        </div>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label class="font-semibold block mb-1">Harga Anggota (Rp)</label>
                                <input type="number" name="harga_anggota" min="500" step="500" required class="w-full border rounded-lg p-2.5">
                            </div>
                            <div>
                                <label class="font-semibold block mb-1">Stok Awal</label>
                                <input type="number" name="stok" min="0" value="50" required class="w-full border rounded-lg p-2.5">
                            </div>
                        </div>
                    </div>
                    <div class="border-t bg-slate-50 px-5 py-3.5 flex justify-end gap-2 shrink-0">
                        <button type="button" onclick="closeModal('modalProduk')" class="px-4 py-2 rounded-lg border bg-white text-sm">Batal</button>
                        <button type="submit" class="px-4 py-2 rounded-lg bg-red-600 text-white text-sm font-semibold hover:bg-red-700">Simpan Produk</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- MODAL EDIT PRODUK -->
        <div id="modalEditProduk" class="modal-backdrop hidden fixed inset-0 bg-slate-900/60 backdrop-blur-[2px] z-50 flex items-center justify-center p-3 sm:p-4 overflow-y-auto">
            <div class="bg-white rounded-2xl max-w-md w-full max-h-[90vh] flex flex-col shadow-2xl overflow-hidden my-auto">
                <div class="flex justify-between items-center border-b px-5 py-4 shrink-0">
                    <h3 class="text-base sm:text-lg font-bold text-blue-700">Edit Detail &amp; Harga Produk</h3>
                    <button type="button" onclick="closeModal('modalEditProduk')" class="text-slate-400 hover:text-slate-700 px-2 py-1">✕</button>
                </div>
                <form action="proses.php" method="POST" class="flex flex-col overflow-hidden">
                    <div class="p-5 space-y-3.5 text-sm overflow-y-auto">
                        <?= csrfField() ?>
                        <input type="hidden" name="aksi" value="edit_produk">
                        <input type="hidden" name="id_produk" id="edit_prd_id">
                        <div>
                            <label class="font-semibold block mb-1">Kode Barang</label>
                            <input type="text" name="kode_barang" id="edit_prd_kode" required class="w-full border rounded-lg p-2.5">
                        </div>
                        <div>
                            <label class="font-semibold block mb-1">Nama Barang</label>
                            <input type="text" name="nama_barang" id="edit_prd_nama" required class="w-full border rounded-lg p-2.5">
                        </div>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label class="font-semibold block mb-1">Kategori</label>
                                <select name="kategori" id="edit_prd_kategori" class="w-full border rounded-lg p-2.5">
                                    <option value="Sembako">Sembako</option>
                                    <option value="Kebutuhan Rumah Tangga">Kebutuhan Rumah Tangga</option>
                                    <option value="Sarana Tani">Sarana Tani</option>
                                </select>
                            </div>
                            <div>
                                <label class="font-semibold block mb-1">Satuan</label>
                                <input type="text" name="satuan" id="edit_prd_satuan" required class="w-full border rounded-lg p-2.5">
                            </div>
                        </div>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label class="font-semibold block mb-1">Harga Anggota (Rp)</label>
                                <input type="number" name="harga_anggota" id="edit_prd_harga" min="500" step="500" required class="w-full border rounded-lg p-2.5">
                            </div>
                            <div>
                                <label class="font-semibold block mb-1">Stok Saat Ini</label>
                                <input type="number" name="stok" id="edit_prd_stok" min="0" required class="w-full border rounded-lg p-2.5">
                            </div>
                        </div>
                    </div>
                    <div class="border-t bg-slate-50 px-5 py-3.5 flex justify-end gap-2 shrink-0">
                        <button type="button" onclick="closeModal('modalEditProduk')" class="px-4 py-2 rounded-lg border bg-white text-sm">Batal</button>
                        <button type="submit" class="px-4 py-2 rounded-lg bg-blue-600 text-white text-sm font-semibold hover:bg-blue-700">Simpan Perubahan</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- MODAL KASIR SEMBAKO -->
        <div id="modalKasir" class="modal-backdrop hidden fixed inset-0 bg-slate-900/60 backdrop-blur-[2px] z-50 flex items-center justify-center p-3 sm:p-4 overflow-y-auto">
            <div class="bg-white rounded-2xl max-w-xl w-full max-h-[90vh] flex flex-col shadow-2xl overflow-hidden my-auto">
                <div class="flex justify-between items-center border-b px-5 py-4 shrink-0">
                    <h3 class="text-base sm:text-lg font-bold text-amber-700">Transaksi Kasir Unit Sembako</h3>
                    <button type="button" onclick="closeModal('modalKasir')" class="text-slate-400 hover:text-slate-700 px-2 py-1">✕</button>
                </div>
                <form action="proses.php" method="POST" class="flex flex-col overflow-hidden">
                    <div class="p-5 space-y-3.5 text-sm overflow-y-auto">
                        <?= csrfField() ?>
                        <input type="hidden" name="aksi" value="transaksi_sembako">
                        <div>
                            <label class="font-semibold block mb-1">Anggota Pembeli (Wajib Aktif)</label>
                            <select name="id_anggota" required class="w-full border rounded-lg p-2.5">
                                <?php foreach ($anggotaList as $a): if ($a['status_anggota'] === 'aktif'): ?>
                                    <option value="<?= (int)$a['id_anggota'] ?>"><?= e($a['nomor_anggota'] . ' - ' . $a['nama_lengkap']) ?> (Sukarela: <?= rupiah($a['saldo_sukarela']) ?>)</option>
                                <?php endif; endforeach; ?>
                            </select>
                        </div>

                        <div>
                            <label class="font-semibold block mb-2">Daftar Barang (maksimal 5 baris)</label>
                            <div id="cartItems" class="space-y-2.5">
                                <?php for ($i = 0; $i < 5; $i++): ?>
                                <div class="cart-row grid grid-cols-1 sm:grid-cols-12 gap-2 p-2.5 bg-slate-50 rounded-xl border border-slate-200/70">
                                    <select name="id_produk[]" onchange="updateKasirTotal()" class="sm:col-span-9 border rounded-lg p-2 bg-white text-xs sm:text-sm" <?= $i === 0 ? 'required' : '' ?>>
                                        <option value="" data-harga="0">Pilih produk <?= $i === 0 ? '(wajib)' : '(opsional)' ?></option>
                                        <?php foreach ($produkList as $prd): ?>
                                            <option value="<?= (int)$prd['id_produk'] ?>" data-harga="<?= (float)$prd['harga_anggota'] ?>">
                                                <?= e($prd['nama_barang']) ?> — <?= rupiah($prd['harga_anggota']) ?> (Stok: <?= (int)$prd['stok'] ?>)
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <input type="number" name="qty[]" oninput="updateKasirTotal()" min="1" placeholder="Qty" class="sm:col-span-3 border rounded-lg p-2 bg-white text-xs sm:text-sm" <?= $i === 0 ? 'required' : '' ?>>
                                </div>
                                <?php endfor; ?>
                            </div>
                            <div class="mt-3 flex items-center justify-between bg-amber-50 border border-amber-200 rounded-xl px-4 py-2.5">
                                <span class="text-xs font-bold uppercase text-amber-800">Estimasi Total Belanja</span>
                                <span id="kasirTotalPreview" class="text-base font-extrabold text-amber-900">Rp 0</span>
                            </div>
                        </div>

                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label class="font-semibold block mb-1">Metode Pembayaran</label>
                                <select name="metode_pembayaran" required class="w-full border rounded-lg p-2.5">
                                    <option value="Tunai">Tunai</option>
                                    <option value="Potong Simpanan Sukarela">Potong Simpanan Sukarela</option>
                                </select>
                                <p class="text-[11px] text-amber-700 mt-1">Kredit Anggota dinonaktifkan sampai tabel piutang tersedia.</p>
                            </div>
                            <div>
                                <label class="font-semibold block mb-1">Kasir Bertugas</label>
                                <select name="id_pengurus" required class="w-full border rounded-lg p-2.5">
                                    <?php foreach ($cashierList as $p): ?>
                                        <option value="<?= (int)$p['id_pengurus'] ?>"><?= e($p['nama_pengurus']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                    </div>
                    <div class="border-t bg-slate-50 px-5 py-3.5 flex justify-end gap-2 shrink-0">
                        <button type="button" onclick="closeModal('modalKasir')" class="px-4 py-2 rounded-lg border bg-white text-sm">Batal</button>
                        <button type="submit" class="px-4 py-2 rounded-lg bg-amber-600 text-white text-sm font-semibold hover:bg-amber-700">Proses Belanja</button>
                    </div>
                </form>
            </div>
        </div>
    <?php endif; ?>


    <!-- ====================================================================
         TAB 6: DATA PENGURUS (Full CRUD: Tambah, Edit, Toggle Status, Hapus)
         ==================================================================== -->
    <?php if ($tab === 'pengurus'): ?>
        <div class="bg-white rounded-2xl shadow-sm border border-slate-200 p-4 sm:p-6">
            <div class="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4 mb-6">
                <div>
                    <h2 class="text-lg sm:text-xl font-bold text-slate-800">Struktur Pengurus Koperasi Desa Merah Putih</h2>
                    <p class="text-xs text-slate-500">Tambah pengurus baru, ubah jabatan, reset password aman (hash), atau nonaktifkan akun pengurus.</p>
                </div>
                <button type="button" onclick="openModal('modalTambahPengurus')" class="w-full sm:w-auto justify-center bg-red-600 hover:bg-red-700 text-white px-4 py-2.5 rounded-xl text-sm font-semibold shadow flex items-center gap-2">
                    <i class="fa-solid fa-user-plus"></i> Tambah Pengurus
                </button>
            </div>

            <table class="w-full text-sm text-left datatable">
                <thead>
                    <tr>
                        <th class="p-3">NIP</th>
                        <th class="p-3">Nama Pengurus</th>
                        <th class="p-3">Jabatan</th>
                        <th class="p-3">Username</th>
                        <th class="p-3">No. HP</th>
                        <th class="p-3">Status</th>
                        <th class="p-3 text-center">Aksi</th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <?php foreach ($pengurusList as $pg): ?>
                    <tr>
                        <td class="p-3 font-bold text-red-700 whitespace-nowrap"><?= e($pg['nip_pengurus']) ?></td>
                        <td class="p-3 font-semibold whitespace-nowrap"><?= e($pg['nama_pengurus']) ?></td>
                        <td class="p-3 whitespace-nowrap"><span class="px-2.5 py-1 bg-red-50 text-red-700 font-semibold rounded-lg text-xs"><?= e($pg['jabatan']) ?></span></td>
                        <td class="p-3 font-mono text-xs whitespace-nowrap"><?= e($pg['username']) ?></td>
                        <td class="p-3 whitespace-nowrap"><?= e($pg['no_hp'] ?: '-') ?></td>
                        <td class="p-3">
                            <span class="px-2.5 py-1 rounded-full text-xs font-bold <?= (int)$pg['status_aktif'] === 1 ? 'bg-emerald-100 text-emerald-700' : 'bg-slate-200 text-slate-600' ?>">
                                <?= (int)$pg['status_aktif'] === 1 ? 'AKTIF' : 'NONAKTIF' ?>
                            </span>
                        </td>
                        <td class="p-3 text-center whitespace-nowrap">
                            <div class="inline-flex items-center gap-1">
                                <button type="button"
                                    title="Edit Data Pengurus"
                                    onclick="openEditPengurus(this)"
                                    data-id="<?= (int)$pg['id_pengurus'] ?>"
                                    data-nip="<?= e($pg['nip_pengurus']) ?>"
                                    data-nama="<?= e($pg['nama_pengurus']) ?>"
                                    data-jabatan="<?= e($pg['jabatan']) ?>"
                                    data-username="<?= e($pg['username']) ?>"
                                    data-nohp="<?= e($pg['no_hp']) ?>"
                                    data-status="<?= (int)$pg['status_aktif'] ?>"
                                    class="px-2.5 py-1.5 bg-blue-100 text-blue-700 hover:bg-blue-200 rounded-lg text-xs font-semibold">
                                    <i class="fa-solid fa-pen-to-square"></i> Edit
                                </button>
                                <form action="proses.php" method="POST" class="inline">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="aksi" value="toggle_status_pengurus">
                                    <input type="hidden" name="id" value="<?= (int)$pg['id_pengurus'] ?>">
                                    <button type="submit" title="Aktifkan/Nonaktifkan" class="px-2.5 py-1.5 bg-amber-100 text-amber-700 hover:bg-amber-200 rounded-lg text-xs font-semibold">
                                        Status
                                    </button>
                                </form>
                                <form action="proses.php" method="POST" class="inline" data-confirm="Hapus pengurus <?= e($pg['nama_pengurus']) ?> secara permanen? Hanya berhasil jika belum pernah mencatat transaksi.">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="aksi" value="hapus_pengurus">
                                    <input type="hidden" name="id" value="<?= (int)$pg['id_pengurus'] ?>">
                                    <button type="submit" title="Hapus Pengurus" class="px-2.5 py-1.5 bg-red-100 text-red-700 hover:bg-red-200 rounded-lg text-xs font-semibold">
                                        <i class="fa-solid fa-trash"></i>
                                    </button>
                                </form>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <!-- MODAL TAMBAH PENGURUS -->
        <div id="modalTambahPengurus" class="modal-backdrop hidden fixed inset-0 bg-slate-900/60 backdrop-blur-[2px] z-50 flex items-center justify-center p-3 sm:p-4 overflow-y-auto">
            <div class="bg-white rounded-2xl max-w-lg w-full max-h-[90vh] flex flex-col shadow-2xl overflow-hidden my-auto">
                <div class="flex justify-between items-center border-b px-5 py-4 shrink-0">
                    <h3 class="text-base sm:text-lg font-bold text-red-700">Tambah Pengurus Koperasi Baru</h3>
                    <button type="button" onclick="closeModal('modalTambahPengurus')" class="text-slate-400 hover:text-slate-700 px-2 py-1">✕</button>
                </div>
                <form action="proses.php" method="POST" class="flex flex-col overflow-hidden">
                    <div class="p-5 space-y-3.5 text-sm overflow-y-auto">
                        <?= csrfField() ?>
                        <input type="hidden" name="aksi" value="tambah_pengurus">
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label class="font-semibold block mb-1">NIP Pengurus</label>
                                <input type="text" name="nip_pengurus" value="<?= e($nextNipPengurus) ?>" required class="w-full border rounded-lg p-2.5">
                            </div>
                            <div>
                                <label class="font-semibold block mb-1">Jabatan</label>
                                <select name="jabatan" required class="w-full border rounded-lg p-2.5">
                                    <option value="Ketua">Ketua</option>
                                    <option value="Sekretaris">Sekretaris</option>
                                    <option value="Bendahara">Bendahara</option>
                                    <option value="Admin Simpan Pinjam">Admin Simpan Pinjam</option>
                                    <option value="Kasir Sembako">Kasir Sembako</option>
                                </select>
                            </div>
                        </div>
                        <div>
                            <label class="font-semibold block mb-1">Nama Lengkap Pengurus</label>
                            <input type="text" name="nama_pengurus" required class="w-full border rounded-lg p-2.5">
                        </div>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label class="font-semibold block mb-1">Username</label>
                                <input type="text" name="username" minlength="4" required placeholder="contoh: bendahara3" class="w-full border rounded-lg p-2.5">
                            </div>
                            <div>
                                <label class="font-semibold block mb-1">Password (min. 6 karakter)</label>
                                <input type="password" name="password" minlength="6" required class="w-full border rounded-lg p-2.5">
                            </div>
                        </div>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label class="font-semibold block mb-1">No. HP</label>
                                <input type="text" name="no_hp" placeholder="0813..." class="w-full border rounded-lg p-2.5">
                            </div>
                            <div>
                                <label class="font-semibold block mb-1">Status Akun</label>
                                <select name="status_aktif" class="w-full border rounded-lg p-2.5">
                                    <option value="1">Aktif</option>
                                    <option value="0">Nonaktif</option>
                                </select>
                            </div>
                        </div>
                    </div>
                    <div class="border-t bg-slate-50 px-5 py-3.5 flex justify-end gap-2 shrink-0">
                        <button type="button" onclick="closeModal('modalTambahPengurus')" class="px-4 py-2 rounded-lg border bg-white text-sm">Batal</button>
                        <button type="submit" class="px-4 py-2 rounded-lg bg-red-600 text-white text-sm font-semibold hover:bg-red-700">Simpan Pengurus</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- MODAL EDIT PENGURUS -->
        <div id="modalEditPengurus" class="modal-backdrop hidden fixed inset-0 bg-slate-900/60 backdrop-blur-[2px] z-50 flex items-center justify-center p-3 sm:p-4 overflow-y-auto">
            <div class="bg-white rounded-2xl max-w-lg w-full max-h-[90vh] flex flex-col shadow-2xl overflow-hidden my-auto">
                <div class="flex justify-between items-center border-b px-5 py-4 shrink-0">
                    <h3 class="text-base sm:text-lg font-bold text-blue-700">Edit Data Pengurus</h3>
                    <button type="button" onclick="closeModal('modalEditPengurus')" class="text-slate-400 hover:text-slate-700 px-2 py-1">✕</button>
                </div>
                <form action="proses.php" method="POST" class="flex flex-col overflow-hidden">
                    <div class="p-5 space-y-3.5 text-sm overflow-y-auto">
                        <?= csrfField() ?>
                        <input type="hidden" name="aksi" value="edit_pengurus">
                        <input type="hidden" name="id_pengurus" id="edit_pg_id">
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label class="font-semibold block mb-1">NIP Pengurus</label>
                                <input type="text" name="nip_pengurus" id="edit_pg_nip" required class="w-full border rounded-lg p-2.5">
                            </div>
                            <div>
                                <label class="font-semibold block mb-1">Jabatan</label>
                                <select name="jabatan" id="edit_pg_jabatan" required class="w-full border rounded-lg p-2.5">
                                    <option value="Ketua">Ketua</option>
                                    <option value="Sekretaris">Sekretaris</option>
                                    <option value="Bendahara">Bendahara</option>
                                    <option value="Admin Simpan Pinjam">Admin Simpan Pinjam</option>
                                    <option value="Kasir Sembako">Kasir Sembako</option>
                                </select>
                            </div>
                        </div>
                        <div>
                            <label class="font-semibold block mb-1">Nama Lengkap Pengurus</label>
                            <input type="text" name="nama_pengurus" id="edit_pg_nama" required class="w-full border rounded-lg p-2.5">
                        </div>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label class="font-semibold block mb-1">Username</label>
                                <input type="text" name="username" id="edit_pg_username" minlength="4" required class="w-full border rounded-lg p-2.5">
                            </div>
                            <div>
                                <label class="font-semibold block mb-1">Password Baru (opsional)</label>
                                <input type="password" name="password" id="edit_pg_password" minlength="6" placeholder="Kosongkan jika tetap" class="w-full border rounded-lg p-2.5">
                            </div>
                        </div>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label class="font-semibold block mb-1">No. HP</label>
                                <input type="text" name="no_hp" id="edit_pg_nohp" class="w-full border rounded-lg p-2.5">
                            </div>
                            <div>
                                <label class="font-semibold block mb-1">Status Akun</label>
                                <select name="status_aktif" id="edit_pg_status" class="w-full border rounded-lg p-2.5">
                                    <option value="1">Aktif</option>
                                    <option value="0">Nonaktif</option>
                                </select>
                            </div>
                        </div>
                    </div>
                    <div class="border-t bg-slate-50 px-5 py-3.5 flex justify-end gap-2 shrink-0">
                        <button type="button" onclick="closeModal('modalEditPengurus')" class="px-4 py-2 rounded-lg border bg-white text-sm">Batal</button>
                        <button type="submit" class="px-4 py-2 rounded-lg bg-blue-600 text-white text-sm font-semibold hover:bg-blue-700">Simpan Perubahan</button>
                    </div>
                </form>
            </div>
        </div>
    <?php endif; ?>

</main>

<!-- MODAL KONFIRMASI KUSTOM (Pengganti confirm() bawaan browser) -->
<div id="modalConfirm" class="modal-backdrop hidden fixed inset-0 bg-slate-900/60 backdrop-blur-[2px] z-[60] flex items-center justify-center p-4">
    <div class="bg-white rounded-2xl max-w-sm w-full shadow-2xl overflow-hidden">
        <div class="p-5 flex items-start gap-3">
            <span class="w-10 h-10 rounded-full bg-red-100 text-red-600 grid place-items-center shrink-0">
                <i class="fa-solid fa-triangle-exclamation"></i>
            </span>
            <div>
                <h3 class="text-base font-bold text-slate-900">Konfirmasi Penghapusan</h3>
                <p id="confirmMessage" class="text-sm text-slate-600 mt-1"></p>
            </div>
        </div>
        <div class="border-t bg-slate-50 px-5 py-3 flex justify-end gap-2">
            <button type="button" id="btnConfirmCancel" class="px-4 py-2 rounded-lg border bg-white text-sm font-medium text-slate-700 hover:bg-slate-100">Batal</button>
            <button type="button" id="btnConfirmOk" class="px-4 py-2 rounded-lg bg-red-600 text-white text-sm font-semibold hover:bg-red-700">Ya, Lanjutkan</button>
        </div>
    </div>
</div>

<footer class="page-shell mx-auto px-4 py-7 text-center text-xs text-slate-400 border-t mt-10">
    &copy; <?= date('Y') ?> Sistem Informasi Koperasi Desa Merah Putih • Terintegrasi Basis Data <code>kopdes</code>
</footer>

<!-- HOST NOTIFIKASI TOAST -->
<div id="toastHost" class="fixed top-4 right-4 z-[100] space-y-3 w-[min(92vw,390px)]" aria-live="polite" aria-atomic="true"></div>

<!-- SCRIPTS: jQuery, DataTables, & Interaktivitas UI -->
<script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
<script src="https://cdn.datatables.net/1.13.7/js/jquery.dataTables.min.js"></script>
<script>
    /**
     * Inisialisasi DataTables dengan pembungkus DOM terpisah agar Search & Pagination
     * tetap berada di tempatnya ketika tabel digeser horizontal pada layar HP.
     */
    if (window.jQuery && jQuery.fn && jQuery.fn.DataTable) {
        jQuery(function() {
            jQuery('.datatable').DataTable({
                dom: '<"dt-top"lf><"dt-table"t><"dt-bottom"ip>',
                language: {
                    search: "Cari:",
                    lengthMenu: "Tampilkan _MENU_ data",
                    info: "Menampilkan _START_–_END_ dari _TOTAL_ data",
                    infoEmpty: "Belum ada data",
                    paginate: { first: "Awal", last: "Akhir", next: "Lanjut", previous: "Kembali" },
                    zeroRecords: "Tidak ada data yang cocok ditemukan"
                },
                pageLength: 10
            });
        });
    }

    let pendingConfirmForm = null;

    /**
     * Kontrol Buka & Tutup Modal serta penguncian scroll halaman belakang.
     */
    function openModal(id) {
        const el = document.getElementById(id);
        if (!el) return;
        el.classList.remove('hidden');
        document.body.classList.add('overflow-hidden');
        if (id === 'modalSimpanan') syncSimpananForm();
        if (id === 'modalKasir') updateKasirTotal();
    }

    function closeModal(id) {
        const el = document.getElementById(id);
        if (!el) return;
        el.classList.add('hidden');
        if (id === 'modalConfirm') pendingConfirmForm = null;
        const anyOpen = document.querySelector('.modal-backdrop:not(.hidden)');
        if (!anyOpen) document.body.classList.remove('overflow-hidden');
    }

    // Tutup modal ketika klik area luar (backdrop) atau tekan tombol Escape
    document.querySelectorAll('.modal-backdrop').forEach(backdrop => {
        backdrop.addEventListener('click', (event) => {
            if (event.target === backdrop) closeModal(backdrop.id);
        });
    });
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            document.querySelectorAll('.modal-backdrop:not(.hidden)').forEach(m => closeModal(m.id));
        }
    });

    /**
     * Helper pengisi data ke modal Edit untuk setiap modul
     */
    function openEditAnggota(btn) {
        document.getElementById('edit_ang_id').value = btn.dataset.id || '';
        document.getElementById('edit_ang_nomor').value = btn.dataset.nomor || '';
        document.getElementById('edit_ang_nik').value = btn.dataset.nik || '';
        document.getElementById('edit_ang_nama').value = btn.dataset.nama || '';
        document.getElementById('edit_ang_jk').value = btn.dataset.jk || 'L';
        document.getElementById('edit_ang_nohp').value = btn.dataset.nohp || '';
        document.getElementById('edit_ang_dusun').value = btn.dataset.dusun || '';
        document.getElementById('edit_ang_rw').value = btn.dataset.rw || '';
        document.getElementById('edit_ang_rt').value = btn.dataset.rt || '';
        document.getElementById('edit_ang_tgl').value = btn.dataset.tgl || '';
        document.getElementById('edit_ang_status').value = btn.dataset.status || 'aktif';
        openModal('modalEditAnggota');
    }

    function openEditJenisSimpanan(btn) {
        document.getElementById('edit_js_id').value = btn.dataset.id || '';
        document.getElementById('edit_js_kode').value = btn.dataset.kode || '';
        document.getElementById('edit_js_nama').value = btn.dataset.nama || '';
        document.getElementById('edit_js_nominal').value = parseFloat(btn.dataset.nominal || '0');
        document.getElementById('edit_js_ket').value = btn.dataset.keterangan || '';
        openModal('modalEditJenisSimpanan');
    }

    function openEditPinjaman(btn) {
        document.getElementById('edit_pj_id').value = btn.dataset.id || '';
        document.getElementById('edit_pj_label').textContent = `${btn.dataset.nomor} — ${btn.dataset.nama}`;
        document.getElementById('edit_pj_jumlah').value = parseFloat(btn.dataset.jumlah || '0');
        document.getElementById('edit_pj_tenor').value = btn.dataset.tenor || '6';
        document.getElementById('edit_pj_keperluan').value = btn.dataset.keperluan || '';
        openModal('modalEditPinjaman');
    }

    function openEditProduk(btn) {
        document.getElementById('edit_prd_id').value = btn.dataset.id || '';
        document.getElementById('edit_prd_kode').value = btn.dataset.kode || '';
        document.getElementById('edit_prd_nama').value = btn.dataset.nama || '';
        document.getElementById('edit_prd_kategori').value = btn.dataset.kategori || 'Sembako';
        document.getElementById('edit_prd_satuan').value = btn.dataset.satuan || '';
        document.getElementById('edit_prd_harga').value = parseFloat(btn.dataset.harga || '0');
        document.getElementById('edit_prd_stok').value = btn.dataset.stok || '0';
        openModal('modalEditProduk');
    }

    function openEditPengurus(btn) {
        document.getElementById('edit_pg_id').value = btn.dataset.id || '';
        document.getElementById('edit_pg_nip').value = btn.dataset.nip || '';
        document.getElementById('edit_pg_nama').value = btn.dataset.nama || '';
        document.getElementById('edit_pg_jabatan').value = btn.dataset.jabatan || 'Bendahara';
        document.getElementById('edit_pg_username').value = btn.dataset.username || '';
        document.getElementById('edit_pg_password').value = '';
        document.getElementById('edit_pg_nohp').value = btn.dataset.nohp || '';
        document.getElementById('edit_pg_status').value = btn.dataset.status || '1';
        openModal('modalEditPengurus');
    }

    /**
     * Sinkronisasi otomatis nominal & opsi mutasi pada form Simpanan
     */
    function syncSimpananForm() {
        const jenisSelect = document.getElementById('simpanan_jenis');
        const mutasiSelect = document.getElementById('simpanan_mutasi');
        const nominalInput = document.getElementById('simpanan_nominal');
        const hintEl = document.getElementById('simpanan_hint');
        if (!jenisSelect || !mutasiSelect || !nominalInput) return;

        const opt = jenisSelect.options[jenisSelect.selectedIndex];
        const kode = opt?.dataset?.kode || '';
        const nominalBaku = parseFloat(opt?.dataset?.nominal || '0');
        const tarikOpt = mutasiSelect.querySelector('option[value="tarik"]');

        if (kode === 'SP' || kode === 'SW') {
            mutasiSelect.value = 'setor';
            if (tarikOpt) tarikOpt.disabled = true;
            if (nominalBaku > 0) {
                nominalInput.value = nominalBaku;
                nominalInput.readOnly = true;
                nominalInput.classList.add('bg-slate-100');
                if (hintEl) hintEl.textContent = `Nominal baku ${kode}: Rp ${nominalBaku.toLocaleString('id-ID')} (hanya setor).`;
            }
        } else {
            if (tarikOpt) tarikOpt.disabled = false;
            nominalInput.readOnly = false;
            nominalInput.classList.remove('bg-slate-100');
            if (hintEl) hintEl.textContent = 'Simpanan Sukarela dapat disetor maupun ditarik sesuai saldo.';
        }
    }

    /**
     * Kalkulasi estimasi total belanja real-time di modal Kasir Sembako
     */
    function updateKasirTotal() {
        const preview = document.getElementById('kasirTotalPreview');
        if (!preview) return;
        let total = 0;
        document.querySelectorAll('#cartItems .cart-row').forEach(row => {
            const sel = row.querySelector('select[name="id_produk[]"]');
            const qtyInput = row.querySelector('input[name="qty[]"]');
            const harga = parseFloat(sel?.options[sel.selectedIndex]?.dataset?.harga || '0');
            const qty = parseInt(qtyInput?.value || '0', 10);
            if (harga > 0 && qty > 0) total += harga * qty;
        });
        preview.textContent = 'Rp ' + total.toLocaleString('id-ID');
    }

    /**
     * Toast Notifikasi, Modal Konfirmasi Kustom, & Guard Double-Submit
     */
    (() => {
        const host = document.getElementById('toastHost');
        const showToast = (title, message, kind = 'success') => {
            const styles = {
                success: 'border-emerald-500 text-emerald-800',
                danger: 'border-red-500 text-red-800',
                info: 'border-blue-500 text-blue-800'
            };
            const icons = {
                success: 'fa-circle-check',
                danger: 'fa-circle-xmark',
                info: 'fa-circle-info'
            };
            const toast = document.createElement('div');
            toast.className = `toast bg-white border-l-4 ${styles[kind] || styles.info} rounded-xl shadow-xl p-4 flex gap-3`;
            const icon = document.createElement('i');
            icon.className = `fa-solid ${icons[kind] || icons.info} text-lg mt-0.5 shrink-0`;
            const body = document.createElement('div');
            body.className = 'min-w-0 flex-1';
            const heading = document.createElement('p');
            heading.className = 'font-bold text-sm';
            heading.textContent = title;
            const copy = document.createElement('p');
            copy.className = 'text-sm text-slate-600 mt-0.5 break-words';
            copy.textContent = message;
            body.append(heading, copy);
            toast.append(icon, body);
            host.append(toast);
            window.setTimeout(() => {
                toast.style.opacity = '0';
                toast.style.transform = 'translateY(-8px)';
                window.setTimeout(() => toast.remove(), 220);
            }, 4800);
        };

        // Toast otomatis dari flash server
        const flash = document.getElementById('serverFlash');
        if (flash) {
            const isSuccess = flash.className.includes('emerald');
            const isWarning = flash.className.includes('amber');
            const message = flash.querySelector('p.text-sm:last-child')?.textContent || flash.textContent.trim();
            showToast(
                isSuccess ? 'Berhasil' : (isWarning ? 'Perhatian' : 'Gagal'),
                message,
                isSuccess ? 'success' : (isWarning ? 'info' : 'danger')
            );
        }

        // Toast eksekusi filter DQL di Dashboard
        const params = new URLSearchParams(window.location.search);
        if (params.has('min_saldo') && params.get('tab') === 'dashboard') {
            const rows = <?= (int)count($dqlRekapWilayah) ?>;
            const duration = <?= json_encode(number_format($dqlFilterDurationMs, 2, ',', '.')) ?>;
            const queryError = <?= json_encode($dqlFilterError, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
            if (queryError) {
                showToast('Query DQL gagal', queryError, 'danger');
            } else {
                showToast('Query DQL berhasil dieksekusi', `${rows} baris ditemukan • HAVING ≥ Rp ${params.get('min_saldo')} • ${duration} ms`, 'success');
            }
        }

        const confirmMsgEl = document.getElementById('confirmMessage');
        const btnCancel = document.getElementById('btnConfirmCancel');
        const btnOk = document.getElementById('btnConfirmOk');

        const lockSubmitButton = (form, submitter) => {
            const button = submitter || form.querySelector('button[type="submit"], button:not([type])');
            if (button && !button.disabled) {
                if (button.name && button.value) {
                    const hidden = document.createElement('input');
                    hidden.type = 'hidden';
                    hidden.name = button.name;
                    hidden.value = button.value;
                    form.append(hidden);
                }
                button.disabled = true;
                button.innerHTML = '<i class="fa-solid fa-spinner fa-spin mr-1"></i> Memproses...';
            }
        };

        btnCancel?.addEventListener('click', () => {
            closeModal('modalConfirm');
        });

        btnOk?.addEventListener('click', () => {
            if (!pendingConfirmForm) return;
            const formToRun = pendingConfirmForm;
            pendingConfirmForm = null;
            formToRun.dataset.confirmed = 'true';
            closeModal('modalConfirm');
            lockSubmitButton(formToRun, null);
            formToRun.submit();
        });

        // Event delegation agar form di seluruh halaman DataTables tetap tertangani
        document.addEventListener('submit', (event) => {
            const form = event.target;
            if (!(form instanceof HTMLFormElement) || form.method.toUpperCase() !== 'POST') return;
            if (event.defaultPrevented) return;

            const confirmText = form.dataset.confirm;
            if (confirmText && form.dataset.confirmed !== 'true') {
                event.preventDefault();
                pendingConfirmForm = form;
                if (confirmMsgEl) confirmMsgEl.textContent = confirmText;
                openModal('modalConfirm');
                return;
            }
            lockSubmitButton(form, event.submitter);
        });
    })();
</script>
</body>
</html>