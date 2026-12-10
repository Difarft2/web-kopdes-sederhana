/*M!999999\- enable the sandbox mode */ 
-- MariaDB dump 10.20-13.1.2-MariaDB, for Linux (x86_64)
--
-- Host: localhost    Database: kopdes
-- ------------------------------------------------------
-- Server version	13.1.2-MariaDB

SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT;
SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS;
SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION;
SET NAMES utf8mb4;
SET @OLD_TIME_ZONE=@@TIME_ZONE;
SET TIME_ZONE='+00:00';
SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0;
SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0;
SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO';
/*M!100616 SET @OLD_NOTE_VERBOSITY=@@NOTE_VERBOSITY, NOTE_VERBOSITY=0 */;

--
-- Table structure for table `anggota_desa`
--

DROP TABLE IF EXISTS `anggota_desa`;
SET @saved_cs_client     = @@character_set_client;
SET character_set_client = utf8mb4;
CREATE TABLE `anggota_desa` (
  `id_anggota` int(11) NOT NULL AUTO_INCREMENT,
  `nomor_anggota` varchar(25) NOT NULL,
  `nik` varchar(16) NOT NULL,
  `nama_lengkap` varchar(120) NOT NULL,
  `jenis_kelamin` enum('L','P') NOT NULL,
  `dusun` varchar(80) NOT NULL,
  `rw` varchar(10) NOT NULL,
  `rt` varchar(10) NOT NULL,
  `no_hp` varchar(20) DEFAULT NULL,
  `tanggal_daftar` date NOT NULL,
  `status_anggota` enum('aktif','nonaktif') NOT NULL DEFAULT 'aktif',
  PRIMARY KEY (`id_anggota`),
  UNIQUE KEY `uk_nomor_anggota` (`nomor_anggota`),
  UNIQUE KEY `uk_nik` (`nik`),
  KEY `idx_wilayah_dusun` (`dusun`,`rw`,`rt`)
) ENGINE=InnoDB AUTO_INCREMENT=11 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SET character_set_client = @saved_cs_client;

--
-- Table structure for table `angsuran`
--

