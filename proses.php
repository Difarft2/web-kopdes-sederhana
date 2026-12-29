<?php
declare(strict_types=1);

/**
 * ============================================================================
 * HANDLER PROSES CRUD: SISTEM INFORMASI KOPERASI DESA MERAH PUTIH (KDMP)
 * File: proses.php
 * Fungsi: Menangani seluruh aksi tulis (Tambah, Edit, Verifikasi, Update Stok,
 *         Transaksi, dan Hapus) dengan proteksi CSRF, prepared statement PDO,
 *         validasi aturan bisnis, serta row locking (FOR UPDATE).
 * ============================================================================
 */

require_once 'koneksi.php';

/* ============================================================================
 * 1. FUNGSI BANTU VALIDASI & REDIRECT (POLA POST-REDIRECT-GET)
 * ============================================================================ */

/**
 * Simpan pesan flash ke session lalu arahkan kembali ke tab tujuan di index.php.
 */
function flashRedirect(string $type, string $message, string $tab): never
{
    $_SESSION['flash'] = ['tipe' => $type, 'pesan' => $message];
    header('Location: index.php?tab=' . urlencode($tab));
    exit;
}

/**
 * Validasi angka wajib bernilai lebih besar dari nol (> 0).
 */
function positiveAmount(mixed $value, string $label): float
{
    if (!is_numeric($value) || (float)$value <= 0) {
        throw new RuntimeException($label . ' harus lebih besar dari nol.');
    }
    return round((float)$value, 2);
}

/**
 * Validasi angka tidak boleh bernilai negatif (>= 0).
 */
function nonNegativeAmount(mixed $value, string $label): float
{
    if (!is_numeric($value) || (float)$value < 0) {
        throw new RuntimeException($label . ' tidak boleh bernilai negatif.');
    }
    return round((float)$value, 2);
}

/**
 * Validasi teks wajib diisi (tidak boleh kosong setelah trim).
 */
function requiredText(mixed $value, string $label): string
{
    $text = trim((string)($value ?? ''));
    if ($text === '') {
        throw new RuntimeException($label . ' wajib diisi.');
    }
    return $text;
}

/* ============================================================================
 * 2. PENJAGA METODE REQUEST & ROUTING AKSI CRUD
 * ============================================================================ */

$aksi = (string)($_POST['aksi'] ?? '');
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $aksi === '') {
    http_response_code(405);
    exit('Metode tidak diizinkan.');
}

