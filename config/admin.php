<?php
// Halaman admin.
// Fitur ini baru aktif kalau tabel users sudah punya kolom "role" (jalankan admin_role.sql).
// Kalau kolomnya belum ada, semua akun dianggap user biasa dan menu Admin tidak muncul.
function role_ready(PDO $pdo): bool {
    static $ready = null;
    if ($ready === null) {
        $ready = (bool)$pdo->query("SHOW COLUMNS FROM users LIKE 'role'")->fetch();
    }
    return $ready;
}
// Cek role selalu dari database (bukan dari session), jadi kalau role dicabut langsung berlaku.
function is_admin(PDO $pdo, int $uid): bool {
    if (!role_ready($pdo)) return false;
    $q = $pdo->prepare('SELECT role FROM users WHERE id = ?');
    $q->execute([$uid]);
    return $q->fetchColumn() === 'admin';
}
// Token CSRF: form hapus akun harus membawa token ini, supaya tidak bisa dipicu dari situs lain.
function csrf_token(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}
function csrf_valid(?string $token): bool {
    return is_string($token) && !empty($_SESSION['csrf']) && hash_equals($_SESSION['csrf'], $token);
}
// Hapus akun beserta semua tugas dan token reset password miliknya.
// Mengembalikan pesan untuk ditampilkan; akun sendiri dan akun admin lain tidak bisa dihapus.
function admin_delete_user(PDO $pdo, int $adminId, int $targetId): array {
    if ($targetId === $adminId) return ['error', 'Kamu tidak bisa menghapus akunmu sendiri.'];
    $q = $pdo->prepare('SELECT name, role FROM users WHERE id = ?');
    $q->execute([$targetId]);
    $target = $q->fetch();
    if (!$target) return ['error', 'Akun tidak ditemukan (mungkin sudah dihapus).'];
    if ($target['role'] === 'admin') return ['error', 'Akun admin lain tidak bisa dihapus dari sini.'];
    $pdo->beginTransaction();
    try {
        // Dihapus manual juga, jaga-jaga kalau foreign key di hosting tidak aktif.
        $pdo->prepare('DELETE FROM tasks WHERE user_id = ?')->execute([$targetId]);
        $pdo->prepare('DELETE FROM password_resets WHERE user_id = ?')->execute([$targetId]);
        $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$targetId]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        return ['error', 'Gagal menghapus akun. Coba lagi.'];
    }
    return ['success', 'Akun ' . $target['name'] . ' beserta semua tugasnya sudah dihapus.'];
}