DROP TABLE IF EXISTS `angsuran`;
SET @saved_cs_client     = @@character_set_client;
SET character_set_client = utf8mb4;
CREATE TABLE `angsuran` (
  `id_angsuran` int(11) NOT NULL AUTO_INCREMENT,
  `kode_angsuran` varchar(35) NOT NULL,
  `id_pinjaman` int(11) NOT NULL,
  `id_pengurus` int(11) NOT NULL,
  `angsuran_ke` int(11) NOT NULL,
  `tanggal_bayar` datetime NOT NULL DEFAULT current_timestamp(),
  `bayar_pokok` decimal(15,2) NOT NULL,
  `bayar_bunga` decimal(15,2) NOT NULL,
  `denda` decimal(15,2) NOT NULL DEFAULT 0.00,
  `total_bayar` decimal(15,2) NOT NULL,
  `keterangan` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`id_angsuran`),
  UNIQUE KEY `uk_kode_angsuran` (`kode_angsuran`),
  UNIQUE KEY `uq_pinjaman_angsuran_ke` (`id_pinjaman`,`angsuran_ke`),
  KEY `idx_angsuran_pinjaman` (`id_pinjaman`),
  KEY `idx_angsuran_pengurus` (`id_pengurus`),
  CONSTRAINT `fk_angsuran_pengurus` FOREIGN KEY (`id_pengurus`) REFERENCES `pengurus` (`id_pengurus`) ON UPDATE CASCADE,
  CONSTRAINT `fk_angsuran_pinjaman` FOREIGN KEY (`id_pinjaman`) REFERENCES `pengajuan_pinjaman` (`id_pinjaman`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=16 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SET character_set_client = @saved_cs_client;

--
-- Table structure for table `detail_transaksi_sembako`
--

DROP TABLE IF EXISTS `detail_transaksi_sembako`;
SET @saved_cs_client     = @@character_set_client;
SET character_set_client = utf8mb4;
CREATE TABLE `detail_transaksi_sembako` (
  `id_detail` int(11) NOT NULL AUTO_INCREMENT,
  `id_transaksi_sembako` int(11) NOT NULL,
  `id_produk` int(11) NOT NULL,
  `qty` int(11) NOT NULL,
  `harga_satuan` decimal(15,2) NOT NULL,
  `subtotal` decimal(15,2) NOT NULL,
  PRIMARY KEY (`id_detail`),
  UNIQUE KEY `uq_nota_produk` (`id_transaksi_sembako`,`id_produk`),
  KEY `idx_dts_transaksi` (`id_transaksi_sembako`),
  KEY `idx_dts_produk` (`id_produk`),
  CONSTRAINT `fk_dts_produk` FOREIGN KEY (`id_produk`) REFERENCES `unit_usaha_sembako` (`id_produk`) ON UPDATE CASCADE,
  CONSTRAINT `fk_dts_transaksi` FOREIGN KEY (`id_transaksi_sembako`) REFERENCES `transaksi_sembako` (`id_transaksi_sembako`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=22 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SET character_set_client = @saved_cs_client;

--
-- Table structure for table `jenis_simpanan`
--

DROP TABLE IF EXISTS `jenis_simpanan`;
SET @saved_cs_client     = @@character_set_client;
SET character_set_client = utf8mb4;
CREATE TABLE `jenis_simpanan` (
  `id_jenis_simpanan` int(11) NOT NULL AUTO_INCREMENT,
  `kode_jenis` varchar(10) NOT NULL,
  `nama_simpanan` varchar(60) NOT NULL,
  `nominal_wajib` decimal(15,2) NOT NULL DEFAULT 0.00,
  `keterangan` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`id_jenis_simpanan`),
  UNIQUE KEY `uk_kode_jenis` (`kode_jenis`)
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SET character_set_client = @saved_cs_client;

--
-- Table structure for table `pengajuan_pinjaman`
--

DROP TABLE IF EXISTS `pengajuan_pinjaman`;
SET @saved_cs_client     = @@character_set_client;
SET character_set_client = utf8mb4;
CREATE TABLE `pengajuan_pinjaman` (
  `id_pinjaman` int(11) NOT NULL AUTO_INCREMENT,
  `nomor_pinjaman` varchar(35) NOT NULL,
  `id_anggota` int(11) NOT NULL,
  `id_pengurus_verifikator` int(11) DEFAULT NULL,
  `tanggal_pengajuan` date NOT NULL,
  `tanggal_disetujui` date DEFAULT NULL,
  `saldo_pokok_wajib_saat_pengajuan` decimal(15,2) NOT NULL,
  `batas_maksimal_pinjaman` decimal(15,2) NOT NULL,
  `jumlah_pinjaman` decimal(15,2) NOT NULL,
  `suku_bunga_persen` decimal(5,2) NOT NULL,
  `tenor_bulan` int(11) NOT NULL,
  `total_tagihan` decimal(15,2) NOT NULL,
  `sisa_tagihan` decimal(15,2) NOT NULL,
  `keperluan` varchar(255) DEFAULT NULL,
  `status_pinjaman` enum('diajukan','aktif','lunas','ditolak') NOT NULL DEFAULT 'diajukan',
  PRIMARY KEY (`id_pinjaman`),
  UNIQUE KEY `uk_nomor_pinjaman` (`nomor_pinjaman`),
  KEY `idx_pp_anggota` (`id_anggota`),
  KEY `idx_pp_pengurus` (`id_pengurus_verifikator`),
  CONSTRAINT `fk_pp_anggota` FOREIGN KEY (`id_anggota`) REFERENCES `anggota_desa` (`id_anggota`) ON UPDATE CASCADE,
  CONSTRAINT `fk_pp_pengurus` FOREIGN KEY (`id_pengurus_verifikator`) REFERENCES `pengurus` (`id_pengurus`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=17 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SET character_set_client = @saved_cs_client;

--
-- Table structure for table `pengurus`
--

DROP TABLE IF EXISTS `pengurus`;
SET @saved_cs_client     = @@character_set_client;
SET character_set_client = utf8mb4;
CREATE TABLE `pengurus` (
  `id_pengurus` int(11) NOT NULL AUTO_INCREMENT,
  `nip_pengurus` varchar(25) NOT NULL,
  `nama_pengurus` varchar(120) NOT NULL,
  `jabatan` enum('Ketua','Sekretaris','Bendahara','Admin Simpan Pinjam','Kasir Sembako') NOT NULL,
  `username` varchar(50) NOT NULL,
  `password` varchar(255) NOT NULL,
  `no_hp` varchar(20) DEFAULT NULL,
  `status_aktif` tinyint(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (`id_pengurus`),
  UNIQUE KEY `uk_nip_pengurus` (`nip_pengurus`),
  UNIQUE KEY `uk_username` (`username`)
) ENGINE=InnoDB AUTO_INCREMENT=11 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SET character_set_client = @saved_cs_client;

--
-- Table structure for table `transaksi_sembako`
--

DROP TABLE IF EXISTS `transaksi_sembako`;
SET @saved_cs_client     = @@character_set_client;
SET character_set_client = utf8mb4;
CREATE TABLE `transaksi_sembako` (
  `id_transaksi_sembako` int(11) NOT NULL AUTO_INCREMENT,
  `nomor_nota` varchar(35) NOT NULL,
  `id_anggota` int(11) NOT NULL,
  `id_pengurus` int(11) NOT NULL,
  `tanggal_belanja` datetime NOT NULL DEFAULT current_timestamp(),
  `total_belanja` decimal(15,2) NOT NULL,
  `metode_pembayaran` enum('Tunai','Potong Simpanan Sukarela','Kredit Anggota') NOT NULL DEFAULT 'Tunai',
  PRIMARY KEY (`id_transaksi_sembako`),
  UNIQUE KEY `uk_nomor_nota` (`nomor_nota`),
  KEY `idx_sembako_anggota` (`id_anggota`),
  KEY `idx_sembako_pengurus` (`id_pengurus`),
  CONSTRAINT `fk_sembako_anggota` FOREIGN KEY (`id_anggota`) REFERENCES `anggota_desa` (`id_anggota`) ON UPDATE CASCADE,
  CONSTRAINT `fk_sembako_pengurus` FOREIGN KEY (`id_pengurus`) REFERENCES `pengurus` (`id_pengurus`) ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=17 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SET character_set_client = @saved_cs_client;

--
-- Table structure for table `transaksi_simpanan`
--

DROP TABLE IF EXISTS `transaksi_simpanan`;
SET @saved_cs_client     = @@character_set_client;
SET character_set_client = utf8mb4;
CREATE TABLE `transaksi_simpanan` (
  `id_transaksi_simpanan` int(11) NOT NULL AUTO_INCREMENT,
  `kode_transaksi` varchar(35) NOT NULL,
  `id_anggota` int(11) NOT NULL,
  `id_jenis_simpanan` int(11) NOT NULL,
  `id_pengurus` int(11) NOT NULL,
  `tanggal_transaksi` datetime NOT NULL DEFAULT current_timestamp(),
  `jenis_mutasi` enum('setor','tarik') NOT NULL,
  `nominal` decimal(15,2) NOT NULL,
  `keterangan` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`id_transaksi_simpanan`),
  UNIQUE KEY `uk_kode_transaksi_smp` (`kode_transaksi`),
  KEY `idx_ts_anggota` (`id_anggota`),
  KEY `idx_ts_jenis` (`id_jenis_simpanan`),
  KEY `idx_ts_pengurus` (`id_pengurus`),
  CONSTRAINT `fk_ts_anggota` FOREIGN KEY (`id_anggota`) REFERENCES `anggota_desa` (`id_anggota`) ON UPDATE CASCADE,
  CONSTRAINT `fk_ts_jenis` FOREIGN KEY (`id_jenis_simpanan`) REFERENCES `jenis_simpanan` (`id_jenis_simpanan`) ON UPDATE CASCADE,
  CONSTRAINT `fk_ts_pengurus` FOREIGN KEY (`id_pengurus`) REFERENCES `pengurus` (`id_pengurus`) ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=21 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SET character_set_client = @saved_cs_client;

--
-- Table structure for table `unit_usaha_sembako`
--

DROP TABLE IF EXISTS `unit_usaha_sembako`;
SET @saved_cs_client     = @@character_set_client;
SET character_set_client = utf8mb4;
CREATE TABLE `unit_usaha_sembako` (
  `id_produk` int(11) NOT NULL AUTO_INCREMENT,
  `kode_barang` varchar(25) NOT NULL,
  `nama_barang` varchar(120) NOT NULL,
  `kategori` enum('Sembako','Kebutuhan Rumah Tangga','Sarana Tani') NOT NULL DEFAULT 'Sembako',
  `satuan` varchar(25) NOT NULL,
  `harga_anggota` decimal(15,2) NOT NULL,
  `stok` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id_produk`),
  UNIQUE KEY `uk_kode_barang` (`kode_barang`),
  CONSTRAINT `chk_stok_nonnegatif` CHECK (`stok` >= 0)
) ENGINE=InnoDB AUTO_INCREMENT=11 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SET character_set_client = @saved_cs_client;
SET TIME_ZONE=@OLD_TIME_ZONE;

SET SQL_MODE=@OLD_SQL_MODE;
SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS;
SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS;
SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT;
SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS;
SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION;
/*M!100616 SET NOTE_VERBOSITY=@OLD_NOTE_VERBOSITY */;

-- Dump completed on 2026-12-10 23:21:58
