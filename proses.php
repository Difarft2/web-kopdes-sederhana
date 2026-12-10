<?php
declare(strict_types=1);
require_once 'koneksi.php';

function flashRedirect(string $type, string $message, string $tab): never
{
    $_SESSION['flash'] = ['tipe' => $type, 'pesan' => $message];
    header('Location: index.php?tab=' . urlencode($tab));
    exit;
}

function positiveAmount(mixed $value, string $label): float
{
    if (!is_numeric($value) || (float)$value <= 0) {
        throw new RuntimeException($label . ' harus lebih besar dari nol.');
    }
    return round((float)$value, 2);
}

$aksi = $_POST['aksi'] ?? '';
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $aksi === '') {
    http_response_code(405);
    exit('Metode tidak diizinkan.');
}

try {
    verifyCsrf();

    if ($aksi === 'tambah_anggota') {
        $nik = preg_replace('/\D/', '', (string)($_POST['nik'] ?? ''));
        if (strlen($nik) !== 16) throw new RuntimeException('NIK harus terdiri dari 16 digit.');
        $gender = $_POST['jenis_kelamin'] ?? '';
        if (!in_array($gender, ['L', 'P'], true)) throw new RuntimeException('Jenis kelamin tidak valid.');
        $status = 'aktif';
        $stmt = $pdo->prepare('INSERT INTO anggota_desa (nomor_anggota,nik,nama_lengkap,jenis_kelamin,dusun,rw,rt,no_hp,tanggal_daftar,status_anggota) VALUES (?,?,?,?,?,?,?,?,?,?)');
        $stmt->execute([trim($_POST['nomor_anggota'] ?? ''), $nik, trim($_POST['nama_lengkap'] ?? ''), $gender, trim($_POST['dusun'] ?? ''), trim($_POST['rw'] ?? ''), trim($_POST['rt'] ?? ''), trim($_POST['no_hp'] ?? ''), $_POST['tanggal_daftar'] ?? date('Y-m-d'), $status]);
        flashRedirect('success', 'Anggota berhasil didaftarkan.', 'anggota');
    }

    if ($aksi === 'toggle_status_anggota') {
        $id = (int)($_POST['id'] ?? 0);
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT status_anggota FROM anggota_desa WHERE id_anggota=? FOR UPDATE');
        $stmt->execute([$id]);
        $status = $stmt->fetchColumn();
        if ($status === false) throw new RuntimeException('Anggota tidak ditemukan.');
        if ($status === 'aktif') {
            $check = $pdo->prepare("SELECT COUNT(*) FROM pengajuan_pinjaman WHERE id_anggota=? AND status_pinjaman IN ('aktif','diajukan')");
            $check->execute([$id]);
            if ((int)$check->fetchColumn() > 0) throw new RuntimeException('Anggota masih memiliki pinjaman aktif atau pengajuan yang menunggu verifikasi dan tidak dapat dinonaktifkan.');
        }
        $pdo->prepare("UPDATE anggota_desa SET status_anggota=IF(status_anggota='aktif','nonaktif','aktif') WHERE id_anggota=?")->execute([$id]);
        $pdo->commit();
        flashRedirect('success', 'Status anggota diperbarui.', 'anggota');
    }

    if ($aksi === 'hapus_anggota') {
        $id = (int)($_POST['id'] ?? 0);
        $stmt = $pdo->prepare('SELECT (SELECT COUNT(*) FROM transaksi_simpanan WHERE id_anggota=?) + (SELECT COUNT(*) FROM pengajuan_pinjaman WHERE id_anggota=?) + (SELECT COUNT(*) FROM transaksi_sembako WHERE id_anggota=?)');
        $stmt->execute([$id, $id, $id]);
        if ((int)$stmt->fetchColumn() > 0) throw new RuntimeException('Anggota memiliki riwayat transaksi. Gunakan nonaktifkan, jangan hapus permanen.');
        $pdo->prepare('DELETE FROM anggota_desa WHERE id_anggota=?')->execute([$id]);
        flashRedirect('success', 'Anggota berhasil dihapus.', 'anggota');
    }

    if ($aksi === 'tambah_produk') {
        $harga = positiveAmount($_POST['harga_anggota'] ?? null, 'Harga produk');
        $stok = filter_var($_POST['stok'] ?? null, FILTER_VALIDATE_INT);
        if ($stok === false || $stok < 0) throw new RuntimeException('Stok awal tidak boleh negatif.');
        $kategori = $_POST['kategori'] ?? 'Sembako';
        if (!in_array($kategori, ['Sembako', 'Kebutuhan Rumah Tangga', 'Sarana Tani'], true)) throw new RuntimeException('Kategori produk tidak valid.');
        $stmt = $pdo->prepare('INSERT INTO unit_usaha_sembako (kode_barang,nama_barang,kategori,satuan,harga_anggota,stok) VALUES (?,?,?,?,?,?)');
        $stmt->execute([trim($_POST['kode_barang'] ?? ''), trim($_POST['nama_barang'] ?? ''), $kategori, trim($_POST['satuan'] ?? ''), $harga, $stok]);
        flashRedirect('success', 'Produk berhasil ditambahkan.', 'sembako');
    }

    if ($aksi === 'update_stok') {
        $id = (int)($_POST['id_produk'] ?? 0);
        $jumlah = filter_var($_POST['jumlah'] ?? null, FILTER_VALIDATE_INT);
        $operasi = $_POST['operasi'] ?? '';
        if ($jumlah === false || $jumlah <= 0 || !in_array($operasi, ['tambah', 'kurang'], true)) throw new RuntimeException('Jumlah atau operasi stok tidak valid.');
        $sql = $operasi === 'tambah'
            ? 'UPDATE unit_usaha_sembako SET stok=stok+? WHERE id_produk=?'
            : 'UPDATE unit_usaha_sembako SET stok=stok-? WHERE id_produk=? AND stok>=?';
        $stmt = $pdo->prepare($sql);
        $operasi === 'tambah' ? $stmt->execute([$jumlah, $id]) : $stmt->execute([$jumlah, $id, $jumlah]);
        if ($stmt->rowCount() !== 1) throw new RuntimeException('Produk tidak ditemukan atau stok tidak mencukupi.');
        flashRedirect('success', 'Stok berhasil diperbarui.', 'sembako');
    }

    if ($aksi === 'hapus_produk') {
        $id = (int)($_POST['id'] ?? 0);
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM detail_transaksi_sembako WHERE id_produk=?');
        $stmt->execute([$id]);
        if ((int)$stmt->fetchColumn() > 0) throw new RuntimeException('Produk sudah memiliki riwayat penjualan dan tidak dapat dihapus.');
        $pdo->prepare('DELETE FROM unit_usaha_sembako WHERE id_produk=?')->execute([$id]);
        flashRedirect('success', 'Produk berhasil dihapus.', 'sembako');
    }

    if ($aksi === 'tambah_simpanan') {
        $idMember = (int)($_POST['id_anggota'] ?? 0);
        $idType = (int)($_POST['id_jenis_simpanan'] ?? 0);
        $idOfficer = (int)($_POST['id_pengurus'] ?? 0);
        $mutasi = $_POST['jenis_mutasi'] ?? '';
        $amount = positiveAmount($_POST['nominal'] ?? null, 'Nominal simpanan');
        if (!in_array($mutasi, ['setor', 'tarik'], true)) throw new RuntimeException('Jenis mutasi tidak valid.');
        requireActiveOfficer($pdo, $idOfficer, ['Bendahara', 'Admin Simpan Pinjam']);
        $pdo->beginTransaction();
        requireActiveMember($pdo, $idMember, true);
        $typeStmt = $pdo->prepare('SELECT nama_simpanan FROM jenis_simpanan WHERE id_jenis_simpanan=?');
        $typeStmt->execute([$idType]);
        $type = $typeStmt->fetchColumn();
        if (!$type) throw new RuntimeException('Jenis simpanan tidak ditemukan.');
        if ($mutasi === 'tarik' && $idType !== 3) throw new RuntimeException('Simpanan Pokok dan Wajib tidak dapat ditarik.');
        if ($idType === 1) {
            if ($mutasi !== 'setor' || $amount !== 200000.00) throw new RuntimeException('Simpanan Pokok wajib Rp200.000 dan hanya dapat disetor.');
            $q = $pdo->prepare('SELECT COUNT(*) FROM transaksi_simpanan WHERE id_anggota=? AND id_jenis_simpanan=1 AND jenis_mutasi=\'setor\'');
            $q->execute([$idMember]);
            if ((int)$q->fetchColumn() > 0) throw new RuntimeException('Simpanan Pokok hanya dibayar satu kali.');
        } elseif ($idType === 2) {
            if ($mutasi !== 'setor' || $amount !== 50000.00) throw new RuntimeException('Simpanan Wajib sebesar Rp50.000 dan tidak dapat ditarik.');
            $q = $pdo->prepare("SELECT COUNT(*) FROM transaksi_simpanan WHERE id_anggota=? AND id_jenis_simpanan=2 AND jenis_mutasi='setor' AND YEAR(tanggal_transaksi)=YEAR(CURDATE()) AND MONTH(tanggal_transaksi)=MONTH(CURDATE())");
            $q->execute([$idMember]);
            if ((int)$q->fetchColumn() > 0) throw new RuntimeException('Simpanan Wajib bulan ini sudah tercatat.');
        }
        if ($mutasi === 'tarik') {
            $balance = getSaldoSukarela($pdo, $idMember);
            if ($balance < $amount) throw new RuntimeException('Saldo Sukarela tidak mencukupi. Saldo: ' . rupiah($balance));
        }
        $stmt = $pdo->prepare('INSERT INTO transaksi_simpanan (kode_transaksi,id_anggota,id_jenis_simpanan,id_pengurus,jenis_mutasi,nominal,keterangan) VALUES (?,?,?,?,?,?,?)');
        $stmt->execute([newCode('SMP'), $idMember, $idType, $idOfficer, $mutasi, $amount, trim($_POST['keterangan'] ?? '')]);
        $pdo->commit();
        flashRedirect('success', 'Transaksi simpanan berhasil dicatat.', 'simpanan');
    }

    if ($aksi === 'hapus_simpanan') throw new RuntimeException('Riwayat keuangan tidak boleh dihapus permanen. Buat transaksi koreksi melalui pencatatan resmi.');
    if ($aksi === 'hapus_pinjaman') throw new RuntimeException('Riwayat pinjaman tidak boleh dihapus permanen. Gunakan status dan riwayat angsuran.');

    if ($aksi === 'tambah_pinjaman') {
        $idMember = (int)($_POST['id_anggota'] ?? 0);
        $amount = positiveAmount($_POST['jumlah_pinjaman'] ?? null, 'Jumlah pinjaman');
        $tenor = filter_var($_POST['tenor_bulan'] ?? null, FILTER_VALIDATE_INT);
        if ($tenor === false || $tenor < 1) throw new RuntimeException('Tenor harus minimal 1 bulan.');
        $pdo->beginTransaction();
        requireActiveMember($pdo, $idMember, true);
        $check = $pdo->prepare("SELECT COUNT(*) FROM pengajuan_pinjaman WHERE id_anggota=? AND status_pinjaman IN ('aktif','diajukan')");
        $check->execute([$idMember]);
        if ((int)$check->fetchColumn() > 0) throw new RuntimeException('Anggota masih memiliki pinjaman aktif atau pengajuan yang menunggu verifikasi.');
        $saldo = getSaldoPokokWajib($pdo, $idMember);
        $limit = $saldo * 3;
        if ($saldo <= 0 || $amount > $limit) throw new RuntimeException('Jumlah pinjaman melebihi plafon 3 kali saldo Pokok dan Wajib (' . rupiah($limit) . ').');
        $rate = $saldo >= 1000000 ? 0.75 : ($saldo >= 500000 ? 1.00 : 1.50);
        $total = round($amount + ($amount * ($rate / 100) * $tenor), 2);
        $stmt = $pdo->prepare("INSERT INTO pengajuan_pinjaman (nomor_pinjaman,id_anggota,id_pengurus_verifikator,tanggal_pengajuan,tanggal_disetujui,saldo_pokok_wajib_saat_pengajuan,batas_maksimal_pinjaman,jumlah_pinjaman,suku_bunga_persen,tenor_bulan,total_tagihan,sisa_tagihan,keperluan,status_pinjaman) VALUES (?,?,NULL,CURDATE(),NULL,?,?,?,?,?,?,?,?,'diajukan')");
        $stmt->execute([newCode('PJM'), $idMember, $saldo, $limit, $amount, $rate, $tenor, $total, $total, trim($_POST['keperluan'] ?? '')]);
        $pdo->commit();
        flashRedirect('success', 'Pengajuan pinjaman berhasil dicatat dan menunggu verifikasi Ketua.', 'pinjaman');
    }

    if ($aksi === 'verifikasi_pinjaman') {
        $idLoan = (int)($_POST['id_pinjaman'] ?? 0);
        $idOfficer = (int)($_POST['id_pengurus'] ?? 0);
        $decision = $_POST['keputusan'] ?? '';
        requireActiveOfficer($pdo, $idOfficer, ['Ketua']);
        if (!in_array($decision, ['aktif', 'ditolak'], true)) throw new RuntimeException('Keputusan verifikasi tidak valid.');
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT id_anggota,status_pinjaman FROM pengajuan_pinjaman WHERE id_pinjaman=? FOR UPDATE');
        $stmt->execute([$idLoan]);
        $loan = $stmt->fetch();
        if (!$loan || $loan['status_pinjaman'] !== 'diajukan') throw new RuntimeException('Pengajuan tidak ditemukan atau sudah diverifikasi.');
        $memberLock = $pdo->prepare('SELECT id_anggota FROM anggota_desa WHERE id_anggota=? FOR UPDATE');
        $memberLock->execute([(int)$loan['id_anggota']]);
        if ($decision === 'aktif') {
            $q = $pdo->prepare("SELECT COUNT(*) FROM pengajuan_pinjaman WHERE id_anggota=? AND status_pinjaman='aktif'");
            $q->execute([$loan['id_anggota']]);
            if ((int)$q->fetchColumn() > 0) throw new RuntimeException('Anggota sudah memiliki pinjaman aktif.');
            $pdo->prepare("UPDATE pengajuan_pinjaman SET status_pinjaman='aktif',tanggal_disetujui=CURDATE(),id_pengurus_verifikator=? WHERE id_pinjaman=?")->execute([$idOfficer, $idLoan]);
        } else {
            $pdo->prepare("UPDATE pengajuan_pinjaman SET status_pinjaman='ditolak',id_pengurus_verifikator=? WHERE id_pinjaman=?")->execute([$idOfficer, $idLoan]);
        }
        $pdo->commit();
        flashRedirect('success', 'Keputusan pengajuan pinjaman berhasil disimpan.', 'pinjaman');
    }

    if ($aksi === 'tambah_angsuran') {
        $idLoan = (int)($_POST['id_pinjaman'] ?? 0);
        $idOfficer = (int)($_POST['id_pengurus'] ?? 0);
        $principal = positiveAmount($_POST['bayar_pokok'] ?? null, 'Pembayaran pokok');
        $interest = (float)($_POST['bayar_bunga'] ?? 0);
        $fine = (float)($_POST['denda'] ?? 0);
        if ($interest < 0 || $fine < 0) throw new RuntimeException('Bunga dan denda tidak boleh negatif.');
        if ($principal + $interest <= 0) throw new RuntimeException('Pembayaran pokok dan bunga harus lebih besar dari nol.');
        requireActiveOfficer($pdo, $idOfficer, ['Bendahara', 'Admin Simpan Pinjam']);
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("SELECT sisa_tagihan,status_pinjaman FROM pengajuan_pinjaman WHERE id_pinjaman=? FOR UPDATE");
        $stmt->execute([$idLoan]);
        $loan = $stmt->fetch();
        if (!$loan || $loan['status_pinjaman'] !== 'aktif') throw new RuntimeException('Angsuran hanya dapat dicatat untuk pinjaman aktif.');
        if (round($principal + $interest, 2) > (float)$loan['sisa_tagihan']) throw new RuntimeException('Pembayaran pokok dan bunga melebihi sisa tagihan.');
        $q = $pdo->prepare('SELECT COALESCE(MAX(angsuran_ke),0)+1 FROM angsuran WHERE id_pinjaman=?');
        $q->execute([$idLoan]);
        $number = (int)$q->fetchColumn();
        $total = round($principal + $interest + $fine, 2);
        $stmt = $pdo->prepare('INSERT INTO angsuran (kode_angsuran,id_pinjaman,id_pengurus,angsuran_ke,bayar_pokok,bayar_bunga,denda,total_bayar,keterangan) VALUES (?,?,?,?,?,?,?,?,?)');
        $stmt->execute([newCode('ANG'), $idLoan, $idOfficer, $number, $principal, $interest, $fine, $total, trim($_POST['keterangan'] ?? '')]);
        $remaining = round((float)$loan['sisa_tagihan'] - $principal - $interest, 2);
        $status = $remaining <= 0 ? 'lunas' : 'aktif';
        $pdo->prepare('UPDATE pengajuan_pinjaman SET sisa_tagihan=?,status_pinjaman=? WHERE id_pinjaman=?')->execute([$remaining, $status, $idLoan]);
        $pdo->commit();
        flashRedirect('success', 'Angsuran ke-' . $number . ' berhasil dicatat.', 'pinjaman');
    }

    if ($aksi === 'transaksi_sembako') {
        $idMember = (int)($_POST['id_anggota'] ?? 0);
        $idOfficer = (int)($_POST['id_pengurus'] ?? 0);
        $method = $_POST['metode_pembayaran'] ?? '';
        $ids = $_POST['id_produk'] ?? [];
        $qtys = $_POST['qty'] ?? [];
        if (!in_array($method, ['Tunai', 'Potong Simpanan Sukarela'], true)) throw new RuntimeException('Metode Kredit Anggota belum dapat digunakan karena skema belum memiliki pencatatan piutang.');
        if (!is_array($ids) || !is_array($qtys) || count($ids) === 0 || count($ids) !== count($qtys)) throw new RuntimeException('Keranjang belanja tidak valid.');
        requireActiveOfficer($pdo, $idOfficer, ['Kasir Sembako']);
        $pdo->beginTransaction();
        requireActiveMember($pdo, $idMember, true);
        $cart = [];
        foreach ($ids as $i => $rawId) {
            $rawQty = $qtys[$i] ?? '';
            if (($rawId === '' || $rawId === null) && ($rawQty === '' || $rawQty === null)) continue;
            $id = (int)$rawId;
            $qty = filter_var($rawQty, FILTER_VALIDATE_INT);
            if ($id <= 0 || $qty === false || $qty <= 0) throw new RuntimeException('Setiap baris keranjang harus memiliki produk dan kuantitas positif.');
            $cart[$id] = ($cart[$id] ?? 0) + $qty;
        }
        if (!$cart) throw new RuntimeException('Keranjang belanja masih kosong.');
        ksort($cart);
        $items = [];
        $total = 0.0;
        $lockProduct = $pdo->prepare('SELECT nama_barang,harga_anggota,stok FROM unit_usaha_sembako WHERE id_produk=? FOR UPDATE');
        foreach ($cart as $id => $qty) {
            $lockProduct->execute([$id]);
            $product = $lockProduct->fetch();
            if (!$product || (int)$product['stok'] < $qty) throw new RuntimeException('Produk tidak ditemukan atau stok tidak mencukupi: ID ' . $id . '.');
            $subtotal = round((float)$product['harga_anggota'] * $qty, 2);
            $items[] = ['id' => $id, 'qty' => $qty, 'price' => $product['harga_anggota'], 'subtotal' => $subtotal];
            $total += $subtotal;
        }
        if ($method === 'Potong Simpanan Sukarela') {
            $balance = getSaldoSukarela($pdo, $idMember);
            if ($balance < $total) throw new RuntimeException('Saldo Sukarela tidak mencukupi. Saldo: ' . rupiah($balance));
        }
        $note = newCode('NT-SMB');
        $stmt = $pdo->prepare('INSERT INTO transaksi_sembako (nomor_nota,id_anggota,id_pengurus,total_belanja,metode_pembayaran) VALUES (?,?,?,?,?)');
        $stmt->execute([$note, $idMember, $idOfficer, $total, $method]);
        $transactionId = (int)$pdo->lastInsertId();
        $detail = $pdo->prepare('INSERT INTO detail_transaksi_sembako (id_transaksi_sembako,id_produk,qty,harga_satuan,subtotal) VALUES (?,?,?,?,?)');
        $stock = $pdo->prepare('UPDATE unit_usaha_sembako SET stok=stok-? WHERE id_produk=? AND stok>=?');
        foreach ($items as $item) {
            $detail->execute([$transactionId, $item['id'], $item['qty'], $item['price'], $item['subtotal']]);
            $stock->execute([$item['qty'], $item['id'], $item['qty']]);
            if ($stock->rowCount() !== 1) throw new RuntimeException('Stok berubah saat transaksi. Silakan ulangi.');
        }
        if ($method === 'Potong Simpanan Sukarela') {
            $stmt = $pdo->prepare("INSERT INTO transaksi_simpanan (kode_transaksi,id_anggota,id_jenis_simpanan,id_pengurus,jenis_mutasi,nominal,keterangan) VALUES (?,?,3,?,'tarik',?,?)");
            $stmt->execute([newCode('SMP'), $idMember, $idOfficer, $total, 'Belanja sembako ' . $note]);
        }
        $pdo->commit();
        flashRedirect('success', 'Transaksi ' . $note . ' berhasil. Total: ' . rupiah($total), 'sembako');
    }

    throw new RuntimeException('Aksi tidak dikenal.');
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('Koperasi action ' . $aksi . ': ' . $e->getMessage());
    $tab = match ($aksi) {
        'tambah_anggota', 'hapus_anggota', 'toggle_status_anggota' => 'anggota',
        'tambah_simpanan', 'hapus_simpanan' => 'simpanan',
        'tambah_pinjaman', 'verifikasi_pinjaman', 'tambah_angsuran', 'hapus_pinjaman' => 'pinjaman',
        default => 'sembako',
    };
    flashRedirect('danger', $e instanceof PDOException ? 'Transaksi gagal. Periksa data wajib dan kemungkinan kode yang sudah digunakan.' : $e->getMessage(), $tab);
}
