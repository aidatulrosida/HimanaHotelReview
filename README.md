# The Himana Hotel Review

## Admin keluhan tamu

Halaman admin menggunakan PHP 8.1+, ekstensi `pdo_mysql` dan `mbstring`, serta MySQL/MariaDB. Data disimpan di server agar dapat diakses lintas perangkat. Tabel keluhan dibuat otomatis saat halaman admin dibuka pertama kali.

1. Buat database MySQL, misalnya `himana_hotel`:

   ```sql
   CREATE DATABASE himana_hotel CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   ```

2. Salin `admin-config.example.php` menjadi `admin-config.php`, lalu isi host, nama database, dan kredensial database. Akun database perlu izin membuat tabel, membaca, dan menambahkan data. File konfigurasi ini diabaikan oleh Git.
3. Buat hash password admin menggunakan PHP CLI (terminal Laragon):

   ```text
   php -r "echo password_hash('GANTI_DENGAN_PASSWORD_AMAN', PASSWORD_DEFAULT), PHP_EOL;"
   ```

   Salin hash yang dihasilkan ke `admin_password_hash` di `admin-config.php`. Gunakan password unik yang kuat dan jangan menyimpan file konfigurasi di repositori.
4. Jalankan situs melalui server PHP dengan MySQL/MariaDB aktif, lalu buka `admin.php`. Admin dapat masuk, mencatat keluhan, melihat seluruh daftar, dan mengunduh semua data sebagai CSV.

Gunakan HTTPS saat situs diakses melalui internet. Halaman admin dan ekspor CSV hanya tersedia setelah admin masuk.
