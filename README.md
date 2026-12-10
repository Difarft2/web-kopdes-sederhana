# Sistem Informasi Koperasi Desa Merah Putih (KDMP)

Aplikasi web manajemen operasional **Koperasi Desa Merah Putih (KDMP)** yang dirancang menggunakan arsitektur basis data relasional ternormalisasi hingga **3NF (9 Tabel Fisik, 11 Foreign Key)**. Sistem ini melayani operasional harian pengurus koperasi sekaligus transparansi layanan bagi anggota desa.

Repositori: [https://github.com/Difarft2/web-kopdes-sederhana](https://github.com/Difarft2/web-kopdes-sederhana)

---

## Fitur Utama Sistem

### 1. Sisi Superadmin & Pengurus Koperasi
* **Dashboard & Statistik Real-time:** Ringkasan total anggota aktif, akumulasi simpanan, pinjaman aktif, dan omzet unit usaha sembako.
* **Manajemen Data Master (CRUD):** Pengelolaan data `anggota_desa` (validasi NIK unik & wilayah Dusun/RW/RT), `pengurus` (Ketua, Sekretaris, Bendahara, Admin Simpan Pinjam, Kasir Sembako), kategori `jenis_simpanan`, dan katalog `unit_usaha_sembako`.
* **Transaksi Simpanan:** Pencatatan mutasi `setor` dan `tarik` untuk Simpanan Pokok (SP), Simpanan Wajib (SW), dan Simpanan Sukarela (SS).
* **Verifikasi Pinjaman & Angsuran:** Validasi pengajuan pinjaman otomatis berdasarkan plafon maksimal ($3 \times$ saldo Simpanan Pokok + Wajib), aturan maksimal 1 pinjaman aktif per anggota, serta pencatatan cicilan pokok, bunga, dan denda.
* **Kasir Unit Usaha Sembako:** Transaksi penjualan multi-item (`detail_transaksi_sembako`) dengan pengurangan stok otomatis dan dukungan metode pembayaran **Tunai**, **Potong Simpanan Sukarela**, maupun **Kredit Anggota**.
* **Laporan Analitik DQL:** Rekapitulasi simpanan per wilayah dusun, audit kelayakan plafon pinjaman, serta laporan transaksi harian.

### 2. Sisi Anggota Desa
* **Informasi Profil & Status Keanggotaan:** Melihat nomor registrasi anggota (`KDMP-XXX`), data domisili, serta status keaktifan anggota.
* **Cek Saldo & Mutasi Simpanan:** Memantau rincian akumulasi Simpanan Pokok, Simpanan Wajib, dan Simpanan Sukarela beserta riwayat transaksi setor/tarik.
* **Simulasi & Status Pengajuan Pinjaman:** Melihat batas plafon maksimal pinjaman yang dapat diajukan berdasarkan saldo pokok & wajib, memantau status verifikasi (`diajukan`, `aktif`, `lunas`, `ditolak`), serta sisa tagihan angsuran.
* **Riwayat Belanja Unit Usaha Sembako:** Melihat daftar nota transaksi belanja kebutuhan pokok beserta rincian item barang dan metode pembayarannya.

---

## Struktur Basis Data (9 Tabel - 3NF)

1. **`anggota_desa`** *(Master)* — Data identitas, NIK, dan domisili anggota koperasi.
2. **`pengurus`** *(Master)* — Data pengurus koperasi beserta peran otorisasi.
3. **`jenis_simpanan`** *(Master)* — Kategori simpanan (Pokok, Wajib, Sukarela) dan nominal bakunya.
4. **`unit_usaha_sembako`** *(Master)* — Katalog barang sembako, harga anggota, dan jumlah stok.
5. **`transaksi_simpanan`** *(Transaksi)* — Catatan mutasi penyetoran dan penarikan simpanan anggota.
6. **`pengajuan_pinjaman`** *(Transaksi)* — Berkas permohonan pinjaman, plafon, bunga, tenor, dan status pelunasan.
7. **`angsuran`** *(Transaksi)* — Riwayat pembayaran cicilan ke-*n* beserta komponen pokok, bunga, dan denda.
8. **`transaksi_sembako`** *(Transaksi)* — Header nota belanja sembako dan metode pembayaran.
9. **`detail_transaksi_sembako`** *(Associative M:N)* — Rincian item produk, kuantitas, harga terkunci, dan subtotal per nota.

---

## Prasyarat Sistem

* **PHP** >= 8.1 (dengan ekstensi `pdo_mysql` / `mysqli` aktif)
* **Composer** (untuk manajemen dependensi & pembacaan file `.env`)
* **MariaDB** >= 10.4 atau **MySQL** >= 8.0

---

## Panduan Instalasi & Menjalankan Proyek

1. **Clone Repositori**
   ```bash
   git clone https://github.com/Difarft2/web-kopdes-sederhana.git
   cd web-kopdes-sederhana
   ```

2. **Install Dependensi via Composer**
   ```bash
   composer install
   ```

3. **Konfigurasi Environment (`.env`)**
   Salin file contoh konfigurasi `.env.example` menjadi `.env` (atau buat file `.env` baru di folder root proyek):
   ```bash
   cp .env.example .env
   ```
   Sesuaikan kredensial koneksi database di dalam file `.env`:
   ```env
   DB_HOST=127.0.0.1
   DB_PORT=3306
   DB_DATABASE=kopdes
   DB_USERNAME=root
   DB_PASSWORD=
   ```

4. **Import Basis Data SQL**
   Buat database bernama `kopdes` di MariaDB/MySQL, lalu impor skrip lengkap yang mencakup struktur DDL, data dummy DML, dan kueri DQL:
   ```bash
   mysql -u root -p -e "CREATE DATABASE IF NOT EXISTS kopdes CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
   mysql -u root -p kopdes < database/kopdes_lengkap.sql
   ```
   *(Sesuaikan path file `.sql` dengan lokasi berkas SQL di dalam repositori Anda).*

5. **Jalankan Server Lokal PHP**
   Jalankan built-in web server PHP dari direktori root proyek:
   ```bash
   php -S localhost:8000
   ```
   *(Catatan: Jika `index.php` berada di dalam folder `public/`, gunakan perintah `php -S localhost:8000 -t public`).*

6. **Akses Aplikasi**
   Buka browser dan kunjungi alamat:
   ```text
   http://localhost:8000
   ```

---

## Tim Penyusun (Proyek Akhir Basis Data - Semester 1)

* **Chelsea Negar Kuncoro**  — *System Analyst* (Aturan Bisnis, DFD Konteks & Level 1, Normalisasi 3NF)
* **Dimas Fata Aridlul Ja**  — *Data Analyst / QA & Web Integration* (Kueri DQL Lanjutan, Laporan, Artikel IT-Edu, Integrasi Web)
* **Dhafin Rakhmat Sya'bani**  — *Database Designer* (ERD, CDM, PDM & Relasi M:N)
* **Rifani Rohman**  — *Database Developer* (Skrip DDL, Constraints & Data Dummy DML)

**Program Studi S1 Pendidikan Teknologi Informasi**  
Jurusan Teknik Informatika — Fakultas Teknik  
**Universitas Negeri Surabaya (2026)**  
*Dosen Pengampu: Muhammad Sonhaji Akbar, S.Pd., M.Kom.*