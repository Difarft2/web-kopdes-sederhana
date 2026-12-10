<?php
require_once 'koneksi.php';

$allowedTabs = ['dashboard', 'anggota', 'simpanan', 'pinjaman', 'sembako', 'pengurus'];
$tab = $_GET['tab'] ?? 'dashboard';
if (!in_array($tab, $allowedTabs, true)) $tab = 'dashboard';
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
$anggotaList = $pdo->query("
    SELECT a.*,
        COALESCE((SELECT SUM(CASE WHEN jenis_mutasi='setor' THEN nominal ELSE -nominal END) FROM transaksi_simpanan WHERE id_anggota=a.id_anggota AND id_jenis_simpanan IN (1,2)), 0) AS saldo_pokok_wajib,
        COALESCE((SELECT SUM(CASE WHEN jenis_mutasi='setor' THEN nominal ELSE -nominal END) FROM transaksi_simpanan WHERE id_anggota=a.id_anggota AND id_jenis_simpanan = 3), 0) AS saldo_sukarela
    FROM anggota_desa a
    ORDER BY a.id_anggota ASC
")->fetchAll();
$pengurusList = $pdo->query("SELECT * FROM pengurus ORDER BY id_pengurus ASC")->fetchAll();
$activeOfficers = array_values(array_filter($pengurusList, fn($p) => (int)$p['status_aktif'] === 1));
$ketuaList = array_values(array_filter($activeOfficers, fn($p) => $p['jabatan'] === 'Ketua'));
$financeOfficers = array_values(array_filter($activeOfficers, fn($p) => in_array($p['jabatan'], ['Bendahara', 'Admin Simpan Pinjam'], true)));
$cashierList = array_values(array_filter($activeOfficers, fn($p) => $p['jabatan'] === 'Kasir Sembako'));
$jenisSimpananList = $pdo->query("SELECT * FROM jenis_simpanan")->fetchAll();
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
$dqlFilterExecuted = array_key_exists('min_saldo', $_GET);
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
    WHERE id_anggota IN (SELECT id_anggota FROM pengajuan_pinjaman WHERE status_pinjaman='aktif')
    ORDER BY nama_lengkap
")->fetchAll();

$dqlProdukPernahTerjual = $pdo->query("
    SELECT id_produk, kode_barang, nama_barang, stok
    FROM unit_usaha_sembako
    WHERE id_produk IN (SELECT DISTINCT id_produk FROM detail_transaksi_sembako)
    ORDER BY nama_barang
")->fetchAll();
$totalAnggotaAktif = $pdo->query("SELECT COUNT(*) FROM anggota_desa WHERE status_anggota='aktif'")->fetchColumn();
$totalDanaSimpanan = $pdo->query("SELECT COALESCE(SUM(CASE WHEN jenis_mutasi='setor' THEN nominal ELSE -nominal END),0) FROM transaksi_simpanan")->fetchColumn();
$totalPinjamanAktif = $pdo->query("SELECT COALESCE(SUM(sisa_tagihan),0) FROM pengajuan_pinjaman WHERE status_pinjaman='aktif'")->fetchColumn();
$totalOmzetSembako = $pdo->query("SELECT COALESCE(SUM(total_belanja),0) FROM transaksi_sembako")->fetchColumn();
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Koperasi Desa Merah Putih (KDMP)</title>
    
    <script src="https://cdn.tailwindcss.com"></script>
    
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    
    <link rel="stylesheet" href="https://cdn.datatables.net/1.13.7/css/jquery.dataTables.min.css">
    <style>
        :root { color-scheme: light; }
        body { background: #f4f6fb; font-family: Inter, ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif; }
        .bg-merah-putih { background: linear-gradient(125deg, #7f1d1d 0%, #b91c1c 52%, #dc2626 100%); }
        .page-shell { max-width: 1440px; }
        .panel { background: #fff; border: 1px solid #e8edf4; border-radius: 1.1rem; box-shadow: 0 8px 28px rgba(15, 23, 42, .045); }
        .metric-card { position: relative; overflow: hidden; transition: transform .18s ease, box-shadow .18s ease; }
        .metric-card:hover { transform: translateY(-2px); box-shadow: 0 14px 32px rgba(15, 23, 42, .09); }
        .metric-card:after { content: ""; position: absolute; width: 90px; height: 90px; right: -28px; bottom: -38px; border-radius: 999px; background: currentColor; opacity: .045; }
        nav a { transition: background .18s ease, color .18s ease, transform .18s ease; }
        nav a:hover { transform: translateY(-1px); }
        input, select, textarea { transition: border-color .15s ease, box-shadow .15s ease; }
        input:focus, select:focus, textarea:focus { outline: none; border-color: #dc2626 !important; box-shadow: 0 0 0 3px rgba(220, 38, 38, .12); }
        button { transition: transform .15s ease, filter .15s ease; }
        button:hover { filter: brightness(.97); }
        button:active { transform: scale(.98); }
        .dataTables_wrapper { color: #475569; font-size: .82rem; }
        .dataTables_wrapper .dataTables_filter input, .dataTables_wrapper .dataTables_length select { border: 1px solid #dbe2ea; border-radius: .65rem; padding: .45rem .7rem; background: #fff; }
        .dataTables_wrapper .dataTables_paginate .paginate_button { border-radius: .55rem !important; }
        table.dataTable { border-collapse: separate !important; border-spacing: 0; width: 100% !important; }
        table.dataTable thead th { background: #fff7f7; color: #991b1b; border-bottom: 1px solid #fee2e2 !important; font-size: .72rem; text-transform: uppercase; letter-spacing: .045em; }
        table.dataTable tbody tr:hover { background: #fffafa !important; }
        .toast { animation: toast-in .22s ease-out; }
        @keyframes toast-in { from { opacity: 0; transform: translateY(-10px); } to { opacity: 1; transform: translateY(0); } }
        @media (prefers-reduced-motion: reduce) { *, *:before, *:after { animation-duration: .01ms !important; transition-duration: .01ms !important; } }
    </style>
</head>
<body class="text-slate-800">


<header class="bg-merah-putih text-white shadow-lg sticky top-0 z-40 border-b-4 border-white">
    <div class="page-shell mx-auto px-4 py-4 flex flex-col md:flex-row items-center justify-between gap-4">
        <div class="flex items-center gap-3">
            <div class="w-12 h-12 rounded-full bg-white flex flex-col overflow-hidden border-2 border-amber-300 shadow">
                <div class="h-1/2 bg-red-600"></div>
                <div class="h-1/2 bg-white"></div>
            </div>
            <div>
                <h1 class="text-xl md:text-2xl font-extrabold tracking-wide">KOPERASI DESA MERAH PUTIH</h1>
                <p class="text-xs text-red-100">Sistem Informasi Simpanan, Pinjaman & Unit Usaha Sembako Desa</p>
            </div>
        </div>
        <div class="flex items-center gap-2 text-xs bg-red-900/50 px-3 py-2 rounded-lg border border-red-400/30">
            <i class="fa-solid fa-shield-halved text-amber-300"></i>
            <span>Mandiri • Gotong Royong • Sejahtera</span>
        </div>
    </div>

    
    <nav class="bg-white text-slate-700 shadow-sm">
        <div class="page-shell mx-auto px-4 flex overflow-x-auto space-x-1 py-2 text-sm font-semibold">
            <?php
            $menus = [
                'dashboard' => ['icon' => 'fa-chart-pie', 'label' => 'Dashboard & DQL Khusus'],
                'anggota'   => ['icon' => 'fa-users', 'label' => 'Anggota Desa'],
                'simpanan'  => ['icon' => 'fa-piggy-bank', 'label' => 'Simpanan'],
                'pinjaman'  => ['icon' => 'fa-hand-holding-dollar', 'label' => 'Pinjaman & Angsuran'],
                'sembako'   => ['icon' => 'fa-store', 'label' => 'Unit Usaha Sembako'],
                'pengurus'  => ['icon' => 'fa-user-tie', 'label' => 'Data Pengurus'],
            ];
            foreach ($menus as $key => $m):
                $active = ($tab === $key) ? 'bg-red-600 text-white shadow' : 'hover:bg-red-50 hover:text-red-700';
            ?>
                <a href="?tab=<?= $key ?>" class="px-4 py-2 rounded-lg whitespace-nowrap transition flex items-center gap-2 <?= $active ?>">
                    <i class="fa-solid <?= $m['icon'] ?>"></i> <?= $m['label'] ?>
                </a>
            <?php endforeach; ?>
        </div>
    </nav>
</header>

<main class="page-shell mx-auto px-4 py-7">

    
    <?php if ($flash): ?>
        <?php
        $bgFlash = $flash['tipe'] === 'success' ? 'bg-emerald-50 border-emerald-500 text-emerald-800' :
                  ($flash['tipe'] === 'warning' ? 'bg-amber-50 border-amber-500 text-amber-800' : 'bg-red-50 border-red-500 text-red-800');
        ?>
        <div id="serverFlash" role="status" aria-live="polite" class="mb-6 p-4 rounded-xl border shadow-sm flex items-center justify-between gap-4 <?= $bgFlash ?>">
            <div class="flex items-center gap-3 min-w-0">
                <i class="fa-solid <?= $flash['tipe'] === 'success' ? 'fa-circle-check' : ($flash['tipe'] === 'warning' ? 'fa-triangle-exclamation' : 'fa-circle-xmark') ?> text-xl"></i>
                <div class="min-w-0"><p class="font-bold text-sm"><?= $flash['tipe'] === 'success' ? 'Berhasil' : ($flash['tipe'] === 'warning' ? 'Perhatian' : 'Gagal') ?></p>
                <p class="text-sm"><?= htmlspecialchars($flash['pesan'], ENT_QUOTES, 'UTF-8') ?></p></div>
            </div>
            <button type="button" onclick="this.parentElement.remove()" aria-label="Tutup notifikasi" class="text-sm font-bold opacity-60 hover:opacity-100">✕</button>
        </div>
    <?php endif; ?>

    
    
    
    <?php if ($tab === 'dashboard'): ?>
        <section class="panel p-5 mb-6 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
            <div><p class="text-xs font-bold uppercase tracking-widest text-red-600">Ringkasan Sistem</p><h2 class="text-2xl font-extrabold text-slate-900 mt-1">Dashboard Koperasi</h2><p class="text-sm text-slate-500 mt-1">Pantau anggota, simpanan, pinjaman, dan aktivitas unit usaha dalam satu tempat.</p></div>
            <div class="flex items-center gap-2 text-xs font-semibold text-emerald-700 bg-emerald-50 border border-emerald-100 rounded-full px-3 py-2"><span class="w-2 h-2 rounded-full bg-emerald-500"></span> Database terhubung</div>
        </section>
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-5 mb-8">
            <div class="metric-card bg-white p-5 rounded-2xl shadow-sm border border-slate-100 border-t-4 border-red-600">
                <p class="text-xs font-bold uppercase text-slate-400">Anggota Desa Aktif</p>
                <div class="flex items-center justify-between mt-2">
                    <h2 class="text-3xl font-extrabold text-slate-800"><?= $totalAnggotaAktif ?> <span class="text-sm font-normal text-slate-500">Warga</span></h2>
                    <span class="p-3 bg-red-100 text-red-600 rounded-xl"><i class="fa-solid fa-users text-xl"></i></span>
                </div>
            </div>
            <div class="metric-card bg-white p-5 rounded-2xl shadow-sm border border-slate-100 border-t-4 border-emerald-600">
                <p class="text-xs font-bold uppercase text-slate-400">Total Saldo Simpanan</p>
                <div class="flex items-center justify-between mt-2">
                    <h2 class="text-2xl font-extrabold text-emerald-700"><?= rupiah($totalDanaSimpanan) ?></h2>
                    <span class="p-3 bg-emerald-100 text-emerald-600 rounded-xl"><i class="fa-solid fa-vault text-xl"></i></span>
                </div>
            </div>
            <div class="metric-card bg-white p-5 rounded-2xl shadow-sm border border-slate-100 border-t-4 border-amber-500">
                <p class="text-xs font-bold uppercase text-slate-400">Sisa Piutang Pinjaman</p>
                <div class="flex items-center justify-between mt-2">
                    <h2 class="text-2xl font-extrabold text-amber-700"><?= rupiah($totalPinjamanAktif) ?></h2>
                    <span class="p-3 bg-amber-100 text-amber-600 rounded-xl"><i class="fa-solid fa-hand-holding-dollar text-xl"></i></span>
                </div>
            </div>
            <div class="metric-card bg-white p-5 rounded-2xl shadow-sm border border-slate-100 border-t-4 border-rose-600">
                <p class="text-xs font-bold uppercase text-slate-400">Omzet Unit Sembako</p>
                <div class="flex items-center justify-between mt-2">
                    <h2 class="text-2xl font-extrabold text-rose-700"><?= rupiah($totalOmzetSembako) ?></h2>
                    <span class="p-3 bg-rose-100 text-rose-600 rounded-xl"><i class="fa-solid fa-basket-shopping text-xl"></i></span>
                </div>
            </div>
        </div>

        
        <div class="bg-white rounded-2xl shadow-sm border border-red-100 p-6 mb-8">
            <h3 class="text-lg font-bold text-red-700 mb-3 flex items-center gap-2">
                <i class="fa-solid fa-scale-balanced"></i> Aturan Bisnis Koperasi Desa Merah Putih (Terintegrasi Sistem)
            </h3>
            <div class="grid md:grid-cols-3 gap-4 text-sm">
                <div class="p-4 bg-red-50/70 rounded-xl border border-red-100">
                    <span class="font-bold text-red-800 block mb-1">1. Keanggotaan Wajib</span>
                    Warga desa wajib terdaftar sebagai anggota berstatus <b>Aktif</b> untuk dapat mengakses layanan simpan pinjam maupun belanja di unit sembako.
                </div>
                <div class="p-4 bg-red-50/70 rounded-xl border border-red-100">
                    <span class="font-bold text-red-800 block mb-1">2. Angsuran Bertahap</span>
                    Satu pengajuan pinjaman dicicil melalui beberapa transaksi angsuran yang secara otomatis memangkas sisa tagihan hingga lunas.
                </div>
                <div class="p-4 bg-red-50/70 rounded-xl border border-red-100">
                    <span class="font-bold text-red-800 block mb-1">3. Plafon & Bunga Berbasis Simpanan</span>
                    Batas maksimal pinjaman adalah <b>3x Saldo Simpanan Pokok + Wajib</b>, dengan suku bunga menurun semakin besar saldo simpanannya.
                </div>
            </div>
        </div>

        
        <div class="grid lg:grid-cols-2 gap-6">
            
            <div class="bg-white rounded-2xl shadow-sm border border-slate-200 p-6">
                <div class="flex items-start justify-between mb-4">
                    <div>
                        <div class="panel px-5 py-4 mb-6 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                <div class="flex items-center gap-3"><span class="w-10 h-10 rounded-xl bg-blue-50 text-blue-700 grid place-items-center"><i class="fa-solid fa-database"></i></span><div><p class="font-bold text-slate-800">Status Eksekusi Query DQL</p><p class="text-xs text-slate-500">Query laporan dijalankan saat dashboard dimuat.</p></div></div>
                <div class="flex flex-wrap gap-2 text-xs"><?php if ($dqlFilterError): ?><span class="rounded-full bg-red-50 text-red-700 px-3 py-1.5 font-bold"><i class="fa-solid fa-circle-xmark mr-1"></i> Query gagal</span><?php else: ?><span class="rounded-full bg-emerald-50 text-emerald-700 px-3 py-1.5 font-bold"><i class="fa-solid fa-check mr-1"></i> Query berhasil</span><?php endif; ?><span class="rounded-full bg-slate-100 text-slate-600 px-3 py-1.5">Filter menghasilkan <?= count($dqlRekapWilayah) ?> baris</span><span class="rounded-full bg-slate-100 text-slate-600 px-3 py-1.5"><?= number_format($dqlFilterDurationMs, 2, ',', '.') ?> ms</span></div>
            </div>
            <span class="text-xs font-bold uppercase tracking-wider px-2.5 py-1 rounded bg-red-100 text-red-700">DQL Wajib #1 • Subquery AVG</span>
                        <h3 class="text-lg font-bold text-slate-800 mt-2">Anggota dengan Pinjaman Aktif di Atas Rata-Rata</h3>
                        <p class="text-xs text-slate-500 mt-1">Rata-rata pinjaman aktif saat ini: <strong class="text-red-600"><?= rupiah($rataRataPinjaman) ?></strong></p>
                    </div>
                </div>
                <div class="overflow-x-auto">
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
                            <tr class="hover:bg-slate-50">
                                <td class="p-3 font-semibold text-red-700"><?= htmlspecialchars($row['nomor_anggota'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td class="p-3 font-medium"><?= htmlspecialchars($row['nama_lengkap'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td class="p-3 text-xs"><?= htmlspecialchars($row['dusun'] . ' / ' . $row['rw'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td class="p-3 font-bold text-slate-800"><?= rupiah($row['jumlah_pinjaman']) ?></td>
                                <td class="p-3 text-amber-700 font-semibold"><?= rupiah($row['sisa_tagihan']) ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            
            <div class="bg-white rounded-2xl shadow-sm border border-slate-200 p-6">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 mb-4">
                    <div>
                        <span class="text-xs font-bold uppercase tracking-wider px-2.5 py-1 rounded bg-red-100 text-red-700">DQL Wajib #2 • GROUP BY & HAVING</span>
                        <h3 class="text-lg font-bold text-slate-800 mt-2">Rekapitulasi Total Simpanan per Dusun / RW / RT</h3>
                    </div>
                    <form method="GET" class="flex items-center gap-1 text-xs">
                        <input type="hidden" name="tab" value="dashboard">
                        <label class="text-slate-500">Filter HAVING ≥</label>
                        <input type="number" name="min_saldo" value="<?= $minSaldoFilter ?>" step="50000" class="w-28 border rounded px-2 py-1">
                        <button type="submit" class="bg-red-600 text-white px-3 py-2 rounded-lg font-semibold hover:bg-red-700"><i class="fa-solid fa-play mr-1"></i> Jalankan Query</button>
                    </form>
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full text-sm text-left datatable">
                        <thead>
                            <tr>
                                <th class="p-3">Dusun</th>
                                <th class="p-3">RW</th>
                                <th class="p-3">RT</th>
                                <th class="p-3">Jml Penabung</th>
                                <th class="p-3">Total Simpanan</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y">
                            <?php foreach ($dqlRekapWilayah as $wil): ?>
                            <tr class="hover:bg-slate-50">
                                <td class="p-3 font-semibold"><?= htmlspecialchars($wil['dusun'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td class="p-3"><?= htmlspecialchars($wil['rw'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td class="p-3"><?= htmlspecialchars($wil['rt'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td class="p-3"><?= $wil['jumlah_anggota'] ?> Orang</td>
                                <td class="p-3 font-bold text-emerald-700"><?= rupiah($wil['total_simpanan_wilayah']) ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    <?php endif; ?>

        <?php if ($tab === 'dashboard'): ?>
        <div class="grid lg:grid-cols-2 gap-6 mt-6">
            <section class="panel p-5">
                <div class="flex items-center justify-between gap-2 mb-3"><h3 class="font-bold text-slate-800">DQL: RIGHT JOIN — Produk dan Penjualan</h3><span class="text-xs bg-slate-100 rounded-full px-2 py-1"><?= count($dqlProdukTerjual) ?> baris</span></div>
                <div class="overflow-x-auto"><table class="w-full text-xs"><thead><tr><th class="text-left p-2">Produk</th><th class="text-right p-2">Terjual</th><th class="text-right p-2">Omzet</th></tr></thead><tbody>
                <?php foreach ($dqlProdukTerjual as $item): ?><tr class="border-t"><td class="p-2"><?= htmlspecialchars($item['nama_barang'], ENT_QUOTES, 'UTF-8') ?></td><td class="p-2 text-right"><?= (int)$item['total_terjual'] ?></td><td class="p-2 text-right"><?= rupiah($item['omzet_produk']) ?></td></tr><?php endforeach; ?>
                </tbody></table></div>
            </section>
            <section class="panel p-5">
                <div class="flex items-center justify-between gap-2 mb-3"><h3 class="font-bold text-slate-800">DQL: Single-Row Subquery — Harga di Atas Rata-rata</h3><span class="text-xs bg-slate-100 rounded-full px-2 py-1"><?= count($dqlProdukDiatasHargaRata) ?> baris</span></div>
                <?php foreach ($dqlProdukDiatasHargaRata as $item): ?><div class="flex justify-between gap-3 border-t py-2 text-xs"><span><?= htmlspecialchars($item['nama_barang'], ENT_QUOTES, 'UTF-8') ?></span><strong><?= rupiah($item['harga_anggota']) ?></strong></div><?php endforeach; ?>
            </section>
            <section class="panel p-5">
                <div class="flex items-center justify-between gap-2 mb-3"><h3 class="font-bold text-slate-800">DQL: Multiple-Row Subquery — Anggota dengan Pinjaman Aktif</h3><span class="text-xs bg-slate-100 rounded-full px-2 py-1"><?= count($dqlAnggotaPinjamanAktif) ?> baris</span></div>
                <?php foreach ($dqlAnggotaPinjamanAktif as $item): ?><div class="border-t py-2 text-xs"><?= htmlspecialchars($item['nomor_anggota'] . ' — ' . $item['nama_lengkap'] . ' (' . $item['dusun'] . ')', ENT_QUOTES, 'UTF-8') ?></div><?php endforeach; ?>
            </section>
            <section class="panel p-5">
                <div class="flex items-center justify-between gap-2 mb-3"><h3 class="font-bold text-slate-800">DQL: Multiple-Row Subquery — Produk Pernah Terjual</h3><span class="text-xs bg-slate-100 rounded-full px-2 py-1"><?= count($dqlProdukPernahTerjual) ?> baris</span></div>
                <?php foreach ($dqlProdukPernahTerjual as $item): ?><div class="border-t py-2 text-xs"><?= htmlspecialchars($item['kode_barang'] . ' — ' . $item['nama_barang'], ENT_QUOTES, 'UTF-8') ?></div><?php endforeach; ?>
            </section>
        </div>
        <?php endif; ?>

    
    
    
    <?php if ($tab === 'anggota'): ?>
        <div class="bg-white rounded-2xl shadow-sm border border-slate-200 p-6">
            <div class="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4 mb-6">
                <div>
                    <h2 class="text-xl font-bold text-slate-800">Daftar Anggota Koperasi Desa</h2>
                    <p class="text-xs text-slate-500">Klik header kolom tabel untuk mengurutkan (sortir) berdasarkan nama, dusun, atau saldo.</p>
                </div>
                <button onclick="document.getElementById('modalTambahAnggota').classList.remove('hidden')" class="bg-red-600 hover:bg-red-700 text-white px-4 py-2.5 rounded-xl text-sm font-semibold shadow flex items-center gap-2">
                    <i class="fa-solid fa-user-plus"></i> Tambah Anggota Baru
                </button>
            </div>

            <div class="overflow-x-auto">
                <table class="w-full text-sm text-left datatable">
                    <thead>
                        <tr>
                            <th class="p-3">No. Anggota</th>
                            <th class="p-3">NIK</th>
                            <th class="p-3">Nama Lengkap</th>
                            <th class="p-3">L/P</th>
                            <th class="p-3">Alamat (Dusun/RW/RT)</th>
                            <th class="p-3">Saldo Pokok+Wajib</th>
                            <th class="p-3">Plafon Pinjaman (3x)</th>
                            <th class="p-3">Status</th>
                            <th class="p-3 text-center">Aksi</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        <?php foreach ($anggotaList as $a): ?>
                        <tr class="hover:bg-slate-50">
                            <td class="p-3 font-bold text-red-700"><?= htmlspecialchars($a['nomor_anggota'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="p-3 font-mono text-xs"><?= htmlspecialchars($a['nik'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="p-3 font-semibold"><?= htmlspecialchars($a['nama_lengkap'], ENT_QUOTES, 'UTF-8') ?><br><span class="text-xs text-slate-400"><?= htmlspecialchars($a['no_hp'], ENT_QUOTES, 'UTF-8') ?></span></td>
                            <td class="p-3"><?= $a['jenis_kelamin'] ?></td>
                            <td class="p-3"><?= htmlspecialchars("{$a['dusun']}, {$a['rw']}/{$a['rt']}", ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="p-3 font-semibold text-emerald-700"><?= rupiah($a['saldo_pokok_wajib']) ?></td>
                            <td class="p-3 font-semibold text-blue-700"><?= rupiah($a['saldo_pokok_wajib'] * 3) ?></td>
                            <td class="p-3">
                                <span class="px-2.5 py-1 rounded-full text-xs font-bold <?= $a['status_anggota']==='aktif' ? 'bg-emerald-100 text-emerald-700' : 'bg-slate-200 text-slate-600' ?>">
                                    <?= strtoupper($a['status_anggota']) ?>
                                </span>
                            </td>
                            <td class="p-3 text-center whitespace-nowrap space-x-1">
                                <form action="proses.php" method="POST" class="inline">
                                    <?= csrfField() ?><input type="hidden" name="aksi" value="toggle_status_anggota"><input type="hidden" name="id" value="<?= (int)$a['id_anggota'] ?>">
                                    <button type="submit" title="Ubah Status Aktif/Nonaktif" class="px-2.5 py-1.5 bg-amber-100 text-amber-700 rounded-lg text-xs font-semibold">Status</button>
                                </form>
                                <form action="proses.php" method="POST" class="inline" onsubmit="return confirm('Hapus anggota hanya jika belum memiliki transaksi?')">
                                    <?= csrfField() ?><input type="hidden" name="aksi" value="hapus_anggota"><input type="hidden" name="id" value="<?= (int)$a['id_anggota'] ?>">
                                    <button type="submit" class="px-2.5 py-1.5 bg-red-100 text-red-700 rounded-lg text-xs font-semibold"><i class="fa-solid fa-trash"></i></button>
                                </form>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        
        <div id="modalTambahAnggota" class="hidden fixed inset-0 bg-black/50 z-50 flex items-center justify-center p-4">
            <div class="bg-white rounded-2xl max-w-lg w-full p-6 shadow-2xl">
                <div class="flex justify-between items-center border-b pb-3 mb-4">
                    <h3 class="text-lg font-bold text-red-700">Registrasi Anggota Desa Baru</h3>
                    <button onclick="document.getElementById('modalTambahAnggota').classList.add('hidden')" class="text-slate-400 hover:text-slate-700">✕</button>
                </div>
                <form action="proses.php" method="POST" class="space-y-3 text-sm">
                    <?= csrfField() ?>
                    <input type="hidden" name="aksi" value="tambah_anggota">
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="font-semibold block mb-1">Nomor Anggota</label>
                            <input type="text" name="nomor_anggota" value="KDMP-00<?= count($anggotaList)+1 ?>" required class="w-full border rounded-lg p-2">
                        </div>
                        <div>
                            <label class="font-semibold block mb-1">NIK (16 Digit)</label>
                            <input type="text" name="nik" maxlength="16" required placeholder="351501..." class="w-full border rounded-lg p-2">
                        </div>
                    </div>
                    <div>
                        <label class="font-semibold block mb-1">Nama Lengkap</label>
                        <input type="text" name="nama_lengkap" required class="w-full border rounded-lg p-2">
                    </div>
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="font-semibold block mb-1">Jenis Kelamin</label>
                            <select name="jenis_kelamin" class="w-full border rounded-lg p-2">
                                <option value="L">Laki-laki (L)</option>
                                <option value="P">Perempuan (P)</option>
                            </select>
                        </div>
                        <div>
                            <label class="font-semibold block mb-1">No. HP</label>
                            <input type="text" name="no_hp" placeholder="0812..." class="w-full border rounded-lg p-2">
                        </div>
                    </div>
                    <div class="grid grid-cols-3 gap-3">
                        <div>
                            <label class="font-semibold block mb-1">Dusun</label>
                            <input type="text" name="dusun" placeholder="Dusun Krajan" required class="w-full border rounded-lg p-2">
                        </div>
                        <div>
                            <label class="font-semibold block mb-1">RW</label>
                            <input type="text" name="rw" placeholder="RW 01" required class="w-full border rounded-lg p-2">
                        </div>
                        <div>
                            <label class="font-semibold block mb-1">RT</label>
                            <input type="text" name="rt" placeholder="RT 01" required class="w-full border rounded-lg p-2">
                        </div>
                    </div>
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="font-semibold block mb-1">Tanggal Daftar</label>
                            <input type="date" name="tanggal_daftar" value="<?= date('Y-m-d') ?>" required class="w-full border rounded-lg p-2">
                        </div>
                        <div>
                            <label class="font-semibold block mb-1">Status</label>
                            <select name="status_anggota" class="w-full border rounded-lg p-2">
                                <option value="aktif">Aktif</option>
                                <option value="nonaktif">Nonaktif</option>
                            </select>
                        </div>
                    </div>
                    <div class="pt-3 flex justify-end gap-2">
                        <button type="button" onclick="document.getElementById('modalTambahAnggota').classList.add('hidden')" class="px-4 py-2 rounded-lg border">Batal</button>
                        <button type="submit" class="px-4 py-2 rounded-lg bg-red-600 text-white font-semibold hover:bg-red-700">Simpan Anggota</button>
                    </div>
                </form>
            </div>
        </div>
    <?php endif; ?>

    
    
    
    <?php if ($tab === 'simpanan'): ?>
        
        <div class="grid md:grid-cols-3 gap-4 mb-6">
            <?php foreach ($jenisSimpananList as $js): ?>
            <div class="bg-white p-4 rounded-xl border-l-4 border-red-600 shadow-sm">
                <div class="flex justify-between items-center">
                    <span class="font-bold text-slate-800"><?= htmlspecialchars($js['nama_simpanan'], ENT_QUOTES, 'UTF-8') ?></span>
                    <span class="text-xs font-bold px-2 py-0.5 bg-red-100 text-red-700 rounded"><?= $js['kode_jenis'] ?></span>
                </div>
                <p class="text-lg font-extrabold text-red-600 mt-1"><?= $js['nominal_wajib'] > 0 ? rupiah($js['nominal_wajib']) : 'Nominal Bebas' ?></p>
                <p class="text-xs text-slate-500 mt-1"><?= htmlspecialchars($js['keterangan'], ENT_QUOTES, 'UTF-8') ?></p>
            </div>
            <?php endforeach; ?>
        </div>

        <div class="bg-white rounded-2xl shadow-sm border border-slate-200 p-6">
            <div class="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4 mb-6">
                <div>
                    <h2 class="text-xl font-bold text-slate-800">Riwayat Mutasi Simpanan Anggota</h2>
                    <p class="text-xs text-slate-500">Menampilkan seluruh transaksi setor & penarikan simpanan.</p>
                </div>
                <button onclick="document.getElementById('modalSimpanan').classList.remove('hidden')" class="bg-red-600 hover:bg-red-700 text-white px-4 py-2.5 rounded-xl text-sm font-semibold shadow flex items-center gap-2">
                    <i class="fa-solid fa-plus-minus"></i> Catat Setor / Tarik Simpanan
                </button>
            </div>

            <div class="overflow-x-auto">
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
                            <th class="p-3 text-center">Aksi</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        <?php foreach ($transaksiSimpananList as $ts): ?>
                        <tr class="hover:bg-slate-50">
                            <td class="p-3 font-mono font-bold text-xs"><?= htmlspecialchars($ts['kode_transaksi'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="p-3 text-xs"><?= date('d/m/Y H:i', strtotime($ts['tanggal_transaksi'])) ?></td>
                            <td class="p-3 font-semibold"><?= htmlspecialchars($ts['nama_lengkap'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="p-3"><?= htmlspecialchars($ts['nama_simpanan'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="p-3">
                                <span class="px-2 py-0.5 rounded text-xs font-bold uppercase <?= $ts['jenis_mutasi']==='setor' ? 'bg-emerald-100 text-emerald-700' : 'bg-rose-100 text-rose-700' ?>">
                                    <?= $ts['jenis_mutasi'] ?>
                                </span>
                            </td>
                            <td class="p-3 font-bold <?= $ts['jenis_mutasi']==='setor' ? 'text-emerald-700' : 'text-rose-700' ?>">
                                <?= ($ts['jenis_mutasi']==='setor' ? '+' : '-') . rupiah($ts['nominal']) ?>
                            </td>
                            <td class="p-3 text-xs text-slate-600"><?= htmlspecialchars($ts['keterangan'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="p-3 text-xs"><?= htmlspecialchars($ts['nama_pengurus'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="p-3 text-center">
                                <span class="px-2 py-1 text-xs text-slate-400">Riwayat dilindungi</span>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        
        <div id="modalSimpanan" class="hidden fixed inset-0 bg-black/50 z-50 flex items-center justify-center p-4">
            <div class="bg-white rounded-2xl max-w-md w-full p-6 shadow-2xl">
                <div class="flex justify-between items-center border-b pb-3 mb-4">
                    <h3 class="text-lg font-bold text-red-700">Transaksi Simpanan Anggota</h3>
                    <button onclick="document.getElementById('modalSimpanan').classList.add('hidden')" class="text-slate-400">✕</button>
                </div>
                <form action="proses.php" method="POST" class="space-y-3 text-sm">
                    <?= csrfField() ?>
                    <input type="hidden" name="aksi" value="tambah_simpanan">
                    <div>
                        <label class="font-semibold block mb-1">Pilih Anggota</label>
                        <select name="id_anggota" required class="w-full border rounded-lg p-2">
                            <?php foreach ($anggotaList as $a): if ($a['status_anggota'] === 'aktif'): ?>
                                <option value="<?= $a['id_anggota'] ?>"><?= $a['nomor_anggota'] ?> - <?= $a['nama_lengkap'] ?> (<?= strtoupper($a['status_anggota']) ?>)</option>
                            <?php endif; endforeach; ?>
                        </select>
                    </div>
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="font-semibold block mb-1">Jenis Simpanan</label>
                            <select name="id_jenis_simpanan" class="w-full border rounded-lg p-2">
                                <?php foreach ($jenisSimpananList as $js): ?>
                                    <option value="<?= $js['id_jenis_simpanan'] ?>"><?= $js['nama_simpanan'] ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label class="font-semibold block mb-1">Jenis Mutasi</label>
                            <select name="jenis_mutasi" class="w-full border rounded-lg p-2">
                                <option value="setor">Setor (+)</option>
                                <option value="tarik">Tarik (- Khusus Sukarela)</option>
                            </select>
                        </div>
                    </div>
                    <div>
                        <label class="font-semibold block mb-1">Nominal (Rp)</label>
                        <input type="number" name="nominal" min="1000" step="1000" required class="w-full border rounded-lg p-2">
                    </div>
                    <div>
                        <label class="font-semibold block mb-1">Pengurus Pencatat</label>
                        <select name="id_pengurus" class="w-full border rounded-lg p-2">
                            <?php foreach ($financeOfficers as $p): ?>
                                <option value="<?= $p['id_pengurus'] ?>"><?= htmlspecialchars($p['nama_pengurus'], ENT_QUOTES, 'UTF-8') ?> (<?= htmlspecialchars($p['jabatan'], ENT_QUOTES, 'UTF-8') ?>)</option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label class="font-semibold block mb-1">Keterangan</label>
                        <input type="text" name="keterangan" placeholder="Setoran rutin bulanan..." class="w-full border rounded-lg p-2">
                    </div>
                    <div class="pt-3 flex justify-end gap-2">
                        <button type="button" onclick="document.getElementById('modalSimpanan').classList.add('hidden')" class="px-4 py-2 rounded-lg border">Batal</button>
                        <button type="submit" class="px-4 py-2 rounded-lg bg-red-600 text-white font-semibold hover:bg-red-700">Simpan Transaksi</button>
                    </div>
                </form>
            </div>
        </div>
    <?php endif; ?>

    
    
    
    <?php if ($tab === 'pinjaman'): ?>
        
        <div class="bg-white rounded-2xl shadow-sm border border-slate-200 p-6 mb-8">
            <div class="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4 mb-6">
                <div>
                    <h2 class="text-xl font-bold text-slate-800">Data Pengajuan Pinjaman Anggota</h2>
                    <p class="text-xs text-slate-500">Plafon otomatis = 3x Saldo Simpanan Pokok & Wajib anggota saat pengajuan.</p>
                </div>
                <div class="flex gap-2">
                    <button onclick="document.getElementById('modalPinjaman').classList.remove('hidden')" class="bg-red-600 hover:bg-red-700 text-white px-4 py-2.5 rounded-xl text-sm font-semibold shadow flex items-center gap-2">
                        <i class="fa-solid fa-file-signature"></i> Ajukan Pinjaman Baru
                    </button>
                    <button onclick="document.getElementById('modalAngsuran').classList.remove('hidden')" class="bg-emerald-600 hover:bg-emerald-700 text-white px-4 py-2.5 rounded-xl text-sm font-semibold shadow flex items-center gap-2">
                        <i class="fa-solid fa-money-bill-wave"></i> Bayar Angsuran
                    </button>
                </div>
            </div>

            <div class="overflow-x-auto">
                <table class="w-full text-sm text-left datatable">
                    <thead>
                        <tr>
                            <th class="p-3">No. Pinjaman</th>
                            <th class="p-3">Anggota</th>
                            <th class="p-3">Plafon Maks</th>
                            <th class="p-3">Pinjaman Pokok</th>
                            <th class="p-3">Bunga & Tenor</th>
                            <th class="p-3">Total Tagihan</th>
                            <th class="p-3">Sisa Tagihan</th>
                            <th class="p-3">Status</th>
                            <th class="p-3 text-center">Aksi</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        <?php foreach ($pinjamanList as $pj): ?>
                        <tr class="hover:bg-slate-50">
                            <td class="p-3 font-bold text-red-700"><?= htmlspecialchars($pj['nomor_pinjaman'], ENT_QUOTES, 'UTF-8') ?><br><span class="text-xs text-slate-400"><?= $pj['tanggal_pengajuan'] ?></span></td>
                            <td class="p-3 font-semibold"><?= htmlspecialchars($pj['nama_lengkap'], ENT_QUOTES, 'UTF-8') ?><br><span class="text-xs text-slate-500"><?= htmlspecialchars($pj['keperluan'], ENT_QUOTES, 'UTF-8') ?></span></td>
                            <td class="p-3 text-xs text-slate-600"><?= rupiah($pj['batas_maksimal_pinjaman']) ?></td>
                            <td class="p-3 font-bold"><?= rupiah($pj['jumlah_pinjaman']) ?></td>
                            <td class="p-3 text-xs"><?= $pj['suku_bunga_persen'] ?>% / <?= $pj['tenor_bulan'] ?> Bln</td>
                            <td class="p-3 font-semibold"><?= rupiah($pj['total_tagihan']) ?></td>
                            <td class="p-3 font-extrabold text-amber-700"><?= rupiah($pj['sisa_tagihan']) ?></td>
                            <td class="p-3">
                                <span class="px-2.5 py-1 rounded-full text-xs font-bold uppercase <?= $pj['status_pinjaman']==='lunas' ? 'bg-emerald-100 text-emerald-700' : ($pj['status_pinjaman']==='ditolak' ? 'bg-red-100 text-red-700' : ($pj['status_pinjaman']==='diajukan' ? 'bg-blue-100 text-blue-700' : 'bg-amber-100 text-amber-800')) ?>">
                                    <?= $pj['status_pinjaman'] ?>
                                </span>
                            </td>
                            <td class="p-3 text-center">
                                <?php if ($pj['status_pinjaman'] === 'diajukan'): ?>
                                <form action="proses.php" method="POST" class="inline-flex flex-col gap-1">
                                    <?= csrfField() ?><input type="hidden" name="aksi" value="verifikasi_pinjaman"><input type="hidden" name="id_pinjaman" value="<?= (int)$pj['id_pinjaman'] ?>">
                                    <select name="id_pengurus" required class="border rounded p-1 text-xs"><option value="">Ketua</option><?php foreach ($ketuaList as $ketua): ?><option value="<?= (int)$ketua['id_pengurus'] ?>"><?= htmlspecialchars($ketua['nama_pengurus'], ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select>
                                    <button name="keputusan" value="aktif" class="px-2 py-1 bg-emerald-100 text-emerald-700 rounded text-xs">Setujui</button>
                                    <button name="keputusan" value="ditolak" class="px-2 py-1 bg-red-100 text-red-700 rounded text-xs">Tolak</button>
                                </form>
                                <?php else: ?><span class="text-xs text-slate-400">Riwayat dilindungi</span><?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        
        <div class="bg-white rounded-2xl shadow-sm border border-slate-200 p-6">
            <h3 class="text-lg font-bold text-slate-800 mb-4">Riwayat Pembayaran Angsuran Cicilan</h3>
            <div class="overflow-x-auto">
                <table class="w-full text-sm text-left datatable">
                    <thead>
                        <tr>
                            <th class="p-3">Kode Angsuran</th>
                            <th class="p-3">No. Pinjaman</th>
                            <th class="p-3">Anggota</th>
                            <th class="p-3">Cicilan Ke-</th>
                            <th class="p-3">Tanggal Bayar</th>
                            <th class="p-3">Pokok + Bunga</th>
                            <th class="p-3">Total Bayar</th>
                            <th class="p-3">Keterangan</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        <?php foreach ($angsuranList as $ang): ?>
                        <tr class="hover:bg-slate-50">
                            <td class="p-3 font-mono font-bold text-xs"><?= htmlspecialchars($ang['kode_angsuran'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="p-3 font-semibold text-red-700"><?= htmlspecialchars($ang['nomor_pinjaman'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="p-3"><?= htmlspecialchars($ang['nama_lengkap'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="p-3"><span class="px-2 py-0.5 bg-blue-100 text-blue-700 rounded font-bold text-xs">Ke-<?= $ang['angsuran_ke'] ?></span></td>
                            <td class="p-3 text-xs"><?= date('d/m/Y H:i', strtotime($ang['tanggal_bayar'])) ?></td>
                            <td class="p-3 text-xs"><?= rupiah($ang['bayar_pokok']) ?> + <?= rupiah($ang['bayar_bunga']) ?></td>
                            <td class="p-3 font-bold text-emerald-700"><?= rupiah($ang['total_bayar']) ?></td>
                            <td class="p-3 text-xs text-slate-500"><?= htmlspecialchars($ang['keterangan'], ENT_QUOTES, 'UTF-8') ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        
        <div id="modalPinjaman" class="hidden fixed inset-0 bg-black/50 z-50 flex items-center justify-center p-4">
            <div class="bg-white rounded-2xl max-w-md w-full p-6 shadow-2xl">
                <div class="flex justify-between items-center border-b pb-3 mb-4">
                    <h3 class="text-lg font-bold text-red-700">Form Pengajuan Pinjaman</h3>
                    <button onclick="document.getElementById('modalPinjaman').classList.add('hidden')" class="text-slate-400">✕</button>
                </div>
                <form action="proses.php" method="POST" class="space-y-3 text-sm">
                    <?= csrfField() ?>
                    <input type="hidden" name="aksi" value="tambah_pinjaman">
                    <div>
                        <label class="font-semibold block mb-1">Anggota Peminjam (Info Plafon Otomatis)</label>
                        <select name="id_anggota" required class="w-full border rounded-lg p-2">
                            <?php foreach ($anggotaList as $a): if ($a['status_anggota'] === 'aktif'): ?>
                                <option value="<?= $a['id_anggota'] ?>">
                                    <?= $a['nama_lengkap'] ?> (Maks Plafon: <?= rupiah($a['saldo_pokok_wajib']*3) ?>)
                                </option>
                            <?php endif; endforeach; ?>
                        </select>
                    </div>
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="font-semibold block mb-1">Jumlah Pinjaman (Rp)</label>
                            <input type="number" name="jumlah_pinjaman" min="100000" step="50000" required class="w-full border rounded-lg p-2">
                        </div>
                        <div>
                            <label class="font-semibold block mb-1">Tenor (Bulan)</label>
                            <input type="number" name="tenor_bulan" value="6" min="1" required class="w-full border rounded-lg p-2">
                        </div>
                    </div>
                    <div>
                        <label class="font-semibold block mb-1">Keperluan Usaha / Produktif</label>
                        <input type="text" name="keperluan" required placeholder="Contoh: Modal pupuk & benih" class="w-full border rounded-lg p-2">
                    </div>
                    <p class="text-xs text-slate-500">Pengajuan akan berstatus DIAJUKAN dan menunggu persetujuan Ketua.</p>
                    <div class="pt-3 flex justify-end gap-2">
                        <button type="button" onclick="document.getElementById('modalPinjaman').classList.add('hidden')" class="px-4 py-2 rounded-lg border">Batal</button>
                        <button type="submit" class="px-4 py-2 rounded-lg bg-red-600 text-white font-semibold hover:bg-red-700">Proses Pinjaman</button>
                    </div>
                </form>
            </div>
        </div>

        
        <div id="modalAngsuran" class="hidden fixed inset-0 bg-black/50 z-50 flex items-center justify-center p-4">
            <div class="bg-white rounded-2xl max-w-md w-full p-6 shadow-2xl">
                <div class="flex justify-between items-center border-b pb-3 mb-4">
                    <h3 class="text-lg font-bold text-emerald-700">Input Pembayaran Angsuran</h3>
                    <button onclick="document.getElementById('modalAngsuran').classList.add('hidden')" class="text-slate-400">✕</button>
                </div>
                <form action="proses.php" method="POST" class="space-y-3 text-sm">
                    <?= csrfField() ?>
                    <input type="hidden" name="aksi" value="tambah_angsuran">
                    <div>
                        <label class="font-semibold block mb-1">Pilih Pinjaman Aktif</label>
                        <select name="id_pinjaman" required class="w-full border rounded-lg p-2">
                            <?php foreach ($pinjamanList as $pj): if ($pj['status_pinjaman'] === 'aktif'): ?>
                                <option value="<?= $pj['id_pinjaman'] ?>">
                                    <?= $pj['nomor_pinjaman'] ?> - <?= $pj['nama_lengkap'] ?> (Sisa: <?= rupiah($pj['sisa_tagihan']) ?>)
                                </option>
                            <?php endif; endforeach; ?>
                        </select>
                    </div>
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="font-semibold block mb-1">Bayar Pokok (Rp)</label>
                            <input type="number" name="bayar_pokok" required class="w-full border rounded-lg p-2">
                        </div>
                        <div>
                            <label class="font-semibold block mb-1">Bayar Bunga (Rp)</label>
                            <input type="number" name="bayar_bunga" required class="w-full border rounded-lg p-2">
                        </div>
                    </div>
                    <div>
                        <label class="font-semibold block mb-1">Denda Keterlambatan (Rp)</label>
                        <input type="number" name="denda" value="0" class="w-full border rounded-lg p-2">
                    </div>
                    <div>
                        <label class="font-semibold block mb-1">Bendahara Penerima</label>
                        <select name="id_pengurus" class="w-full border rounded-lg p-2">
                            <?php foreach ($financeOfficers as $p): ?>
                                <option value="<?= $p['id_pengurus'] ?>"><?= htmlspecialchars($p['nama_pengurus'], ENT_QUOTES, 'UTF-8') ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label class="font-semibold block mb-1">Keterangan</label>
                        <input type="text" name="keterangan" placeholder="Cicilan bulanan..." class="w-full border rounded-lg p-2">
                    </div>
                    <div class="pt-3 flex justify-end gap-2">
                        <button type="button" onclick="document.getElementById('modalAngsuran').classList.add('hidden')" class="px-4 py-2 rounded-lg border">Batal</button>
                        <button type="submit" class="px-4 py-2 rounded-lg bg-emerald-600 text-white font-semibold hover:bg-emerald-700">Simpan Angsuran</button>
                    </div>
                </form>
            </div>
        </div>
    <?php endif; ?>

    
    
    
    <?php if ($tab === 'sembako'): ?>
        
        <div class="bg-white rounded-2xl shadow-sm border border-slate-200 p-6 mb-8">
            <div class="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4 mb-6">
                <div>
                    <h2 class="text-xl font-bold text-slate-800">Stok Barang Unit Usaha Sembako Desa</h2>
                    <p class="text-xs text-slate-500">Kelola katalog produk, tambah/kurangi stok gudang, atau catat transaksi belanja anggota.</p>
                </div>
                <div class="flex gap-2">
                    <button onclick="document.getElementById('modalProduk').classList.remove('hidden')" class="bg-red-600 hover:bg-red-700 text-white px-4 py-2.5 rounded-xl text-sm font-semibold shadow flex items-center gap-2">
                        <i class="fa-solid fa-box-open"></i> Tambah Produk Baru
                    </button>
                    <button onclick="document.getElementById('modalKasir').classList.remove('hidden')" class="bg-amber-600 hover:bg-amber-700 text-white px-4 py-2.5 rounded-xl text-sm font-semibold shadow flex items-center gap-2">
                        <i class="fa-solid fa-cart-shopping"></i> Kasir Belanja Anggota
                    </button>
                </div>
            </div>

            <div class="overflow-x-auto">
                <table class="w-full text-sm text-left datatable">
                    <thead>
                        <tr>
                            <th class="p-3">Kode Barang</th>
                            <th class="p-3">Nama Produk</th>
                            <th class="p-3">Kategori</th>
                            <th class="p-3">Harga Anggota</th>
                            <th class="p-3">Stok Tersedia</th>
                            <th class="p-3">Tambah / Kurangi Stok</th>
                            <th class="p-3 text-center">Hapus</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        <?php foreach ($produkList as $prd): ?>
                        <tr class="hover:bg-slate-50">
                            <td class="p-3 font-mono font-bold text-red-700"><?= htmlspecialchars($prd['kode_barang'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="p-3 font-semibold"><?= htmlspecialchars($prd['nama_barang'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="p-3"><span class="px-2 py-0.5 bg-slate-100 rounded text-xs"><?= htmlspecialchars($prd['kategori'], ENT_QUOTES, 'UTF-8') ?></span></td>
                            <td class="p-3 font-bold text-slate-800"><?= rupiah($prd['harga_anggota']) ?> / <?= htmlspecialchars($prd['satuan'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="p-3">
                                <span class="px-3 py-1 rounded-full text-xs font-extrabold <?= $prd['stok'] > 10 ? 'bg-emerald-100 text-emerald-700' : 'bg-red-100 text-red-700' ?>">
                                    <?= $prd['stok'] ?> <?= htmlspecialchars($prd['satuan'], ENT_QUOTES, 'UTF-8') ?>
                                </span>
                            </td>
                            <td class="p-3">
                                <form action="proses.php" method="POST" class="flex items-center gap-1">
                    <?= csrfField() ?>
                                    <input type="hidden" name="aksi" value="update_stok">
                                    <input type="hidden" name="id_produk" value="<?= $prd['id_produk'] ?>">
                                    <input type="number" name="jumlah" value="1" min="1" class="w-16 border rounded px-2 py-1 text-xs">
                                    <button type="submit" name="operasi" value="tambah" title="Tambah Stok" class="px-2.5 py-1 bg-emerald-600 text-white rounded text-xs font-bold hover:bg-emerald-700">+ Tambah</button>
                                    <button type="submit" name="operasi" value="kurang" title="Kurangi Stok" class="px-2.5 py-1 bg-amber-500 text-white rounded text-xs font-bold hover:bg-amber-600">- Kurang</button>
                                </form>
                            </td>
                            <td class="p-3 text-center">
                                <form action="proses.php" method="POST" class="inline" onsubmit="return confirm('Hapus produk jika belum pernah terjual?')">
                                    <?= csrfField() ?><input type="hidden" name="aksi" value="hapus_produk"><input type="hidden" name="id" value="<?= (int)$prd['id_produk'] ?>">
                                    <button type="submit" class="px-2.5 py-1.5 bg-red-100 text-red-700 rounded-lg text-xs"><i class="fa-solid fa-trash"></i></button>
                                </form>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        
        <div class="bg-white rounded-2xl shadow-sm border border-slate-200 p-6">
            <h3 class="text-lg font-bold text-slate-800 mb-4">Riwayat Belanja Unit Usaha Sembako</h3>
            <div class="overflow-x-auto">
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
                        <tr class="hover:bg-slate-50">
                            <td class="p-3 font-mono font-bold text-red-700"><?= htmlspecialchars($tsm['nomor_nota'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="p-3 text-xs"><?= date('d/m/Y H:i', strtotime($tsm['tanggal_belanja'])) ?></td>
                            <td class="p-3 font-semibold"><?= htmlspecialchars($tsm['nama_lengkap'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="p-3 text-xs"><?= htmlspecialchars($tsm['item_dibeli'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="p-3 font-bold text-emerald-700"><?= rupiah($tsm['total_belanja']) ?></td>
                            <td class="p-3"><span class="px-2 py-0.5 bg-blue-50 text-blue-700 rounded text-xs font-semibold"><?= htmlspecialchars($tsm['metode_pembayaran'], ENT_QUOTES, 'UTF-8') ?></span></td>
                            <td class="p-3 text-xs"><?= htmlspecialchars($tsm['nama_pengurus'], ENT_QUOTES, 'UTF-8') ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        
        <div id="modalProduk" class="hidden fixed inset-0 bg-black/50 z-50 flex items-center justify-center p-4">
            <div class="bg-white rounded-2xl max-w-md w-full p-6 shadow-2xl">
                <div class="flex justify-between items-center border-b pb-3 mb-4">
                    <h3 class="text-lg font-bold text-red-700">Tambah Produk Unit Usaha Baru</h3>
                    <button onclick="document.getElementById('modalProduk').classList.add('hidden')" class="text-slate-400">✕</button>
                </div>
                <form action="proses.php" method="POST" class="space-y-3 text-sm">
                    <?= csrfField() ?>
                    <input type="hidden" name="aksi" value="tambah_produk">
                    <div>
                        <label class="font-semibold block mb-1">Kode Barang</label>
                        <input type="text" name="kode_barang" value="SMB-00<?= count($produkList)+1 ?>" required class="w-full border rounded-lg p-2">
                    </div>
                    <div>
                        <label class="font-semibold block mb-1">Nama Barang</label>
                        <input type="text" name="nama_barang" required placeholder="Contoh: Pupuk Urea Bersubsidi 50 Kg" class="w-full border rounded-lg p-2">
                    </div>
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="font-semibold block mb-1">Kategori</label>
                            <select name="kategori" class="w-full border rounded-lg p-2">
                                <option value="Sembako">Sembako</option>
                                <option value="Kebutuhan Rumah Tangga">Kebutuhan Rumah Tangga</option>
                                <option value="Sarana Tani">Sarana Tani</option>
                            </select>
                        </div>
                        <div>
                            <label class="font-semibold block mb-1">Satuan</label>
                            <input type="text" name="satuan" placeholder="Kg / Sak / Liter" required class="w-full border rounded-lg p-2">
                        </div>
                    </div>
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="font-semibold block mb-1">Harga Anggota (Rp)</label>
                            <input type="number" name="harga_anggota" min="500" step="500" required class="w-full border rounded-lg p-2">
                        </div>
                        <div>
                            <label class="font-semibold block mb-1">Stok Awal</label>
                            <input type="number" name="stok" min="0" value="50" required class="w-full border rounded-lg p-2">
                        </div>
                    </div>
                    <div class="pt-3 flex justify-end gap-2">
                        <button type="button" onclick="document.getElementById('modalProduk').classList.add('hidden')" class="px-4 py-2 rounded-lg border">Batal</button>
                        <button type="submit" class="px-4 py-2 rounded-lg bg-red-600 text-white font-semibold hover:bg-red-700">Simpan Produk</button>
                    </div>
                </form>
            </div>
        </div>

        
        <div id="modalKasir" class="hidden fixed inset-0 bg-black/50 z-50 flex items-center justify-center p-4">
            <div class="bg-white rounded-2xl max-w-md w-full p-6 shadow-2xl">
                <div class="flex justify-between items-center border-b pb-3 mb-4">
                    <h3 class="text-lg font-bold text-amber-700">Transaksi Kasir Unit Sembako</h3>
                    <button onclick="document.getElementById('modalKasir').classList.add('hidden')" class="text-slate-400">✕</button>
                </div>
                <form action="proses.php" method="POST" class="space-y-3 text-sm">
                    <?= csrfField() ?>
                    <input type="hidden" name="aksi" value="transaksi_sembako">
                    <div>
                        <label class="font-semibold block mb-1">Anggota Pembeli (Wajib Aktif)</label>
                        <select name="id_anggota" required class="w-full border rounded-lg p-2">
                            <?php foreach ($anggotaList as $a): if ($a['status_anggota'] === 'aktif'): ?>
                                <option value="<?= $a['id_anggota'] ?>"><?= $a['nomor_anggota'] ?> - <?= $a['nama_lengkap'] ?> (Sukarela: <?= rupiah($a['saldo_sukarela']) ?>)</option>
                            <?php endif; endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label class="font-semibold block mb-1">Daftar Barang (maksimal 5 baris)</label>
                        <div id="cartItems" class="space-y-2">
                            <?php for ($i = 0; $i < 5; $i++): ?>
                            <div class="grid grid-cols-3 gap-2">
                                <select name="id_produk[]" class="col-span-2 border rounded-lg p-2" <?= $i === 0 ? 'required' : '' ?>>
                                    <option value="">Pilih produk<?= $i === 0 ? '' : ' (opsional)' ?></option>
                                    <?php foreach ($produkList as $prd): ?><option value="<?= (int)$prd['id_produk'] ?>"><?= htmlspecialchars($prd['nama_barang'], ENT_QUOTES, 'UTF-8') ?> - <?= rupiah($prd['harga_anggota']) ?> (Stok: <?= (int)$prd['stok'] ?>)</option><?php endforeach; ?>
                                </select>
                                <input type="number" name="qty[]" min="1" placeholder="Qty" class="border rounded-lg p-2" <?= $i === 0 ? 'required' : '' ?>>
                            </div>
                            <?php endfor; ?>
                        </div>
                    </div>
                    <div>
                        <label class="font-semibold block mb-1">Metode Pembayaran</label>
                        <select name="metode_pembayaran" required class="w-full border rounded-lg p-2">
                            <option value="Tunai">Tunai</option>
                            <option value="Potong Simpanan Sukarela">Potong Simpanan Sukarela</option>
                        </select>
                        <p class="text-xs text-amber-700 mt-1">Kredit Anggota dinonaktifkan sampai pencatatan piutang tersedia.</p>
                    </div>
                    <div>
                        <label class="font-semibold block mb-1">Kasir Bertugas</label>
                        <select name="id_pengurus" class="w-full border rounded-lg p-2">
                            <?php foreach ($cashierList as $p): ?>
                                <option value="<?= $p['id_pengurus'] ?>"><?= htmlspecialchars($p['nama_pengurus'], ENT_QUOTES, 'UTF-8') ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="pt-3 flex justify-end gap-2">
                        <button type="button" onclick="document.getElementById('modalKasir').classList.add('hidden')" class="px-4 py-2 rounded-lg border">Batal</button>
                        <button type="submit" class="px-4 py-2 rounded-lg bg-amber-600 text-white font-semibold hover:bg-amber-700">Proses Belanja</button>
                    </div>
                </form>
            </div>
        </div>
    <?php endif; ?>

    
    
    
    <?php if ($tab === 'pengurus'): ?>
        <div class="bg-white rounded-2xl shadow-sm border border-slate-200 p-6">
            <h2 class="text-xl font-bold text-slate-800 mb-4">Struktur Pengurus Koperasi Desa Merah Putih</h2>
            <div class="overflow-x-auto">
                <table class="w-full text-sm text-left datatable">
                    <thead>
                        <tr>
                            <th class="p-3">NIP Pengurus</th>
                            <th class="p-3">Nama Pengurus</th>
                            <th class="p-3">Jabatan</th>
                            <th class="p-3">Username</th>
                            <th class="p-3">No. HP</th>
                            <th class="p-3">Status</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        <?php foreach ($pengurusList as $pg): ?>
                        <tr class="hover:bg-slate-50">
                            <td class="p-3 font-bold text-red-700"><?= htmlspecialchars($pg['nip_pengurus'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="p-3 font-semibold"><?= htmlspecialchars($pg['nama_pengurus'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="p-3"><span class="px-2.5 py-1 bg-red-50 text-red-700 font-semibold rounded-lg text-xs"><?= htmlspecialchars($pg['jabatan'], ENT_QUOTES, 'UTF-8') ?></span></td>
                            <td class="p-3 font-mono text-xs"><?= htmlspecialchars($pg['username'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="p-3"><?= htmlspecialchars($pg['no_hp'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="p-3">
                                <span class="px-2.5 py-1 rounded-full text-xs font-bold <?= $pg['status_aktif'] ? 'bg-emerald-100 text-emerald-700' : 'bg-slate-200 text-slate-600' ?>">
                                    <?= $pg['status_aktif'] ? 'AKTIF' : 'NONAKTIF' ?>
                                </span>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endif; ?>

</main>

<footer class="page-shell mx-auto px-4 py-7 text-center text-xs text-slate-400 border-t mt-10">
    &copy; <?= date('Y') ?> Sistem Informasi Koperasi Desa Merah Putih • Dibangun sesuai struktur database <code>kopdes</code>
</footer>


<script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
<script src="https://cdn.datatables.net/1.13.7/js/jquery.dataTables.min.js"></script>
<script>
    if (window.jQuery && jQuery.fn && jQuery.fn.DataTable) {
      jQuery(function() {
        jQuery('.datatable').DataTable({
            language: {
                search: "Cari / Filter Data:",
                lengthMenu: "Tampilkan _MENU_ data",
                info: "Menampilkan _START_ sampai _END_ dari _TOTAL_ data",
                paginate: { first: "Awal", last: "Akhir", next: "Lanjut", previous: "Kembali" },
                zeroRecords: "Tidak ada data yang cocok ditemukan"
            },
            pageLength: 10
        });
      });
    }
</script>
<div id="toastHost" class="fixed top-5 right-5 z-[100] space-y-3 w-[min(92vw,390px)]" aria-live="polite" aria-atomic="true"></div>
<script>
(() => {
  const host = document.getElementById('toastHost');
  const showToast = (title, message, kind = 'success') => {
    const styles = { success: 'border-emerald-500 text-emerald-800', danger: 'border-red-500 text-red-800', info: 'border-blue-500 text-blue-800' };
    const icons = { success: 'fa-circle-check', danger: 'fa-circle-xmark', info: 'fa-circle-info' };
    const toast = document.createElement('div');
    toast.className = `toast bg-white border-l-4 ${styles[kind] || styles.info} rounded-xl shadow-xl p-4 flex gap-3`;
    const icon = document.createElement('i'); icon.className = `fa-solid ${icons[kind] || icons.info} text-lg mt-0.5`;
    const body = document.createElement('div'); body.className = 'min-w-0 flex-1';
    const heading = document.createElement('p'); heading.className = 'font-bold text-sm'; heading.textContent = title;
    const copy = document.createElement('p'); copy.className = 'text-sm text-slate-600 mt-0.5'; copy.textContent = message;
    body.append(heading, copy); toast.append(icon, body); host.append(toast);
    window.setTimeout(() => { toast.style.opacity = '0'; toast.style.transform = 'translateY(-8px)'; window.setTimeout(() => toast.remove(), 220); }, 4800);
  };
  const flash = document.getElementById('serverFlash');
  if (flash) {
    const isSuccess = flash.className.includes('emerald');
    const isWarning = flash.className.includes('amber');
    const message = flash.querySelector('p.text-sm:last-child')?.textContent || flash.textContent.trim();
    showToast(isSuccess ? 'Transaksi berhasil' : (isWarning ? 'Perhatian' : 'Transaksi gagal'), message, isSuccess ? 'success' : (isWarning ? 'info' : 'danger'));
  }
  const params = new URLSearchParams(window.location.search);
  if (params.has('min_saldo') && params.get('tab') === 'dashboard') {
    const rows = <?= (int)count($dqlRekapWilayah) ?>;
    const duration = <?= json_encode(number_format($dqlFilterDurationMs, 2, ',', '.')) ?>;
    const queryError = <?= json_encode($dqlFilterError, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
    if (queryError) showToast('Query DQL gagal', queryError, 'danger');
    else showToast('Query DQL berhasil dieksekusi', `${rows} baris ditemukan • ambang saldo Rp ${params.get('min_saldo')} • ${duration} ms`, 'success');
  }
  document.querySelectorAll('form[action="proses.php"]').forEach(form => {
    form.addEventListener('submit', (event) => {
      const button = event.submitter || form.querySelector('button[type="submit"], button:not([type])');
      if (button && !button.disabled) {
        if (button.name && button.value) {
          const submittedValue = document.createElement('input');
          submittedValue.type = 'hidden'; submittedValue.name = button.name; submittedValue.value = button.value;
          form.append(submittedValue);
        }
        button.disabled = true;
        button.innerHTML = '<i class="fa-solid fa-spinner fa-spin mr-1"></i> Memproses...';
      }
    });
  });
})();
</script>
</body>
</html>