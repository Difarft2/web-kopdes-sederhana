# Menjalankan KDMP dengan Docker

Stack ini menjalankan aplikasi PHP + Apache dan MariaDB dalam dua container terpisah. Data MariaDB disimpan pada named volume Docker bernama `kopdes_data`.

## Prasyarat

- Docker Engine
- Docker Compose v2 (perintah `docker compose`)

## Konfigurasi awal

1. Buat file environment lokal dari contoh:

   ```bash
   cp .env.docker.example .env.docker
   ```

2. Edit `.env.docker` dan ganti `DB_PASS` serta `DB_ROOT_PASSWORD` dengan password yang kuat dan berbeda. Jangan commit file `.env.docker` ke Git.

3. Pastikan file `kopdes.sql` tersedia di root repository.

## Build dan jalankan

Build image aplikasi dan jalankan kedua container:

```bash
docker compose --env-file .env.docker up -d --build
```

Lihat status container:

```bash
docker compose ps
```

Lihat log aplikasi dan database:

```bash
docker compose logs -f app db
```

Dengan konfigurasi default, aplikasi tersedia di:

```
http://127.0.0.1:8080
```

Port aplikasi default hanya di-bind ke localhost. Untuk VPS dengan Nginx/CloudPanel, arahkan reverse proxy ke `127.0.0.1:8080`. Jika memang ingin mengakses port aplikasi secara langsung dari jaringan, ubah `APP_BIND=0.0.0.0` di `.env.docker` dan atur firewall dengan benar.

## Inisialisasi database

Pada boot pertama dengan volume database yang masih kosong, image MariaDB akan menjalankan `kopdes.sql` secara otomatis melalui direktori `/docker-entrypoint-initdb.d`. Skrip tersebut berisi perintah `DROP DATABASE IF EXISTS kopdes` lalu membuat ulang database dan mengisi data contoh.

**Penting:** inisialisasi tersebut ditujukan hanya untuk database Docker baru yang kosong. Jangan arahkan skrip ini ke database produksi atau database yang sudah berisi data penting. MariaDB tidak menjalankan ulang skrip init ketika volume sudah berisi database.

## Perintah operasional

Stop container tanpa menghapus data:

```bash
docker compose down
```

Jalankan kembali:

```bash
docker compose --env-file .env.docker up -d
```

Pantau log:

```bash
docker compose logs -f
```

Build ulang image aplikasi setelah perubahan source:

```bash
docker compose --env-file .env.docker up -d --build app
```

## Backup database

Buat backup SQL:

```bash
docker compose exec -T db sh -c 'mariadb-dump -u root -p"$MARIADB_ROOT_PASSWORD" "$MARIADB_DATABASE"' > backup-kopdes.sql
```

Simpan file backup di lokasi aman di luar container.

## Catatan keamanan dan data

- Database tidak mempublikasikan port ke host; hanya container aplikasi yang dapat mengaksesnya melalui jaringan internal Docker.
- Jangan commit `.env.docker`, password, atau file backup ke repository.
- Named volume `kopdes_data` menjaga data tetap ada saat container dihentikan atau dibuat ulang.
- **Jangan menjalankan `docker compose down -v` kecuali memang ingin menghapus volume dan seluruh data database.**
- Untuk deployment produksi, gunakan HTTPS pada reverse proxy, backup rutin, password kuat, dan batasi akses administratif server.
