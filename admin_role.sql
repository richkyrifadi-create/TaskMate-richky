-- Halaman admin (OPSIONAL).
-- Jalankan sekali di phpMyAdmin (tab SQL) pada database TaskMate.
-- Aman walau file PHP baru belum di-upload: kode lama tidak membaca kolom ini.
-- 1) Tambah kolom role di tabel users. Semua akun yang sudah ada otomatis jadi 'user'.
ALTER TABLE users ADD COLUMN role VARCHAR(10) NOT NULL DEFAULT 'user' AFTER password;
-- 2) Jadikan akunmu admin. GANTI email di bawah dengan email akun TaskMate kamu dulu!
UPDATE users SET role = 'admin' WHERE email = 'email-kamu@contoh.com';
