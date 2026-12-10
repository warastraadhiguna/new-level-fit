# Data pegawai absensi terpisah

## Pegawai mobile / semua cabang

Centang **Semua cabang (pegawai mobile)** pada form pegawai untuk menyimpan
`all_branch=1`. Default `0` mempertahankan pegawai lama hanya di cabang asal.
Pegawai mobile tampil dan dapat dikelola pada Data Pegawai di seluruh cabang,
termasuk akses foto serta enrollment wajah sesuai izin role dan aktivasi fitur cabang.
Cabang asal tidak berubah saat pegawai diedit dari cabang lain.

Perbarui kode aplikasi utama **dan** `face-attendance/laravel` untuk mengaktifkan
absensi lintas cabang. Tetap gunakan satu pegawai dan satu profil wajah. Catatan
absensi mengikuti cabang perangkat tempat absen; masuk di cabang A dan pulang
di cabang B diperbolehkan. Batas satu masuk/pulang per hari tetap berlaku secara
global per pegawai. Perangkat harus tetap diaktivasi. Pegawai nonaktif/dihapus
sementara tetap tidak dapat absen, meskipun `all_branch=1`.

Jalankan satu kali pada database bersama absensi / `face_enrollment`:

```sql
ALTER TABLE `employees` ADD COLUMN `all_branch` TINYINT(1) NOT NULL DEFAULT 0;
```

File SQL: `database/sql/2026_11_13_employee_all_branch.sql`. Alternatif migration
`2026_11_13_000002_add_all_branch_to_employees.php` tersedia di kedua aplikasi;
gunakan salah satu cara pada database yang sama. Migration melewati kolom yang
sudah ada. Terapkan kolom sebelum kode baru dipakai.

## Foto dan informasi pekerjaan

Form tambah/edit memakai modal seperti Staff. Tersedia foto pegawai, foto KTP,
kategori jabatan (PT, CS, HR, Finance), tanggal mulai kerja,
tanggal resign, serta catatan (maksimal 5.000 karakter). Kolom tambahan opsional
agar data pegawai lama tetap dapat digunakan. Tanggal resign tidak boleh sebelum
tanggal mulai kerja. Status aktif/nonaktif tetap diatur melalui pilihan Status.

Upload menerima JPG/PNG/WebP, maksimal 5 MB per foto. File disimpan di disk local
(`storage/app/employees`), di luar storage publik. Akses foto/KTP mengikuti izin
Data Pegawai, aktivasi fitur cabang, dan cabang login. File lama dipertahankan
jika tidak ada pengganti, dan diganti setelah perubahan database berhasil.
Hapus sementara mempertahankan dokumen; dokumen tidak dipakai sebagai enrollment wajah.

Untuk memulihkan pegawai, buka tab **Dihapus Sementara** di Employees dan pilih
**Pulihkan**. Aksi ini mengikuti izin Update Data Pegawai dan akses cabang.
ID Mesin, kode, riwayat, dan status Aktif/Nonaktif dipertahankan.

Owner dapat memilih **Hapus Permanen** untuk pegawai dalam tab yang sama.
Pegawai yang masih terkait absensi, log mesin, jadwal shift, izin/cuti, atau
pemetaan ID lama yang berbeda harus tetap diarsipkan. Penghapusan permanen
juga membersihkan foto dan dokumen pegawai yang tersimpan.

Sebelum memakai field baru, jalankan hanya migration berikut:

```sh
php artisan migrate --path=database/migrations/2026_11_13_000001_add_employment_details_to_employees.php
php artisan optimize:clear
```

Migration menggunakan koneksi `face_enrollment`, memeriksa kolom yang sudah ada,
dan tidak menghapus data lama. Alternatif SQL manual pada database yang sama:
`database/sql/2026_11_13_employee_employment_details.sql`. Tidak perlu menjalankan
kedua cara sekaligus. Dokumen disimpan di aplikasi utama, sehingga folder file
tersebut perlu ikut dalam backup aplikasi.