try {
    verifyCsrf();

    /* ------------------------------------------------------------------------
     * MODUL A: ANGGOTA DESA (Tambah, Edit Biodata, Toggle Status, Hapus)
     * ------------------------------------------------------------------------ */
    if ($aksi === 'tambah_anggota') {
        $nomor = requiredText($_POST['nomor_anggota'] ?? '', 'Nomor anggota');
        $nik = preg_replace('/\D/', '', (string)($_POST['nik'] ?? ''));
        if (strlen($nik) !== 16) {
            throw new RuntimeException('NIK harus terdiri dari tepat 16 digit angka.');
        }
        $nama = requiredText($_POST['nama_lengkap'] ?? '', 'Nama lengkap');
        $gender = (string)($_POST['jenis_kelamin'] ?? '');
        if (!in_array($gender, ['L', 'P'], true)) {
            throw new RuntimeException('Jenis kelamin tidak valid.');
        }
        $dusun = requiredText($_POST['dusun'] ?? '', 'Dusun');
        $rw = requiredText($_POST['rw'] ?? '', 'RW');
        $rt = requiredText($_POST['rt'] ?? '', 'RT');
        $noHp = trim((string)($_POST['no_hp'] ?? ''));
        $tglDaftar = trim((string)($_POST['tanggal_daftar'] ?? date('Y-m-d')));
        $status = (string)($_POST['status_anggota'] ?? 'aktif');
        if (!in_array($status, ['aktif', 'nonaktif'], true)) {
            throw new RuntimeException('Status anggota tidak valid.');
        }

        $stmt = $pdo->prepare(
            'INSERT INTO anggota_desa (nomor_anggota, nik, nama_lengkap, jenis_kelamin, dusun, rw, rt, no_hp, tanggal_daftar, status_anggota)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$nomor, $nik, $nama, $gender, $dusun, $rw, $rt, $noHp !== '' ? $noHp : null, $tglDaftar, $status]);
        flashRedirect('success', "Anggota {$nama} ({$nomor}) berhasil didaftarkan.", 'anggota');
    }

    if ($aksi === 'edit_anggota') {
        $id = (int)($_POST['id_anggota'] ?? 0);
        $nomor = requiredText($_POST['nomor_anggota'] ?? '', 'Nomor anggota');
        $nik = preg_replace('/\D/', '', (string)($_POST['nik'] ?? ''));
        if (strlen($nik) !== 16) {
            throw new RuntimeException('NIK harus terdiri dari tepat 16 digit angka.');
        }
        $nama = requiredText($_POST['nama_lengkap'] ?? '', 'Nama lengkap');
        $gender = (string)($_POST['jenis_kelamin'] ?? '');
        if (!in_array($gender, ['L', 'P'], true)) {
            throw new RuntimeException('Jenis kelamin tidak valid.');
        }
        $dusun = requiredText($_POST['dusun'] ?? '', 'Dusun');
        $rw = requiredText($_POST['rw'] ?? '', 'RW');
        $rt = requiredText($_POST['rt'] ?? '', 'RT');
        $noHp = trim((string)($_POST['no_hp'] ?? ''));
        $tglDaftar = trim((string)($_POST['tanggal_daftar'] ?? date('Y-m-d')));
        $statusBaru = (string)($_POST['status_anggota'] ?? 'aktif');
        if (!in_array($statusBaru, ['aktif', 'nonaktif'], true)) {
            throw new RuntimeException('Status anggota tidak valid.');
        }

        $pdo->beginTransaction();
        $cek = $pdo->prepare('SELECT status_anggota FROM anggota_desa WHERE id_anggota = ? FOR UPDATE');
        $cek->execute([$id]);
        $statusLama = $cek->fetchColumn();
        if ($statusLama === false) {
            throw new RuntimeException('Data anggota tidak ditemukan.');
        }

        // Larang menonaktifkan anggota yang masih memiliki pinjaman aktif/diajukan
        if ($statusLama === 'aktif' && $statusBaru === 'nonaktif') {
            $cekPinjaman = $pdo->prepare("SELECT COUNT(*) FROM pengajuan_pinjaman WHERE id_anggota = ? AND status_pinjaman IN ('aktif','diajukan')");
            $cekPinjaman->execute([$id]);
            if ((int)$cekPinjaman->fetchColumn() > 0) {
                throw new RuntimeException('Anggota masih memiliki pinjaman aktif/diajukan sehingga status tidak dapat diubah ke nonaktif.');
            }
        }

        $stmt = $pdo->prepare(
            'UPDATE anggota_desa
             SET nomor_anggota = ?, nik = ?, nama_lengkap = ?, jenis_kelamin = ?, dusun = ?, rw = ?, rt = ?, no_hp = ?, tanggal_daftar = ?, status_anggota = ?
             WHERE id_anggota = ?'
        );
        $stmt->execute([$nomor, $nik, $nama, $gender, $dusun, $rw, $rt, $noHp !== '' ? $noHp : null, $tglDaftar, $statusBaru, $id]);
        $pdo->commit();
        flashRedirect('success', "Biodata anggota {$nama} berhasil diperbarui.", 'anggota');
    }

    if ($aksi === 'toggle_status_anggota') {
        $id = (int)($_POST['id'] ?? 0);
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT status_anggota FROM anggota_desa WHERE id_anggota = ? FOR UPDATE');
        $stmt->execute([$id]);
        $status = $stmt->fetchColumn();
        if ($status === false) {
            throw new RuntimeException('Anggota tidak ditemukan.');
        }
        if ($status === 'aktif') {
            $check = $pdo->prepare("SELECT COUNT(*) FROM pengajuan_pinjaman WHERE id_anggota = ? AND status_pinjaman IN ('aktif','diajukan')");
            $check->execute([$id]);
            if ((int)$check->fetchColumn() > 0) {
                throw new RuntimeException('Anggota masih memiliki pinjaman aktif atau pengajuan yang menunggu verifikasi dan tidak dapat dinonaktifkan.');
            }
        }
        $pdo->prepare("UPDATE anggota_desa SET status_anggota = IF(status_anggota='aktif','nonaktif','aktif') WHERE id_anggota = ?")->execute([$id]);
        $pdo->commit();
        flashRedirect('success', 'Status keanggotaan berhasil diperbarui.', 'anggota');
    }

    if ($aksi === 'hapus_anggota') {
        $id = (int)($_POST['id'] ?? 0);
        $stmt = $pdo->prepare(
            'SELECT (SELECT COUNT(*) FROM transaksi_simpanan WHERE id_anggota = ?)
                  + (SELECT COUNT(*) FROM pengajuan_pinjaman WHERE id_anggota = ?)
                  + (SELECT COUNT(*) FROM transaksi_sembako WHERE id_anggota = ?)'
        );
        $stmt->execute([$id, $id, $id]);
        if ((int)$stmt->fetchColumn() > 0) {
            throw new RuntimeException('Anggota memiliki riwayat transaksi. Gunakan tombol Nonaktifkan, bukan hapus permanen.');
        }
        $del = $pdo->prepare('DELETE FROM anggota_desa WHERE id_anggota = ?');
        $del->execute([$id]);
        if ($del->rowCount() === 0) {
            throw new RuntimeException('Data anggota tidak ditemukan.');
        }
        flashRedirect('success', 'Data anggota berhasil dihapus permanen.', 'anggota');
    }

    /* ------------------------------------------------------------------------
     * MODUL B: SIMPANAN (Edit Jenis Simpanan & Catat Setor/Tarik)
     * ------------------------------------------------------------------------ */
    if ($aksi === 'edit_jenis_simpanan') {
        $idJenis = (int)($_POST['id_jenis_simpanan'] ?? 0);
        $namaSimpanan = requiredText($_POST['nama_simpanan'] ?? '', 'Nama jenis simpanan');
        $nominalWajib = nonNegativeAmount($_POST['nominal_wajib'] ?? 0, 'Nominal baku');
        $keterangan = trim((string)($_POST['keterangan'] ?? ''));

        $cek = $pdo->prepare('SELECT kode_jenis FROM jenis_simpanan WHERE id_jenis_simpanan = ?');
        $cek->execute([$idJenis]);
        $kodeJenis = $cek->fetchColumn();
        if ($kodeJenis === false) {
            throw new RuntimeException('Kategori jenis simpanan tidak ditemukan.');
        }
        if (in_array($kodeJenis, ['SP', 'SW'], true) && $nominalWajib <= 0) {
            throw new RuntimeException('Simpanan Pokok (SP) dan Wajib (SW) harus memiliki nominal baku lebih dari Rp 0.');
        }

        $stmt = $pdo->prepare('UPDATE jenis_simpanan SET nama_simpanan = ?, nominal_wajib = ?, keterangan = ? WHERE id_jenis_simpanan = ?');
        $stmt->execute([$namaSimpanan, $nominalWajib, $keterangan !== '' ? $keterangan : null, $idJenis]);
        flashRedirect('success', "Kategori {$namaSimpanan} ({$kodeJenis}) berhasil diperbarui.", 'simpanan');
    }

    if ($aksi === 'tambah_simpanan') {
        $idMember = (int)($_POST['id_anggota'] ?? 0);
        $idType = (int)($_POST['id_jenis_simpanan'] ?? 0);
        $idOfficer = (int)($_POST['id_pengurus'] ?? 0);
        $mutasi = (string)($_POST['jenis_mutasi'] ?? '');
        $amount = positiveAmount($_POST['nominal'] ?? null, 'Nominal simpanan');

        if (!in_array($mutasi, ['setor', 'tarik'], true)) {
            throw new RuntimeException('Jenis mutasi tidak valid.');
        }

        requireActiveOfficer($pdo, $idOfficer, ['Bendahara', 'Admin Simpan Pinjam']);

        $pdo->beginTransaction();
        requireActiveMember($pdo, $idMember, true);

        // Ambil nominal baku secara dinamis dari tabel jenis_simpanan
        $typeStmt = $pdo->prepare('SELECT id_jenis_simpanan, kode_jenis, nama_simpanan, nominal_wajib FROM jenis_simpanan WHERE id_jenis_simpanan = ?');
        $typeStmt->execute([$idType]);
        $typeRow = $typeStmt->fetch();
        if (!$typeRow) {
            throw new RuntimeException('Jenis simpanan tidak ditemukan.');
        }

        $kodeJenis = $typeRow['kode_jenis'];
        $nominalBaku = round((float)$typeRow['nominal_wajib'], 2);

        if ($mutasi === 'tarik' && $kodeJenis !== 'SS') {
            throw new RuntimeException('Hanya Simpanan Sukarela (SS) yang dapat ditarik sewaktu-waktu.');
        }

        if ($kodeJenis === 'SP') {
            if ($mutasi !== 'setor' || ($nominalBaku > 0 && abs($amount - $nominalBaku) > 0.001)) {
                throw new RuntimeException('Simpanan Pokok wajib disetor tepat sebesar ' . rupiah($nominalBaku) . '.');
            }
            $q = $pdo->prepare("SELECT COUNT(*) FROM transaksi_simpanan WHERE id_anggota = ? AND id_jenis_simpanan = ? AND jenis_mutasi = 'setor'");
            $q->execute([$idMember, $idType]);
            if ((int)$q->fetchColumn() > 0) {
                throw new RuntimeException('Simpanan Pokok hanya dibayarkan satu kali per anggota.');
            }
        } elseif ($kodeJenis === 'SW') {
            if ($mutasi !== 'setor' || ($nominalBaku > 0 && abs($amount - $nominalBaku) > 0.001)) {
                throw new RuntimeException('Simpanan Wajib harus disetor tepat sebesar ' . rupiah($nominalBaku) . '.');
            }
            $q = $pdo->prepare(
                "SELECT COUNT(*) FROM transaksi_simpanan
                 WHERE id_anggota = ? AND id_jenis_simpanan = ? AND jenis_mutasi = 'setor'
                   AND YEAR(tanggal_transaksi) = YEAR(CURDATE()) AND MONTH(tanggal_transaksi) = MONTH(CURDATE())"
            );
            $q->execute([$idMember, $idType]);
            if ((int)$q->fetchColumn() > 0) {
                throw new RuntimeException('Simpanan Wajib bulan ini untuk anggota tersebut sudah tercatat.');
            }
        }

        if ($mutasi === 'tarik') {
            $balance = getSaldoSukarela($pdo, $idMember);
            if ($balance < $amount) {
                throw new RuntimeException('Saldo Simpanan Sukarela tidak mencukupi. Saldo tersedia: ' . rupiah($balance));
            }
        }

        $stmt = $pdo->prepare(
            'INSERT INTO transaksi_simpanan (kode_transaksi, id_anggota, id_jenis_simpanan, id_pengurus, jenis_mutasi, nominal, keterangan)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([newCode('SMP'), $idMember, $idType, $idOfficer, $mutasi, $amount, trim((string)($_POST['keterangan'] ?? ''))]);
        $pdo->commit();
        flashRedirect('success', 'Transaksi simpanan berhasil dicatat.', 'simpanan');
    }

    if ($aksi === 'hapus_simpanan') {
        throw new RuntimeException('Riwayat simpanan dilindungi demi jejak audit. Buat transaksi koreksi jika diperlukan.');
    }

    /* ------------------------------------------------------------------------
     * MODUL C: PINJAMAN & ANGSURAN (Ajukan, Revisi, Verifikasi, Angsuran)
     * ------------------------------------------------------------------------ */
    if ($aksi === 'tambah_pinjaman') {
        $idMember = (int)($_POST['id_anggota'] ?? 0);
        $amount = positiveAmount($_POST['jumlah_pinjaman'] ?? null, 'Jumlah pinjaman');
        $tenor = filter_var($_POST['tenor_bulan'] ?? null, FILTER_VALIDATE_INT);
        $keperluan = requiredText($_POST['keperluan'] ?? '', 'Keperluan pinjaman');

        if ($tenor === false || $tenor < 1 || $tenor > 60) {
            throw new RuntimeException('Tenor pinjaman harus antara 1 hingga 60 bulan.');
        }

        $pdo->beginTransaction();
        requireActiveMember($pdo, $idMember, true);

        $check = $pdo->prepare("SELECT COUNT(*) FROM pengajuan_pinjaman WHERE id_anggota = ? AND status_pinjaman IN ('aktif','diajukan')");
        $check->execute([$idMember]);
        if ((int)$check->fetchColumn() > 0) {
            throw new RuntimeException('Anggota masih memiliki pinjaman aktif atau pengajuan yang menunggu verifikasi.');
        }

        $saldo = getSaldoPokokWajib($pdo, $idMember);
        $limit = round($saldo * 3, 2);
        if ($saldo <= 0 || $amount > $limit) {
            throw new RuntimeException('Jumlah pinjaman melebihi plafon 3x saldo Pokok & Wajib (' . rupiah($limit) . ').');
        }

        $rate = $saldo >= 1000000 ? 0.75 : ($saldo >= 500000 ? 1.00 : 1.50);
        $total = round($amount + ($amount * ($rate / 100) * $tenor), 2);

        $stmt = $pdo->prepare(
            "INSERT INTO pengajuan_pinjaman
             (nomor_pinjaman, id_anggota, id_pengurus_verifikator, tanggal_pengajuan, tanggal_disetujui,
              saldo_pokok_wajib_saat_pengajuan, batas_maksimal_pinjaman, jumlah_pinjaman, suku_bunga_persen,
              tenor_bulan, total_tagihan, sisa_tagihan, keperluan, status_pinjaman)
             VALUES (?, ?, NULL, CURDATE(), NULL, ?, ?, ?, ?, ?, ?, ?, ?, 'diajukan')"
        );
        $stmt->execute([newCode('PJM'), $idMember, $saldo, $limit, $amount, $rate, $tenor, $total, $total, $keperluan]);
        $pdo->commit();
        flashRedirect('success', 'Pengajuan pinjaman berhasil dibuat dan menunggu verifikasi Ketua.', 'pinjaman');
    }

    if ($aksi === 'edit_pinjaman') {
        $idLoan = (int)($_POST['id_pinjaman'] ?? 0);
        $amount = positiveAmount($_POST['jumlah_pinjaman'] ?? null, 'Jumlah pinjaman');
        $tenor = filter_var($_POST['tenor_bulan'] ?? null, FILTER_VALIDATE_INT);
        $keperluan = requiredText($_POST['keperluan'] ?? '', 'Keperluan pinjaman');

        if ($tenor === false || $tenor < 1 || $tenor > 60) {
            throw new RuntimeException('Tenor pinjaman harus antara 1 hingga 60 bulan.');
        }

        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT id_anggota, status_pinjaman FROM pengajuan_pinjaman WHERE id_pinjaman = ? FOR UPDATE');
        $stmt->execute([$idLoan]);
        $loan = $stmt->fetch();
        if (!$loan || $loan['status_pinjaman'] !== 'diajukan') {
            throw new RuntimeException('Hanya pengajuan berstatus DIAJUKAN yang boleh direvisi.');
        }

        $idMember = (int)$loan['id_anggota'];
        requireActiveMember($pdo, $idMember, true);

        $saldo = getSaldoPokokWajib($pdo, $idMember);
        $limit = round($saldo * 3, 2);
        if ($saldo <= 0 || $amount > $limit) {
            throw new RuntimeException('Revisi pinjaman melebihi plafon 3x saldo Pokok & Wajib (' . rupiah($limit) . ').');
        }

        $rate = $saldo >= 1000000 ? 0.75 : ($saldo >= 500000 ? 1.00 : 1.50);
        $total = round($amount + ($amount * ($rate / 100) * $tenor), 2);

        $upd = $pdo->prepare(
            'UPDATE pengajuan_pinjaman
             SET saldo_pokok_wajib_saat_pengajuan = ?, batas_maksimal_pinjaman = ?, jumlah_pinjaman = ?,
                 suku_bunga_persen = ?, tenor_bulan = ?, total_tagihan = ?, sisa_tagihan = ?, keperluan = ?
             WHERE id_pinjaman = ?'
        );
        $upd->execute([$saldo, $limit, $amount, $rate, $tenor, $total, $total, $keperluan, $idLoan]);
        $pdo->commit();
        flashRedirect('success', 'Detail pengajuan pinjaman berhasil direvisi.', 'pinjaman');
    }

    if ($aksi === 'verifikasi_pinjaman') {
        $idLoan = (int)($_POST['id_pinjaman'] ?? 0);
        $idOfficer = (int)($_POST['id_pengurus'] ?? 0);
        $decision = (string)($_POST['keputusan'] ?? '');
        requireActiveOfficer($pdo, $idOfficer, ['Ketua']);

        if (!in_array($decision, ['aktif', 'ditolak'], true)) {
            throw new RuntimeException('Keputusan verifikasi tidak valid.');
        }

        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT id_anggota, status_pinjaman FROM pengajuan_pinjaman WHERE id_pinjaman = ? FOR UPDATE');
        $stmt->execute([$idLoan]);
        $loan = $stmt->fetch();
        if (!$loan || $loan['status_pinjaman'] !== 'diajukan') {
            throw new RuntimeException('Pengajuan tidak ditemukan atau sudah diverifikasi sebelumnya.');
        }

        $memberLock = $pdo->prepare('SELECT id_anggota FROM anggota_desa WHERE id_anggota = ? FOR UPDATE');
        $memberLock->execute([(int)$loan['id_anggota']]);

        if ($decision === 'aktif') {
            $q = $pdo->prepare("SELECT COUNT(*) FROM pengajuan_pinjaman WHERE id_anggota = ? AND status_pinjaman = 'aktif'");
            $q->execute([$loan['id_anggota']]);
            if ((int)$q->fetchColumn() > 0) {
                throw new RuntimeException('Anggota sudah memiliki pinjaman aktif lainnya.');
            }
            $pdo->prepare("UPDATE pengajuan_pinjaman SET status_pinjaman = 'aktif', tanggal_disetujui = CURDATE(), id_pengurus_verifikator = ? WHERE id_pinjaman = ?")
                ->execute([$idOfficer, $idLoan]);
        } else {
            $pdo->prepare("UPDATE pengajuan_pinjaman SET status_pinjaman = 'ditolak', id_pengurus_verifikator = ? WHERE id_pinjaman = ?")
                ->execute([$idOfficer, $idLoan]);
        }
        $pdo->commit();
        flashRedirect('success', 'Keputusan verifikasi pinjaman berhasil disimpan.', 'pinjaman');
    }

    if ($aksi === 'tambah_angsuran') {
        $idLoan = (int)($_POST['id_pinjaman'] ?? 0);
        $idOfficer = (int)($_POST['id_pengurus'] ?? 0);
        $principal = nonNegativeAmount($_POST['bayar_pokok'] ?? 0, 'Pembayaran pokok');
        $interest = nonNegativeAmount($_POST['bayar_bunga'] ?? 0, 'Pembayaran bunga');
        $fine = nonNegativeAmount($_POST['denda'] ?? 0, 'Denda');

        if (round($principal + $interest, 2) <= 0) {
            throw new RuntimeException('Total pembayaran pokok dan bunga harus lebih besar dari Rp 0.');
        }

        requireActiveOfficer($pdo, $idOfficer, ['Bendahara', 'Admin Simpan Pinjam']);

        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT sisa_tagihan, status_pinjaman FROM pengajuan_pinjaman WHERE id_pinjaman = ? FOR UPDATE');
        $stmt->execute([$idLoan]);
        $loan = $stmt->fetch();
        if (!$loan || $loan['status_pinjaman'] !== 'aktif') {
            throw new RuntimeException('Angsuran hanya dapat dicatat untuk pinjaman berstatus AKTIF.');
        }
        if (round($principal + $interest, 2) > (float)$loan['sisa_tagihan']) {
            throw new RuntimeException('Pembayaran pokok + bunga melebihi sisa tagihan (' . rupiah($loan['sisa_tagihan']) . ').');
        }

        $q = $pdo->prepare('SELECT COALESCE(MAX(angsuran_ke), 0) + 1 FROM angsuran WHERE id_pinjaman = ?');
        $q->execute([$idLoan]);
        $number = (int)$q->fetchColumn();
        $total = round($principal + $interest + $fine, 2);

        $ins = $pdo->prepare(
            'INSERT INTO angsuran (kode_angsuran, id_pinjaman, id_pengurus, angsuran_ke, bayar_pokok, bayar_bunga, denda, total_bayar, keterangan)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $ins->execute([newCode('ANG'), $idLoan, $idOfficer, $number, $principal, $interest, $fine, $total, trim((string)($_POST['keterangan'] ?? ''))]);

        $remaining = max(0.0, round((float)$loan['sisa_tagihan'] - $principal - $interest, 2));
        $status = $remaining <= 0 ? 'lunas' : 'aktif';
        $pdo->prepare('UPDATE pengajuan_pinjaman SET sisa_tagihan = ?, status_pinjaman = ? WHERE id_pinjaman = ?')
            ->execute([$remaining, $status, $idLoan]);

        $pdo->commit();
        $ketLunas = $status === 'lunas' ? ' Pinjaman kini berstatus LUNAS!' : '';
        flashRedirect('success', "Angsuran ke-{$number} berhasil dicatat.{$ketLunas}", 'pinjaman');
    }

    if ($aksi === 'hapus_pinjaman') {
        throw new RuntimeException('Riwayat pinjaman tidak boleh dihapus permanen demi audit keuangan.');
    }

    /* ------------------------------------------------------------------------
     * MODUL D: UNIT USAHA SEMBAKO (Tambah, Edit, Stok, Hapus, Kasir)
     * ------------------------------------------------------------------------ */
    if ($aksi === 'tambah_produk') {
        $kode = requiredText($_POST['kode_barang'] ?? '', 'Kode barang');
        $nama = requiredText($_POST['nama_barang'] ?? '', 'Nama barang');
        $satuan = requiredText($_POST['satuan'] ?? '', 'Satuan');
        $harga = positiveAmount($_POST['harga_anggota'] ?? null, 'Harga anggota');
        $stok = filter_var($_POST['stok'] ?? null, FILTER_VALIDATE_INT);
        if ($stok === false || $stok < 0) {
            throw new RuntimeException('Stok awal harus berupa bilangan bulat minimal 0.');
        }
        $kategori = (string)($_POST['kategori'] ?? 'Sembako');
        if (!in_array($kategori, ['Sembako', 'Kebutuhan Rumah Tangga', 'Sarana Tani'], true)) {
            throw new RuntimeException('Kategori produk tidak valid.');
        }

        $stmt = $pdo->prepare(
            'INSERT INTO unit_usaha_sembako (kode_barang, nama_barang, kategori, satuan, harga_anggota, stok)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$kode, $nama, $kategori, $satuan, $harga, $stok]);
        flashRedirect('success', "Produk {$nama} berhasil ditambahkan.", 'sembako');
    }

    if ($aksi === 'edit_produk') {
        $id = (int)($_POST['id_produk'] ?? 0);
        $kode = requiredText($_POST['kode_barang'] ?? '', 'Kode barang');
        $nama = requiredText($_POST['nama_barang'] ?? '', 'Nama barang');
        $satuan = requiredText($_POST['satuan'] ?? '', 'Satuan');
        $harga = positiveAmount($_POST['harga_anggota'] ?? null, 'Harga anggota');
        $stok = filter_var($_POST['stok'] ?? null, FILTER_VALIDATE_INT);
        if ($stok === false || $stok < 0) {
            throw new RuntimeException('Stok harus berupa bilangan bulat minimal 0.');
        }
        $kategori = (string)($_POST['kategori'] ?? '');
        if (!in_array($kategori, ['Sembako', 'Kebutuhan Rumah Tangga', 'Sarana Tani'], true)) {
            throw new RuntimeException('Kategori produk tidak valid.');
        }

        $cek = $pdo->prepare('SELECT COUNT(*) FROM unit_usaha_sembako WHERE id_produk = ?');
        $cek->execute([$id]);
        if ((int)$cek->fetchColumn() === 0) {
            throw new RuntimeException('Produk yang ingin diubah tidak ditemukan.');
        }

        $stmt = $pdo->prepare(
            'UPDATE unit_usaha_sembako
             SET kode_barang = ?, nama_barang = ?, kategori = ?, satuan = ?, harga_anggota = ?, stok = ?
             WHERE id_produk = ?'
        );
        $stmt->execute([$kode, $nama, $kategori, $satuan, $harga, $stok, $id]);
        flashRedirect('success', "Detail produk {$nama} (harga & stok) berhasil diperbarui.", 'sembako');
    }

    if ($aksi === 'update_stok') {
        $id = (int)($_POST['id_produk'] ?? 0);
        $jumlah = filter_var($_POST['jumlah'] ?? null, FILTER_VALIDATE_INT);
        $operasi = (string)($_POST['operasi'] ?? '');
        if ($jumlah === false || $jumlah <= 0 || !in_array($operasi, ['tambah', 'kurang'], true)) {
            throw new RuntimeException('Jumlah atau operasi penyesuaian stok tidak valid.');
        }

        $sql = $operasi === 'tambah'
            ? 'UPDATE unit_usaha_sembako SET stok = stok + ? WHERE id_produk = ?'
            : 'UPDATE unit_usaha_sembako SET stok = stok - ? WHERE id_produk = ? AND stok >= ?';
        $stmt = $pdo->prepare($sql);
        $operasi === 'tambah' ? $stmt->execute([$jumlah, $id]) : $stmt->execute([$jumlah, $id, $jumlah]);
        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException('Produk tidak ditemukan atau stok tidak mencukupi untuk dikurangi.');
        }
        flashRedirect('success', 'Stok gudang berhasil diperbarui.', 'sembako');
    }

    if ($aksi === 'hapus_produk') {
        $id = (int)($_POST['id'] ?? 0);
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM detail_transaksi_sembako WHERE id_produk = ?');
        $stmt->execute([$id]);
        if ((int)$stmt->fetchColumn() > 0) {
            throw new RuntimeException('Produk sudah memiliki riwayat penjualan pada nota kasir dan tidak dapat dihapus.');
        }
        $del = $pdo->prepare('DELETE FROM unit_usaha_sembako WHERE id_produk = ?');
        $del->execute([$id]);
        if ($del->rowCount() === 0) {
            throw new RuntimeException('Produk tidak ditemukan.');
        }
        flashRedirect('success', 'Produk berhasil dihapus dari katalog.', 'sembako');
    }

    if ($aksi === 'transaksi_sembako') {
        $idMember = (int)($_POST['id_anggota'] ?? 0);
        $idOfficer = (int)($_POST['id_pengurus'] ?? 0);
        $method = (string)($_POST['metode_pembayaran'] ?? '');
        $ids = $_POST['id_produk'] ?? [];
        $qtys = $_POST['qty'] ?? [];

        if (!in_array($method, ['Tunai', 'Potong Simpanan Sukarela'], true)) {
            throw new RuntimeException('Metode Kredit Anggota belum tersedia karena belum ada pencatatan piutang.');
        }
        if (!is_array($ids) || !is_array($qtys) || count($ids) === 0 || count($ids) !== count($qtys)) {
            throw new RuntimeException('Data keranjang belanja tidak valid.');
        }

        requireActiveOfficer($pdo, $idOfficer, ['Kasir Sembako']);

        $pdo->beginTransaction();
        requireActiveMember($pdo, $idMember, true);

        $cart = [];
        foreach ($ids as $i => $rawId) {
            $rawQty = $qtys[$i] ?? '';
            if (($rawId === '' || $rawId === null) && ($rawQty === '' || $rawQty === null)) {
                continue;
            }
            $id = (int)$rawId;
            $qty = filter_var($rawQty, FILTER_VALIDATE_INT);
            if ($id <= 0 || $qty === false || $qty <= 0) {
                throw new RuntimeException('Setiap baris belanja yang diisi wajib memilih produk dan qty minimal 1.');
            }
            $cart[$id] = ($cart[$id] ?? 0) + $qty;
        }
        if (!$cart) {
            throw new RuntimeException('Keranjang belanja masih kosong.');
        }

        // Urutkan ID produk untuk mencegah deadlock saat row locking
        ksort($cart);
        $items = [];
        $total = 0.0;
        $lockProduct = $pdo->prepare('SELECT nama_barang, harga_anggota, stok FROM unit_usaha_sembako WHERE id_produk = ? FOR UPDATE');
        foreach ($cart as $id => $qty) {
            $lockProduct->execute([$id]);
            $product = $lockProduct->fetch();
            if (!$product || (int)$product['stok'] < $qty) {
                $namaBrg = $product['nama_barang'] ?? ('ID ' . $id);
                throw new RuntimeException("Stok tidak mencukupi untuk produk: {$namaBrg}.");
            }
            $subtotal = round((float)$product['harga_anggota'] * $qty, 2);
            $items[] = ['id' => $id, 'qty' => $qty, 'price' => $product['harga_anggota'], 'subtotal' => $subtotal];
            $total = round($total + $subtotal, 2);
        }

        if ($method === 'Potong Simpanan Sukarela') {
            $balance = getSaldoSukarela($pdo, $idMember);
            if ($balance < $total) {
                throw new RuntimeException('Saldo Simpanan Sukarela tidak mencukupi. Saldo tersedia: ' . rupiah($balance));
            }
        }

        $note = newCode('NT-SMB');
        $stmt = $pdo->prepare(
            'INSERT INTO transaksi_sembako (nomor_nota, id_anggota, id_pengurus, total_belanja, metode_pembayaran)
             VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->execute([$note, $idMember, $idOfficer, $total, $method]);
        $transactionId = (int)$pdo->lastInsertId();

        $detail = $pdo->prepare(
            'INSERT INTO detail_transaksi_sembako (id_transaksi_sembako, id_produk, qty, harga_satuan, subtotal)
             VALUES (?, ?, ?, ?, ?)'
        );
        $stock = $pdo->prepare('UPDATE unit_usaha_sembako SET stok = stok - ? WHERE id_produk = ? AND stok >= ?');

        foreach ($items as $item) {
            $detail->execute([$transactionId, $item['id'], $item['qty'], $item['price'], $item['subtotal']]);
            $stock->execute([$item['qty'], $item['id'], $item['qty']]);
            if ($stock->rowCount() !== 1) {
                throw new RuntimeException('Stok berubah saat transaksi berlangsung. Silakan ulangi.');
            }
        }

        if ($method === 'Potong Simpanan Sukarela') {
            $idSukarela = (int)($pdo->query("SELECT id_jenis_simpanan FROM jenis_simpanan WHERE kode_jenis = 'SS' LIMIT 1")->fetchColumn() ?: 3);
            $stmtSimp = $pdo->prepare(
                "INSERT INTO transaksi_simpanan (kode_transaksi, id_anggota, id_jenis_simpanan, id_pengurus, jenis_mutasi, nominal, keterangan)
                 VALUES (?, ?, ?, ?, 'tarik', ?, ?)"
            );
            $stmtSimp->execute([newCode('SMP'), $idMember, $idSukarela, $idOfficer, $total, 'Belanja sembako ' . $note]);
        }

        $pdo->commit();
        flashRedirect('success', "Transaksi {$note} berhasil dicatat. Total: " . rupiah($total), 'sembako');
    }

    /* ------------------------------------------------------------------------
     * MODUL E: DATA PENGURUS (Tambah, Edit, Toggle Status, Hapus Aman)
     * ------------------------------------------------------------------------ */
    if ($aksi === 'tambah_pengurus') {
        $nip = requiredText($_POST['nip_pengurus'] ?? '', 'NIP pengurus');
        $nama = requiredText($_POST['nama_pengurus'] ?? '', 'Nama pengurus');
        $jabatan = (string)($_POST['jabatan'] ?? '');
        $validRoles = ['Ketua', 'Sekretaris', 'Bendahara', 'Admin Simpan Pinjam', 'Kasir Sembako'];
        if (!in_array($jabatan, $validRoles, true)) {
            throw new RuntimeException('Jabatan pengurus tidak valid.');
        }
        $username = requiredText($_POST['username'] ?? '', 'Username');
        if (!preg_match('/^[a-zA-Z0-9._-]{4,50}$/', $username)) {
            throw new RuntimeException('Username minimal 4 karakter (huruf, angka, titik, garis bawah, atau strip).');
        }
        $password = (string)($_POST['password'] ?? '');
        if (strlen($password) < 6) {
            throw new RuntimeException('Password pengurus minimal 6 karakter.');
        }
        $noHp = trim((string)($_POST['no_hp'] ?? ''));
        $statusAktif = ((int)($_POST['status_aktif'] ?? 1)) === 1 ? 1 : 0;

        $stmt = $pdo->prepare(
            'INSERT INTO pengurus (nip_pengurus, nama_pengurus, jabatan, username, password, no_hp, status_aktif)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $nip,
            $nama,
            $jabatan,
            $username,
            password_hash($password, PASSWORD_DEFAULT),
            $noHp !== '' ? $noHp : null,
            $statusAktif
        ]);
        flashRedirect('success', "Pengurus {$nama} ({$jabatan}) berhasil ditambahkan.", 'pengurus');
    }

    if ($aksi === 'edit_pengurus') {
        $id = (int)($_POST['id_pengurus'] ?? 0);
        $nip = requiredText($_POST['nip_pengurus'] ?? '', 'NIP pengurus');
        $nama = requiredText($_POST['nama_pengurus'] ?? '', 'Nama pengurus');
        $jabatan = (string)($_POST['jabatan'] ?? '');
        $validRoles = ['Ketua', 'Sekretaris', 'Bendahara', 'Admin Simpan Pinjam', 'Kasir Sembako'];
        if (!in_array($jabatan, $validRoles, true)) {
            throw new RuntimeException('Jabatan pengurus tidak valid.');
        }
        $username = requiredText($_POST['username'] ?? '', 'Username');
        if (!preg_match('/^[a-zA-Z0-9._-]{4,50}$/', $username)) {
            throw new RuntimeException('Username minimal 4 karakter (huruf, angka, titik, garis bawah, atau strip).');
        }
        $password = (string)($_POST['password'] ?? '');
        $noHp = trim((string)($_POST['no_hp'] ?? ''));
        $statusAktif = ((int)($_POST['status_aktif'] ?? 1)) === 1 ? 1 : 0;

        $cek = $pdo->prepare('SELECT COUNT(*) FROM pengurus WHERE id_pengurus = ?');
        $cek->execute([$id]);
        if ((int)$cek->fetchColumn() === 0) {
            throw new RuntimeException('Data pengurus yang ingin diubah tidak ditemukan.');
        }

        if ($password !== '') {
            if (strlen($password) < 6) {
                throw new RuntimeException('Password baru minimal 6 karakter.');
            }
            $stmt = $pdo->prepare(
                'UPDATE pengurus
                 SET nip_pengurus = ?, nama_pengurus = ?, jabatan = ?, username = ?, password = ?, no_hp = ?, status_aktif = ?
                 WHERE id_pengurus = ?'
            );
            $stmt->execute([
                $nip,
                $nama,
                $jabatan,
                $username,
                password_hash($password, PASSWORD_DEFAULT),
                $noHp !== '' ? $noHp : null,
                $statusAktif,
                $id
            ]);
        } else {
            $stmt = $pdo->prepare(
                'UPDATE pengurus
                 SET nip_pengurus = ?, nama_pengurus = ?, jabatan = ?, username = ?, no_hp = ?, status_aktif = ?
                 WHERE id_pengurus = ?'
            );
            $stmt->execute([$nip, $nama, $jabatan, $username, $noHp !== '' ? $noHp : null, $statusAktif, $id]);
        }
        flashRedirect('success', "Data pengurus {$nama} berhasil diperbarui.", 'pengurus');
    }

    if ($aksi === 'toggle_status_pengurus') {
        $id = (int)($_POST['id'] ?? 0);
        $stmt = $pdo->prepare('UPDATE pengurus SET status_aktif = IF(status_aktif = 1, 0, 1) WHERE id_pengurus = ?');
        $stmt->execute([$id]);
        if ($stmt->rowCount() === 0) {
            throw new RuntimeException('Data pengurus tidak ditemukan.');
        }
        flashRedirect('success', 'Status aktif pengurus berhasil diperbarui.', 'pengurus');
    }

    if ($aksi === 'hapus_pengurus') {
        $id = (int)($_POST['id'] ?? 0);
        $cek = $pdo->prepare(
            'SELECT (SELECT COUNT(*) FROM transaksi_simpanan WHERE id_pengurus = ?)
                  + (SELECT COUNT(*) FROM pengajuan_pinjaman WHERE id_pengurus_verifikator = ?)
                  + (SELECT COUNT(*) FROM angsuran WHERE id_pengurus = ?)
                  + (SELECT COUNT(*) FROM transaksi_sembako WHERE id_pengurus = ?)'
        );
        $cek->execute([$id, $id, $id, $id]);
        if ((int)$cek->fetchColumn() > 0) {
            throw new RuntimeException('Pengurus sudah tercatat pada riwayat transaksi/verifikasi. Gunakan tombol Nonaktifkan.');
        }
        $del = $pdo->prepare('DELETE FROM pengurus WHERE id_pengurus = ?');
        $del->execute([$id]);
        if ($del->rowCount() === 0) {
            throw new RuntimeException('Data pengurus tidak ditemukan.');
        }
        flashRedirect('success', 'Data pengurus berhasil dihapus permanen.', 'pengurus');
    }

    throw new RuntimeException('Aksi yang diminta tidak dikenal.');
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Koperasi action ' . $aksi . ': ' . $e->getMessage());

    $targetTab = match ($aksi) {
        'tambah_anggota', 'edit_anggota', 'hapus_anggota', 'toggle_status_anggota' => 'anggota',
        'tambah_simpanan', 'hapus_simpanan', 'edit_jenis_simpanan' => 'simpanan',
        'tambah_pinjaman', 'edit_pinjaman', 'verifikasi_pinjaman', 'tambah_angsuran', 'hapus_pinjaman' => 'pinjaman',
        'tambah_pengurus', 'edit_pengurus', 'toggle_status_pengurus', 'hapus_pengurus' => 'pengurus',
        default => 'sembako',
    };

    $pesan = $e instanceof PDOException
        ? 'Transaksi gagal diproses. Pastikan kode/NIK/username tidak duplikat dan seluruh data wajib valid.'
        : $e->getMessage();

    flashRedirect('danger', $pesan, $targetTab);
}