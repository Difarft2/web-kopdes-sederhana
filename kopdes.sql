-- ============================================================================
-- SKRIP LENGKAP BASIS DATA: SISTEM INFORMASI KOPERASI DESA MERAH PUTIH (KDMP)
-- Mencakup: DDL (CREATE DATABASE, CREATE TABLE, ALTER TABLE),
--           DML (INSERT Data Dummy, 3 UPDATE, 2 DELETE),
--           DQL (INNER JOIN >=3 Tabel, LEFT JOIN, GROUP BY + HAVING,
--                2 Single-Row Subquery, 2 Multiple-Row Subquery)
-- RDBMS Target: MariaDB / MySQL (InnoDB, utf8mb4)
-- ============================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ============================================================================
-- BAGIAN 1: DATA DEFINITION LANGUAGE (DDL)
-- ============================================================================

DROP DATABASE IF EXISTS `kopdes`;
CREATE DATABASE `kopdes`
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE `kopdes`;

-- 1. Tabel Master: anggota_desa
CREATE TABLE `anggota_desa` (
  `id_anggota` INT(11) NOT NULL AUTO_INCREMENT,
  `nomor_anggota` VARCHAR(25) NOT NULL,
  `nik` VARCHAR(16) NOT NULL,
  `nama_lengkap` VARCHAR(120) NOT NULL,
  `jenis_kelamin` ENUM('L','P') NOT NULL,
  `dusun` VARCHAR(80) NOT NULL,
  `rw` VARCHAR(10) NOT NULL,
  `rt` VARCHAR(10) NOT NULL,
  `no_hp` VARCHAR(20) DEFAULT NULL,
  `tanggal_daftar` DATE NOT NULL,
  `status_anggota` ENUM('aktif','nonaktif') NOT NULL DEFAULT 'aktif',
  PRIMARY KEY (`id_anggota`),
  UNIQUE KEY `uk_nomor_anggota` (`nomor_anggota`),
  UNIQUE KEY `uk_nik` (`nik`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Tabel Master: pengurus
CREATE TABLE `pengurus` (
  `id_pengurus` INT(11) NOT NULL AUTO_INCREMENT,
  `nip_pengurus` VARCHAR(25) NOT NULL,
  `nama_pengurus` VARCHAR(120) NOT NULL,
  `jabatan` ENUM('Ketua','Sekretaris','Bendahara','Admin Simpan Pinjam','Kasir Sembako') NOT NULL,
  `username` VARCHAR(50) NOT NULL,
  `password` VARCHAR(255) NOT NULL,
  `no_hp` VARCHAR(20) DEFAULT NULL,
  `status_aktif` TINYINT(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (`id_pengurus`),
  UNIQUE KEY `uk_nip_pengurus` (`nip_pengurus`),
  UNIQUE KEY `uk_username` (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Tabel Master: jenis_simpanan
CREATE TABLE `jenis_simpanan` (
  `id_jenis_simpanan` INT(11) NOT NULL AUTO_INCREMENT,
  `kode_jenis` VARCHAR(10) NOT NULL,
  `nama_simpanan` VARCHAR(60) NOT NULL,
  `nominal_wajib` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  `keterangan` VARCHAR(255) DEFAULT NULL,
  PRIMARY KEY (`id_jenis_simpanan`),
  UNIQUE KEY `uk_kode_jenis` (`kode_jenis`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Tabel Master: unit_usaha_sembako
CREATE TABLE `unit_usaha_sembako` (
  `id_produk` INT(11) NOT NULL AUTO_INCREMENT,
  `kode_barang` VARCHAR(25) NOT NULL,
  `nama_barang` VARCHAR(120) NOT NULL,
  `kategori` ENUM('Sembako','Kebutuhan Rumah Tangga','Sarana Tani') NOT NULL DEFAULT 'Sembako',
  `satuan` VARCHAR(25) NOT NULL,
  `harga_anggota` DECIMAL(15,2) NOT NULL,
  `stok` INT(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id_produk`),
  UNIQUE KEY `uk_kode_barang` (`kode_barang`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Tabel Transaksi: transaksi_simpanan
CREATE TABLE `transaksi_simpanan` (
  `id_transaksi_simpanan` INT(11) NOT NULL AUTO_INCREMENT,
  `kode_transaksi` VARCHAR(35) NOT NULL,
  `id_anggota` INT(11) NOT NULL,
  `id_jenis_simpanan` INT(11) NOT NULL,
  `id_pengurus` INT(11) NOT NULL,
  `tanggal_transaksi` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP(),
  `jenis_mutasi` ENUM('setor','tarik') NOT NULL,
  `nominal` DECIMAL(15,2) NOT NULL,
  `keterangan` VARCHAR(255) DEFAULT NULL,
  PRIMARY KEY (`id_transaksi_simpanan`),
  UNIQUE KEY `uk_kode_transaksi_smp` (`kode_transaksi`),
  KEY `idx_ts_anggota` (`id_anggota`),
  KEY `idx_ts_jenis` (`id_jenis_simpanan`),
  KEY `idx_ts_pengurus` (`id_pengurus`),
  CONSTRAINT `fk_ts_anggota` FOREIGN KEY (`id_anggota`) REFERENCES `anggota_desa` (`id_anggota`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_ts_jenis` FOREIGN KEY (`id_jenis_simpanan`) REFERENCES `jenis_simpanan` (`id_jenis_simpanan`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_ts_pengurus` FOREIGN KEY (`id_pengurus`) REFERENCES `pengurus` (`id_pengurus`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. Tabel Transaksi: pengajuan_pinjaman
CREATE TABLE `pengajuan_pinjaman` (
  `id_pinjaman` INT(11) NOT NULL AUTO_INCREMENT,
  `nomor_pinjaman` VARCHAR(35) NOT NULL,
  `id_anggota` INT(11) NOT NULL,
  `id_pengurus_verifikator` INT(11) DEFAULT NULL,
  `tanggal_pengajuan` DATE NOT NULL,
  `tanggal_disetujui` DATE DEFAULT NULL,
  `saldo_pokok_wajib_saat_pengajuan` DECIMAL(15,2) NOT NULL,
  `batas_maksimal_pinjaman` DECIMAL(15,2) NOT NULL,
  `jumlah_pinjaman` DECIMAL(15,2) NOT NULL,
  `suku_bunga_persen` DECIMAL(5,2) NOT NULL,
  `tenor_bulan` INT(11) NOT NULL,
  `total_tagihan` DECIMAL(15,2) NOT NULL,
  `sisa_tagihan` DECIMAL(15,2) NOT NULL,
  `keperluan` VARCHAR(255) DEFAULT NULL,
  `status_pinjaman` ENUM('diajukan','aktif','lunas','ditolak') NOT NULL DEFAULT 'diajukan',
  PRIMARY KEY (`id_pinjaman`),
  UNIQUE KEY `uk_nomor_pinjaman` (`nomor_pinjaman`),
  KEY `idx_pp_anggota` (`id_anggota`),
  KEY `idx_pp_pengurus` (`id_pengurus_verifikator`),
  CONSTRAINT `fk_pp_anggota` FOREIGN KEY (`id_anggota`) REFERENCES `anggota_desa` (`id_anggota`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_pp_pengurus` FOREIGN KEY (`id_pengurus_verifikator`) REFERENCES `pengurus` (`id_pengurus`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7. Tabel Transaksi: angsuran
CREATE TABLE `angsuran` (
  `id_angsuran` INT(11) NOT NULL AUTO_INCREMENT,
  `kode_angsuran` VARCHAR(35) NOT NULL,
  `id_pinjaman` INT(11) NOT NULL,
  `id_pengurus` INT(11) NOT NULL,
  `angsuran_ke` INT(11) NOT NULL,
  `tanggal_bayar` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP(),
  `bayar_pokok` DECIMAL(15,2) NOT NULL,
  `bayar_bunga` DECIMAL(15,2) NOT NULL,
  `denda` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  `total_bayar` DECIMAL(15,2) NOT NULL,
  `keterangan` VARCHAR(255) DEFAULT NULL,
  PRIMARY KEY (`id_angsuran`),
  UNIQUE KEY `uk_kode_angsuran` (`kode_angsuran`),
  KEY `idx_angsuran_pinjaman` (`id_pinjaman`),
  KEY `idx_angsuran_pengurus` (`id_pengurus`),
  CONSTRAINT `fk_angsuran_pengurus` FOREIGN KEY (`id_pengurus`) REFERENCES `pengurus` (`id_pengurus`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_angsuran_pinjaman` FOREIGN KEY (`id_pinjaman`) REFERENCES `pengajuan_pinjaman` (`id_pinjaman`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8. Tabel Transaksi: transaksi_sembako
CREATE TABLE `transaksi_sembako` (
  `id_transaksi_sembako` INT(11) NOT NULL AUTO_INCREMENT,
  `nomor_nota` VARCHAR(35) NOT NULL,
  `id_anggota` INT(11) NOT NULL,
  `id_pengurus` INT(11) NOT NULL,
  `tanggal_belanja` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP(),
  `total_belanja` DECIMAL(15,2) NOT NULL,
  `metode_pembayaran` ENUM('Tunai','Potong Simpanan Sukarela','Kredit Anggota') NOT NULL DEFAULT 'Tunai',
  PRIMARY KEY (`id_transaksi_sembako`),
  UNIQUE KEY `uk_nomor_nota` (`nomor_nota`),
  KEY `idx_sembako_anggota` (`id_anggota`),
  KEY `idx_sembako_pengurus` (`id_pengurus`),
  CONSTRAINT `fk_sembako_anggota` FOREIGN KEY (`id_anggota`) REFERENCES `anggota_desa` (`id_anggota`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_sembako_pengurus` FOREIGN KEY (`id_pengurus`) REFERENCES `pengurus` (`id_pengurus`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 9. Tabel Asosiatif M:N: detail_transaksi_sembako
CREATE TABLE `detail_transaksi_sembako` (
  `id_detail` INT(11) NOT NULL AUTO_INCREMENT,
  `id_transaksi_sembako` INT(11) NOT NULL,
  `id_produk` INT(11) NOT NULL,
  `qty` INT(11) NOT NULL,
  `harga_satuan` DECIMAL(15,2) NOT NULL,
  `subtotal` DECIMAL(15,2) NOT NULL,
  PRIMARY KEY (`id_detail`),
  KEY `idx_dts_transaksi` (`id_transaksi_sembako`),
  KEY `idx_dts_produk` (`id_produk`),
  CONSTRAINT `fk_dts_produk` FOREIGN KEY (`id_produk`) REFERENCES `unit_usaha_sembako` (`id_produk`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_dts_transaksi` FOREIGN KEY (`id_transaksi_sembako`) REFERENCES `transaksi_sembako` (`id_transaksi_sembako`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- MODIFIKASI STRUKTUR TABEL (4 PERINTAH ALTER TABLE)
-- ============================================================================

ALTER TABLE `anggota_desa`
  ADD INDEX `idx_wilayah_dusun` (`dusun`, `rw`, `rt`);

ALTER TABLE `unit_usaha_sembako`
  ADD CONSTRAINT `chk_stok_nonnegatif` CHECK (`stok` >= 0);

ALTER TABLE `angsuran`
  ADD UNIQUE KEY `uq_pinjaman_angsuran_ke` (`id_pinjaman`, `angsuran_ke`);

ALTER TABLE `detail_transaksi_sembako`
  ADD UNIQUE KEY `uq_nota_produk` (`id_transaksi_sembako`, `id_produk`);

SET FOREIGN_KEY_CHECKS = 1;

-- ============================================================================
-- BAGIAN 2: DATA MANIPULATION LANGUAGE (DML) - INSERT DATA DUMMY
-- ============================================================================

-- Master 1: anggota_desa (10 baris)
INSERT INTO `anggota_desa` VALUES
(1,'KDMP-001','3515011001800001','Budi Santoso','L','Dusun Krajan','RW 01','RT 02','081234560001','2025-01-10','aktif'),
(2,'KDMP-002','3515015203850002','Siti Aminah','P','Dusun Krajan','RW 01','RT 03','081234560002','2025-01-12','aktif'),
(3,'KDMP-003','3515012107790003','Agus Salim','L','Dusun Sumber','RW 02','RT 01','081234560003','2025-01-15','aktif'),
(4,'KDMP-004','3515016509920004','Dewi Lestari','P','Dusun Sumber','RW 02','RT 02','081234560004','2025-02-01','aktif'),
(5,'KDMP-005','3515010511880005','Eko Prasetyo','L','Dusun Melati','RW 03','RT 01','081234569999','2025-02-10','aktif'),
(6,'KDMP-006','3515014804950006','Rina Wati','P','Dusun Melati','RW 03','RT 02','081234560006','2025-03-01','aktif'),
(7,'KDMP-007','3515011408830007','Hendra Wijaya','L','Dusun Krajan','RW 01','RT 04','081234560007','2025-03-05','aktif'),
(8,'KDMP-008','3515015912900008','Nurul Hidayah','P','Dusun Sumber','RW 02','RT 03','081234560008','2025-03-10','aktif'),
(9,'KDMP-009','3515012702750009','Slamet Riyadi','L','Dusun Melati','RW 03','RT 03','081234560009','2025-03-15','aktif'),
(10,'KDMP-010','3515016106980010','Fitriani Sari','P','Dusun Krajan','RW 01','RT 01','081234560010','2025-03-20','nonaktif');

-- Master 2: pengurus (10 baris)
INSERT INTO `pengurus` VALUES
(1,'PGR-01','H. Ahmad Fauzi','Ketua','ketua_kopdes','123456','081330001111',1),
(2,'PGR-02','Nadia Putri, S.E.','Bendahara','bendahara','123456','081330002222',1),
(3,'PGR-03','Dimas Pratama','Kasir Sembako','kasir_sembako','123456','081330003333',1),
(4,'PGR-04','Rizky Ramadhan, S.Kom.','Admin Simpan Pinjam','admin_sp','123456','081330004444',1),
(5,'PGR-05','Siti Rahmawati','Sekretaris','sekretaris','123456','081330005555',1),
(6,'PGR-06','Bambang Sutrisno','Admin Simpan Pinjam','admin_sp2','123456','081330006666',1),
(7,'PGR-07','Lina Marlina','Kasir Sembako','kasir_sembako2','123456','081330007777',1),
(8,'PGR-08','Dedi Kurniawan','Sekretaris','sekretaris2','123456','081330008888',1),
(9,'PGR-09','Wulan Dari','Bendahara','bendahara2','123456','081330009999',1),
(10,'PGR-10','Hendra Gunawan','Kasir Sembako','kasir_sembako3','123456','081330001010',0);

-- Master 3: jenis_simpanan (3 kategori baku)
INSERT INTO `jenis_simpanan` VALUES
(1,'SP','Simpanan Pokok',200000.00,'Dibayar sekali saat pendaftaran anggota'),
(2,'SW','Simpanan Wajib',50000.00,'Dibayar rutin setiap bulan'),
(3,'SS','Simpanan Sukarela',0.00,'Tabungan sukarela anggota yang dapat ditarik sewaktu-waktu');

-- Master 4: unit_usaha_sembako (10 baris)
INSERT INTO `unit_usaha_sembako` VALUES
(1,'SMB-001','Beras Premium Merah Putih 5 Kg','Sembako','Sak',65000.00,101),
(2,'SMB-002','Minyak Goreng Kemasan 1 Liter','Sembako','Pouch',15500.00,142),
(3,'SMB-003','Gula Pasir Kristal 1 Kg','Sembako','Kg',16500.00,80),
(4,'SMB-004','Telur Ayam Negeri 1 Kg','Sembako','Kg',26000.00,60),
(5,'SMB-005','Tepung Terigu Serbaguna 1 Kg','Sembako','Kg',12000.00,90),
(6,'SMB-006','Garam Beryodium Halus 500 gr','Sembako','Pouch',5000.00,120),
(7,'SMB-007','Sabun Cuci Piring Cair 750 ml','Kebutuhan Rumah Tangga','Pouch',14000.00,75),
(8,'SMB-008','Deterjen Bubuk Pakaian 800 gr','Kebutuhan Rumah Tangga','Pack',18500.00,65),
(9,'SMB-009','Pupuk Urea Bersubsidi 5 Kg','Sarana Tani','Sak',35000.00,50),
(10,'SMB-010','Benih Padi Unggul Ciherang 5 Kg','Sarana Tani','Sak',55000.00,40);

-- Transaksi 1: transaksi_simpanan (18 baris)
INSERT INTO `transaksi_simpanan` VALUES
(1,'SMP-001',1,1,2,'2025-01-10 08:30:00','setor',200000.00,'Simpanan Pokok Awal'),
(2,'SMP-002',1,2,2,'2025-02-10 09:00:00','setor',1000000.00,'Akumulasi Simpanan Wajib'),
(3,'SMP-003',1,3,2,'2025-03-05 10:00:00','setor',500000.00,'Tabungan Sukarela'),
(4,'SMP-004',2,1,2,'2025-01-12 09:15:00','setor',200000.00,'Simpanan Pokok Awal'),
(5,'SMP-005',2,2,2,'2025-02-12 09:30:00','setor',400000.00,'Simpanan Wajib'),
(6,'SMP-006',3,1,2,'2025-01-15 10:00:00','setor',200000.00,'Simpanan Pokok Awal'),
(7,'SMP-007',3,2,2,'2025-02-15 10:30:00','setor',1300000.00,'Simpanan Wajib'),
(8,'SMP-008',4,1,2,'2025-02-01 11:00:00','setor',200000.00,'Simpanan Pokok Awal'),
(9,'SMP-009',4,2,2,'2025-03-01 11:15:00','setor',200000.00,'Simpanan Wajib'),
(10,'SMP-010',5,1,2,'2025-02-10 13:00:00','setor',200000.00,'Simpanan Pokok Awal'),
(11,'SMP-011',5,2,2,'2025-03-10 13:10:00','setor',50000.00,'Simpanan Wajib'),
(12,'SMP-012',6,1,2,'2025-03-01 14:00:00','setor',200000.00,'Simpanan Pokok Awal'),
(13,'SMP-013',7,1,2,'2025-03-05 09:00:00','setor',200000.00,'Simpanan Pokok Awal'),
(14,'SMP-014',7,2,2,'2025-04-05 09:15:00','setor',300000.00,'Akumulasi Simpanan Wajib'),
(15,'SMP-015',8,1,2,'2025-03-10 10:00:00','setor',200000.00,'Simpanan Pokok Awal'),
(16,'SMP-016',8,3,2,'2025-04-12 10:20:00','setor',450000.00,'Tabungan Sukarela Panen'),
(17,'SMP-017',9,1,2,'2025-03-15 11:00:00','setor',200000.00,'Simpanan Pokok Awal'),
(18,'SMP-018',1,3,2,'2025-04-15 11:30:00','tarik',150000.00,'Penarikan Simpanan Sukarela');

-- Transaksi 2: pengajuan_pinjaman (15 baris)
INSERT INTO `pengajuan_pinjaman` VALUES
(1,'PJM-2025-001',1,1,'2025-04-01','2025-04-02',1200000.00,3600000.00,3000000.00,0.75,6,3135000.00,2090000.00,'Modal pupuk dan benih padi','aktif'),
(2,'PJM-2025-002',2,1,'2025-04-05','2025-04-06',600000.00,1800000.00,1500000.00,1.00,6,1590000.00,1325000.00,'Modal usaha kue basah','aktif'),
(3,'PJM-2025-003',3,1,'2025-04-10','2025-04-11',1500000.00,4500000.00,4000000.00,0.75,10,4300000.00,3870000.00,'Perluasan kandang ternak','aktif'),
(4,'PJM-2025-004',4,1,'2025-04-12','2025-04-13',400000.00,1200000.00,1000000.00,1.50,5,1075000.00,1075000.00,'Modal warung kelontong','aktif'),
(5,'PJM-2025-005',5,NULL,'2025-05-20',NULL,250000.00,750000.00,600000.00,1.00,3,618000.00,618000.00,'Biaya servis pompa air sawah','diajukan'),
(6,'PJM-2025-006',7,1,'2025-04-18','2025-04-19',500000.00,1500000.00,1200000.00,1.00,4,1248000.00,936000.00,'Modal dagang sayur keliling','aktif'),
(7,'PJM-2025-007',1,1,'2025-01-20','2025-01-21',500000.00,1500000.00,1000000.00,0.75,2,1015000.00,0.00,'Pinjaman darurat lunas','lunas'),
(8,'PJM-2025-008',2,1,'2025-02-05','2025-02-06',400000.00,1200000.00,800000.00,1.00,2,816000.00,0.00,'Modal bahan kue lunas','lunas'),
(9,'PJM-2025-009',3,1,'2025-02-15','2025-02-16',700000.00,2100000.00,1500000.00,0.75,2,1522500.00,0.00,'Pakan ternak lunas','lunas'),
(10,'PJM-2025-010',8,1,'2025-04-20','2025-04-21',200000.00,600000.00,500000.00,1.00,3,515000.00,343333.00,'Modal bibit cabai','aktif'),
(11,'PJM-2025-011',9,1,'2025-04-22','2025-04-23',200000.00,600000.00,500000.00,1.00,3,515000.00,343333.00,'Perbaikan gerobak jualan','aktif'),
(12,'PJM-2025-012',10,1,'2025-04-25',NULL,200000.00,600000.00,1000000.00,1.00,6,1060000.00,1060000.00,'Melebihi plafon 3x saldo','ditolak'),
(13,'PJM-2025-013',6,NULL,'2025-05-22',NULL,200000.00,600000.00,450000.00,1.00,3,463500.00,463500.00,'Modal usaha jahit rumahan','diajukan'),
(14,'PJM-2025-014',8,NULL,'2025-05-24',NULL,200000.00,600000.00,550000.00,1.00,3,566500.00,566500.00,'Pembelian alat semprot hama','diajukan'),
(15,'PJM-2025-015',9,NULL,'2025-05-25',NULL,200000.00,600000.00,400000.00,1.00,2,408000.00,408000.00,'Modal jualan sembako kecil','diajukan');

-- Transaksi 3: angsuran (15 baris)
INSERT INTO `angsuran` VALUES
(1,'ANG-001',1,2,1,'2025-05-02 09:00:00',500000.00,22500.00,0.00,522500.00,'Cicilan ke-1 Budi Santoso'),
(2,'ANG-002',1,2,2,'2025-06-02 09:10:00',500000.00,22500.00,0.00,522500.00,'Cicilan ke-2 Budi Santoso'),
(3,'ANG-003',2,2,1,'2025-05-06 10:00:00',250000.00,15000.00,0.00,265000.00,'Cicilan ke-1 Siti Aminah'),
(4,'ANG-004',3,2,1,'2025-05-11 11:00:00',400000.00,30000.00,0.00,430000.00,'Cicilan ke-1 Agus Salim'),
(5,'ANG-005',4,2,1,'2025-05-13 13:30:00',1000000.00,75000.00,0.00,1075000.00,'Pelunasan penuh Dewi Lestari'),
(6,'ANG-006',6,2,1,'2025-05-19 09:30:00',300000.00,12000.00,0.00,312000.00,'Cicilan ke-1 Hendra Wijaya'),
(7,'ANG-007',7,2,1,'2025-02-21 09:00:00',500000.00,7500.00,0.00,507500.00,'Cicilan ke-1 pinjaman lunas Budi'),
(8,'ANG-008',7,2,2,'2025-03-21 09:15:00',500000.00,7500.00,0.00,507500.00,'Pelunasan pinjaman lama Budi'),
(9,'ANG-009',8,2,1,'2025-03-06 10:00:00',400000.00,8000.00,0.00,408000.00,'Cicilan ke-1 pinjaman lunas Siti'),
(10,'ANG-010',8,2,2,'2025-04-06 10:20:00',400000.00,8000.00,0.00,408000.00,'Pelunasan pinjaman lama Siti'),
(11,'ANG-011',9,2,1,'2025-03-16 11:00:00',750000.00,11250.00,0.00,761250.00,'Cicilan ke-1 pinjaman lunas Agus'),
(12,'ANG-012',9,2,2,'2025-04-16 11:30:00',750000.00,11250.00,0.00,761250.00,'Pelunasan pinjaman lama Agus'),
(13,'ANG-013',10,2,1,'2025-05-21 09:45:00',166667.00,5000.00,0.00,171667.00,'Cicilan ke-1 Nurul Hidayah'),
(14,'ANG-014',11,2,1,'2025-05-23 10:15:00',166667.00,5000.00,0.00,171667.00,'Cicilan ke-1 Slamet Riyadi'),
(15,'ANG-015',2,2,2,'2025-06-06 10:05:00',250000.00,15000.00,5000.00,270000.00,'Cicilan ke-2 Siti Aminah (+denda)');

-- Transaksi 4: transaksi_sembako (15 baris)
INSERT INTO `transaksi_sembako` VALUES
(1,'NT-SMB-001',1,3,'2025-05-15 08:45:00',96000.00,'Tunai'),
(2,'NT-SMB-002',2,3,'2025-05-16 14:20:00',49000.00,'Potong Simpanan Sukarela'),
(3,'NT-SMB-003',3,3,'2025-05-18 10:15:00',111500.00,'Tunai'),
(4,'NT-SMB-004',7,3,'2025-05-20 15:40:00',90000.00,'Kredit Anggota'),
(5,'NT-SMB-005',8,3,'2025-05-22 09:10:00',40000.00,'Potong Simpanan Sukarela'),
(6,'NT-SMB-006',4,3,'2025-05-23 10:00:00',65000.00,'Tunai'),
(7,'NT-SMB-007',5,3,'2025-05-24 11:20:00',31000.00,'Tunai'),
(8,'NT-SMB-008',6,3,'2025-05-25 13:15:00',33000.00,'Tunai'),
(9,'NT-SMB-009',9,3,'2025-05-26 14:30:00',52000.00,'Kredit Anggota'),
(10,'NT-SMB-010',1,3,'2025-05-27 08:50:00',24000.00,'Potong Simpanan Sukarela'),
(11,'NT-SMB-011',2,3,'2025-05-28 09:40:00',15000.00,'Tunai'),
(12,'NT-SMB-012',3,3,'2025-05-29 10:25:00',28000.00,'Tunai'),
(13,'NT-SMB-013',7,3,'2025-05-30 15:00:00',37000.00,'Tunai'),
(14,'NT-SMB-014',8,3,'2025-05-31 16:10:00',70000.00,'Kredit Anggota'),
(15,'NT-SMB-015',4,3,'2025-06-01 09:05:00',55000.00,'Tunai');

-- Transaksi 5: detail_transaksi_sembako (20 baris)
INSERT INTO `detail_transaksi_sembako` VALUES
(1,1,1,1,65000.00,65000.00),
(2,1,2,2,15500.00,31000.00),
(3,2,3,2,16500.00,33000.00),
(4,2,2,1,16000.00,16000.00),
(5,3,1,1,65000.00,65000.00),
(6,3,2,3,15500.00,46500.00),
(7,4,9,1,35000.00,35000.00),
(8,4,10,1,55000.00,55000.00),
(9,5,4,1,26000.00,26000.00),
(10,5,7,1,14000.00,14000.00),
(11,6,1,1,65000.00,65000.00),
(12,7,2,2,15500.00,31000.00),
(13,8,3,2,16500.00,33000.00),
(14,9,4,2,26000.00,52000.00),
(15,10,5,2,12000.00,24000.00),
(16,11,6,3,5000.00,15000.00),
(17,12,7,2,14000.00,28000.00),
(18,13,8,2,18500.00,37000.00),
(19,14,9,2,35000.00,70000.00),
(20,15,10,1,55000.00,55000.00);

-- ============================================================================
-- BAGIAN 3: DATA MANIPULATION LANGUAGE (DML) - 3 UPDATE & 2 DELETE
-- ============================================================================

-- Skenario UPDATE 1: Verifikasi persetujuan pinjaman PJM-2025-005 (diajukan -> aktif)
UPDATE `pengajuan_pinjaman`
SET `status_pinjaman` = 'aktif',
    `id_pengurus_verifikator` = 1,
    `tanggal_disetujui` = '2025-05-21'
WHERE `nomor_pinjaman` = 'PJM-2025-005';

-- Skenario UPDATE 2: Pelunasan sisa tagihan pinjaman PJM-2025-004 (sisa_tagihan = 0 -> lunas)
UPDATE `pengajuan_pinjaman`
SET `sisa_tagihan` = 0.00,
    `status_pinjaman` = 'lunas'
WHERE `nomor_pinjaman` = 'PJM-2025-004';

-- Skenario UPDATE 3: Penyesuaian harga dan penambahan stok barang SMB-001
UPDATE `unit_usaha_sembako`
SET `harga_anggota` = 66000.00,
    `stok` = `stok` + 25
WHERE `kode_barang` = 'SMB-001';

-- Persiapan data uji coba sementara untuk 2 skenario DELETE (agar data utama tetap utuh)
INSERT INTO `transaksi_sembako` (`nomor_nota`, `id_anggota`, `id_pengurus`, `total_belanja`, `metode_pembayaran`)
VALUES ('NT-SMB-TEST', 1, 3, 66000.00, 'Tunai');

INSERT INTO `detail_transaksi_sembako` (`id_transaksi_sembako`, `id_produk`, `qty`, `harga_satuan`, `subtotal`)
SELECT `id_transaksi_sembako`, 1, 1, 66000.00, 66000.00
FROM `transaksi_sembako` WHERE `nomor_nota` = 'NT-SMB-TEST';

INSERT INTO `pengajuan_pinjaman` (`nomor_pinjaman`, `id_anggota`, `id_pengurus_verifikator`, `tanggal_pengajuan`, `saldo_pokok_wajib_saat_pengajuan`, `batas_maksimal_pinjaman`, `jumlah_pinjaman`, `suku_bunga_persen`, `tenor_bulan`, `total_tagihan`, `sisa_tagihan`, `keperluan`, `status_pinjaman`)
VALUES ('PJM-TEST-TOLAK', 10, 1, '2025-05-26', 200000.00, 600000.00, 900000.00, 1.00, 6, 954000.00, 954000.00, 'Data uji coba hapus', 'ditolak');

-- Skenario DELETE 1: Menghapus nota uji coba (otomatis menghapus rincian di detail_transaksi_sembako karena ON DELETE CASCADE)
DELETE FROM `transaksi_sembako` WHERE `nomor_nota` = 'NT-SMB-TEST';

-- Skenario DELETE 2: Menghapus pengajuan pinjaman uji coba yang ditolak
DELETE FROM `pengajuan_pinjaman` WHERE `nomor_pinjaman` = 'PJM-TEST-TOLAK';

-- ============================================================================
-- BAGIAN 4: DATA QUERY LANGUAGE (DQL) LANJUTAN
-- ============================================================================

-- 1. INNER JOIN (4 Tabel): Buku mutasi simpanan lengkap beserta petugas pencatat
SELECT ts.kode_transaksi,
       ts.tanggal_transaksi,
       a.nomor_anggota,
       a.nama_lengkap AS nama_anggota,
       a.dusun,
       js.nama_simpanan,
       ts.jenis_mutasi,
       ts.nominal,
       p.nama_pengurus AS dicatat_oleh
FROM `transaksi_simpanan` ts
INNER JOIN `anggota_desa` a ON ts.id_anggota = a.id_anggota
INNER JOIN `jenis_simpanan` js ON ts.id_jenis_simpanan = js.id_jenis_simpanan
INNER JOIN `pengurus` p ON ts.id_pengurus = p.id_pengurus
ORDER BY ts.tanggal_transaksi DESC;

-- 2. LEFT JOIN: Rekapitulasi seluruh anggota desa beserta status pinjamannya (termasuk yang belum meminjam)
SELECT a.nomor_anggota,
       a.nama_lengkap,
       a.dusun,
       pp.nomor_pinjaman,
       pp.jumlah_pinjaman,
       pp.sisa_tagihan,
       COALESCE(pp.status_pinjaman, 'Belum Pernah Meminjam') AS status_pinjaman
FROM `anggota_desa` a
LEFT JOIN `pengajuan_pinjaman` pp ON a.id_anggota = pp.id_anggota
ORDER BY a.nomor_anggota ASC;

-- 3. Agregasi (GROUP BY + HAVING): Anggota dengan akumulasi Simpanan Pokok & Wajib >= Rp 300.000
SELECT a.nomor_anggota,
       a.nama_lengkap,
       a.dusun,
       COUNT(ts.id_transaksi_simpanan) AS jumlah_transaksi,
       SUM(CASE WHEN ts.jenis_mutasi = 'setor' THEN ts.nominal ELSE -ts.nominal END) AS total_saldo_pokok_wajib,
       SUM(CASE WHEN ts.jenis_mutasi = 'setor' THEN ts.nominal ELSE -ts.nominal END) * 3 AS plafon_maksimal_pinjaman
FROM `anggota_desa` a
INNER JOIN `transaksi_simpanan` ts ON a.id_anggota = ts.id_anggota
INNER JOIN `jenis_simpanan` js ON ts.id_jenis_simpanan = js.id_jenis_simpanan
WHERE js.kode_jenis IN ('SP', 'SW')
GROUP BY a.id_anggota, a.nomor_anggota, a.nama_lengkap, a.dusun
HAVING total_saldo_pokok_wajib >= 300000.00
ORDER BY total_saldo_pokok_wajib DESC;

-- 4a. Single-Row Subquery 1: Pengajuan pinjaman di atas rata-rata (AVG) seluruh pinjaman
SELECT pp.nomor_pinjaman,
       a.nama_lengkap,
       pp.jumlah_pinjaman,
       pp.tenor_bulan,
       pp.status_pinjaman
FROM `pengajuan_pinjaman` pp
INNER JOIN `anggota_desa` a ON pp.id_anggota = a.id_anggota
WHERE pp.jumlah_pinjaman > (
    SELECT AVG(`jumlah_pinjaman`) FROM `pengajuan_pinjaman`
)
ORDER BY pp.jumlah_pinjaman DESC;

-- 4b. Single-Row Subquery 2: Nota belanja sembako dengan total_belanja tertinggi (MAX)
SELECT tsb.nomor_nota,
       a.nama_lengkap AS pembeli,
       tsb.tanggal_belanja,
       tsb.total_belanja,
       tsb.metode_pembayaran
FROM `transaksi_sembako` tsb
INNER JOIN `anggota_desa` a ON tsb.id_anggota = a.id_anggota
WHERE tsb.total_belanja = (
    SELECT MAX(`total_belanja`) FROM `transaksi_sembako`
);

-- 5a. Multiple-Row Subquery 1 (IN): Anggota yang berbelanja dengan metode Potong Simpanan Sukarela
SELECT `nomor_anggota`, `nama_lengkap`, `dusun`, `no_hp`
FROM `anggota_desa`
WHERE `id_anggota` IN (
    SELECT DISTINCT `id_anggota`
    FROM `transaksi_sembako`
    WHERE `metode_pembayaran` = 'Potong Simpanan Sukarela'
);

-- 5b. Multiple-Row Subquery 2 (NOT IN): Produk sembako yang belum pernah terjual pada nota mana pun
SELECT `kode_barang`, `nama_barang`, `kategori`, `harga_anggota`, `stok`
FROM `unit_usaha_sembako`
WHERE `id_produk` NOT IN (
    SELECT DISTINCT `id_produk`
    FROM `detail_transaksi_sembako`
);
