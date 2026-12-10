<?php
declare(strict_types=1);

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

$autoload = __DIR__ . '/vendor/autoload.php';
if (is_file($autoload)) {
    require_once $autoload;
}

if (class_exists(Dotenv\Dotenv::class) && is_file(__DIR__ . '/.env')) {
    Dotenv\Dotenv::createImmutable(__DIR__)->safeLoad();
}

$env = static function (string $key, ?string $default = null): ?string {
    $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);
    return is_string($value) && $value !== '' ? $value : $default;
};

$host = $env('DB_HOST', '127.0.0.1');
$db = $env('DB_NAME', 'kopdes');
$user = $env('DB_USER');
$pass = $env('DB_PASS', '');
$charset = 'utf8mb4';

if ($user === null) {
    http_response_code(500);
    exit('DB_USER belum diatur. Isi file .env atau environment variable.');
}

try {
    $pdo = new PDO("mysql:host={$host};dbname={$db};charset={$charset}", $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $pdo->exec("SET time_zone = '+07:00'");
} catch (PDOException $e) {
    error_log('Database connection failed: ' . $e->getMessage());
    http_response_code(500);
    exit('Koneksi database gagal. Periksa konfigurasi DB_HOST, DB_NAME, DB_USER, dan DB_PASS.');
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function csrfField(): string
{
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') . '">';
}

function verifyCsrf(): void
{
    $token = $_POST['csrf_token'] ?? '';
    if (!is_string($token) || !hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
        throw new RuntimeException('Sesi formulir tidak valid. Muat ulang halaman dan coba lagi.');
    }
}

function rupiah(int|float|string $angka): string
{
    return 'Rp ' . number_format((float)$angka, 0, ',', '.');
}

function getSaldoPokokWajib(PDO $pdo, int $id_anggota): float
{
    $stmt = $pdo->prepare("SELECT COALESCE(SUM(CASE WHEN jenis_mutasi='setor' THEN nominal ELSE -nominal END),0) FROM transaksi_simpanan WHERE id_anggota=? AND id_jenis_simpanan IN (1,2)");
    $stmt->execute([$id_anggota]);
    return (float)$stmt->fetchColumn();
}

function getSaldoSukarela(PDO $pdo, int $id_anggota): float
{
    $stmt = $pdo->prepare("SELECT COALESCE(SUM(CASE WHEN jenis_mutasi='setor' THEN nominal ELSE -nominal END),0) FROM transaksi_simpanan WHERE id_anggota=? AND id_jenis_simpanan=3");
    $stmt->execute([$id_anggota]);
    return (float)$stmt->fetchColumn();
}

function newCode(string $prefix): string
{
    return $prefix . '-' . date('ymdHis') . '-' . strtoupper(bin2hex(random_bytes(3)));
}

function requireActiveOfficer(PDO $pdo, int $id, array $roles): array
{
    $stmt = $pdo->prepare('SELECT id_pengurus, nama_pengurus, jabatan FROM pengurus WHERE id_pengurus=? AND status_aktif=1');
    $stmt->execute([$id]);
    $officer = $stmt->fetch();
    if (!$officer || !in_array($officer['jabatan'], $roles, true)) {
        throw new RuntimeException('Pengurus tidak aktif atau tidak memiliki kewenangan untuk proses ini.');
    }
    return $officer;
}

function requireActiveMember(PDO $pdo, int $id, bool $lock = false): array
{
    $stmt = $pdo->prepare('SELECT id_anggota, status_anggota FROM anggota_desa WHERE id_anggota=?' . ($lock ? ' FOR UPDATE' : ''));
    $stmt->execute([$id]);
    $member = $stmt->fetch();
    if (!$member || $member['status_anggota'] !== 'aktif') {
        throw new RuntimeException('Anggota tidak ditemukan atau berstatus nonaktif.');
    }
    return $member;
}