Menu Staff → Data Pegawai (`/employees`) dikelola Owner/Admin pada cabang login,
dengan pengaturan wajah cabang aktif. Bisa tambah, cari, edit, nonaktifkan, atau
hapus sementara. Kode pegawai unik termasuk pada pegawai yang dihapus sementara;
kode tidak boleh dipakai ulang untuk identitas lain. Cabang selalu dari akun login,
bukan nilai yang dikirim form. Data ini tidak membuat akun login, trainer atau user.

Tabel employees pada koneksi face_enrollment adalah sumber identitas absensi baru.
Face profile tetap di face_attendance_employees, dihubungkan source_employee_id.
source_user_id lama dipertahankan hanya untuk histori. Tidak ada relasi otomatis,
salin data user, atau pemindahan embedding berdasarkan nama/ID yang kebetulan sama.
Riwayat dan foto audit lama tetap tersedia, dengan foreign key profile lama.

## Deployment database manual

1. Backup database bersama yang digunakan absensi dan face_enrollment utama.
2. Jalankan database/sql/2026_11_04_independent_employees.sql setelah memilih database tujuan. Skrip membuat tabel profil wajah jika belum
   tersedia dan menambahkan source_employee_id hanya jika belum ada. Jika masih
   memakai tabel face_demo_*, lakukan rename terlebih dahulu. Untuk instalasi
   absensi baru, tabel face_attendance_records dan face_attendance_devices tetap
   perlu disiapkan melalui skema dasar absensi. Tidak perlu mengeksekusi ulang
   migration historis atau menjalankan migrate:fresh. Dua aplikasi menyediakan
   migration yang sama dengan pengecekan tabel/kolom untuk instalasi via artisan;
   cukup terapkan pada satu database bersama, bukan dua database berbeda.
3. Deploy kode utama dan absensi pada jendela pembaruan yang sama. Jangan hanya
   memperbarui salah satu: keduanya harus menggunakan sumber employees baru.
4. Tambah data pegawai dari Staff → Data Pegawai, lalu enroll masing-masing.
   Enrollment user lama tidak memberi hak absensi setelah perubahan sumber data.
5. Uji masuk/pulang menggunakan perangkat yang sudah aktif. Aktivasi perangkat
   tidak perlu diulang; tabel perangkat tidak diubah.

is_active=false atau deleted_at terisi menolak enrollment dan absensi, termasuk
jika pegawai dinonaktifkan ketika foto sedang diproses. Tidak ada sinkronisasi user
melalui db:seed lagi. Jangan menautkan ID user ke source_employee_id secara massal.

SQL tidak menyentuh users, trainers, data wajah lama, atau riwayat absensi.

## Ulang tahun pegawai

Kolom born (DATE, nullable) menyimpan tanggal lahir. Isi/ubah pada Data Pegawai;
tanggal tidak valid atau masa depan ditolak. Pegawai lama tetap bernilai NULL,
tidak diberi tanggal lahir buatan. Tanggal dapat dikosongkan kembali.

Pengingat di atas daftar menampilkan pegawai aktif, belum dihapus sementara, pada
cabang login: hari ini, besok dan 2 hari lagi. Pengingat mencakup seluruh cabang,
tidak mengikuti pencarian atau pagination. Tautan membuka edit pegawai terkait.
Perhitungan tanggal memakai Asia/Jakarta, melintasi pergantian tahun; ulang tahun
29 Februari diperingati pada 1 Maret jika tahun berjalan bukan tahun kabisat.

Jalankan SQL berikut di database bersama sebelum memperbarui aplikasi utama:
`database/sql/2026_11_05_employee_birthdays.sql`. Jika born sudah ada, lewati ALTER. Migration
2026_11_05_000001_add_born_to_employees.php tersedia pada kedua aplikasi, cukup
terapkan sekali pada database bersama. Halaman absensi tidak menampilkan tanggal
lahir pegawai. Fitur pengingat mengikuti izin Data Pegawai yang sudah ada.
