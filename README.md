<p align="center">
  <img src="public/icon.svg" alt="Logo DnD" width="150">
</p>

<h1 align="center">DnD</h1>

<p align="center">
  <strong>Do and Done</strong><br>
  Aplikasi internal untuk mengelola struktur karyawan, KPI bulanan, aktivitas kerja,
  kehadiran, penilaian, jurnal harian, approval, leaderboard, dan reminder.
</p>

DnD menyediakan dua jalur penggunaan:

- **Admin panel Filament** di `/admin` untuk operasional berbasis web.
- **REST API v1** di `/api/v1` untuk integrasi dengan aplikasi lain.

Bahasa utama aplikasi adalah Bahasa Indonesia (locale `id`) dan seluruh perhitungan waktu memakai zona waktu `Asia/Jakarta`.

> [!IMPORTANT]
> DnD adalah aplikasi internal. API memakai autentikasi Sanctum dan endpoint domain utama menerapkan pemeriksaan role/scope untuk resource yang dapat mengubah atau menampilkan data per karyawan. Resource Filament umumnya memakai policy dan scoped query, tetapi custom widget, action, import, dan export belum semuanya memiliki guard yang setara. Jangan membuka aplikasi ke klien yang tidak tepercaya sebelum audit authorization selesai.

## Daftar isi

- [Tujuan dan scope](#tujuan-dan-scope)
- [Fitur utama](#fitur-utama)
- [Role dan hak akses](#role-dan-hak-akses)
- [Cara kerja aplikasi](#cara-kerja-aplikasi)
- [Arsitektur](#arsitektur)
- [Tech stack](#tech-stack)
- [Persiapan development](#persiapan-development)
- [Konfigurasi environment](#konfigurasi-environment)
- [Menjalankan aplikasi](#menjalankan-aplikasi)
- [API dan dokumentasi](#api-dan-dokumentasi)
- [Scheduler dan reminder KPI](#scheduler-dan-reminder-kpi)
- [Deployment](#deployment)
- [Workflow development](#workflow-development)
- [Testing dan quality check](#testing-dan-quality-check)
- [Batasan dan technical debt](#batasan-dan-technical-debt)
- [Troubleshooting](#troubleshooting)

## Tujuan dan scope

DnD menyatukan proses pengelolaan performa dan pekerjaan karyawan dalam satu sistem. Alur utamanya dimulai dari struktur organisasi dan hubungan atasan, dilanjutkan dengan pembuatan KPI, pengisian realisasi, input kehadiran dan penilaian, lalu ditampilkan sebagai checklist dan leaderboard.

### Termasuk dalam scope

- Master area, divisi, posisi, role, kategori KPI, dan indikator KPI.
- Data karyawan, struktur atasan, arsip pengguna, serta import/export.
- KPI bulanan, target, realisasi, extra task, penilaian, dan penguncian periode.
- Kehadiran bulanan dan penilaian perilaku karyawan.
- Aktivitas terstruktur harian, mingguan, dan bulanan.
- Jurnal kerja harian berbentuk narasi dan rekap per periode.
- Pengajuan tugas dan alur approve/reject.
- Cutpoint, overopen, dashboard, leaderboard, dan laporan.
- Reminder KPI melalui email dan WhatsApp.
- API internal untuk seluruh domain utama.

### Di luar scope implementasi saat ini

- Payroll, reimbursement, saldo cuti, dan proses HRIS penuh.
- Aplikasi mobile atau frontend publik terpisah; repository ini berisi panel Filament dan API backend.
- SSO, registrasi publik, dan reset password mandiri. Registrasi serta reset password pada panel sengaja dinonaktifkan.
- Approval khusus jurnal harian. Jurnal tidak memiliki status `PENDING`, `APPROVED`, atau `REJECTED`.
- File PDF/DOCX native untuk rekap jurnal. Format saat ini dijelaskan pada bagian [Jurnal harian](#4-jurnal-harian).
- Pipeline CI/CD penuh (quality gate otomatis sebelum deploy); saat ini GitHub Actions hanya menjaga alur PR `staging -> main`, dan deploy dijalankan VitoDeploy.

## Fitur utama

Ketersediaan modul pada setiap surface saat ini:

| Modul | Panel `/admin` | API v1 | Keterangan |
|---|:---:|:---:|---|
| Dashboard KPI dan leaderboard | Ya | Ya | Leaderboard panel terlihat oleh semua user yang dapat masuk panel |
| KPI, checklist, dan extra task | Ya | Sebagian | API memiliki KPI/detail CRUD dan checklist read; mutasi detail KPI di API ikut lock periode, tetapi roll-up extra task hanya ada di panel |
| Kehadiran | Ya | Ya | Data per karyawan dan periode |
| Penilaian karyawan | Ya | Ya | Empat aspek; panel dan import menerima nilai 0–5, API menerima 1–5 |
| Jurnal harian | Ya | Ya | Jurnal pribadi dan pemantauan tim |
| User dan struktur organisasi | Ya | Ya | Role, area, divisi, posisi, atasan, bulk update posisi, dan panduan mutasi |
| Import/export | Ya | Sebagian | Excel, JSON karyawan, dan berbagai laporan |
| Reminder email/WhatsApp | Pengaturan | Ya | Eksekusi juga tersedia melalui command scheduler |
| Cutpoint | Ya | Ya | Mengurangi nilai leaderboard web |
| Daily/Weekly/Monthly activity | Tidak | Ya | Fitur API-only saat ini |
| Request approval | Tidak | Ya | Fitur API-only saat ini |
| Overopen | Tidak | Ya | Fitur API-only saat ini |

> [!NOTE]
> **Activity** dan **Work Journal** adalah dua konsep berbeda. Activity menyimpan task terstruktur harian, mingguan, dan bulanan beserta status; log bertingkat saat ini khusus daily activity. Work Journal menyimpan uraian pekerjaan bebas per hari untuk riwayat dan rekap.

## Role dan hak akses

Role awal dari seeder adalah `ADMIN`, `STAFF`, `TEAM LEADER`, `COORDINATOR`, `MANAGER`, `CHIEF`, dan `BOD`.

"Role" di aplikasi ini adalah **Jabatan**: tabel `job_levels` (dulu `roles`), model `App\Models\JobLevel`, menu **Settings > Jabatan** (`/admin/roles`). Kolom `users.role_id`, relasi `User::role()`, dan field API `role{id,name}` / `role_id` sengaja tetap memakai nama lama.

### Jabatan dan Peran (role spatie)

Sejak Filament Shield + `spatie/laravel-permission` dipasang ada dua hal yang sama-sama disebut "role":

| | Jabatan | Peran |
|---|---|---|
| Menu | **Settings > Jabatan** (`/admin/roles`) | **Settings > Peran** (`/admin/shield/roles`) |
| Tabel / model | `job_levels` / `App\Models\JobLevel` | `roles`, `permissions`, pivot spatie / `Spatie\Permission\Models\Role` |
| Di model `User` | `role()` (tunggal), `role_id` | `roles()` (jamak, trait `HasRoles`) |
| Policy | `JobLevelPolicy` | `RolePolicy`, hanya super admin |
| Menentukan | urutan Jabatan dan, lewat Jabatan `ADMIN` + akses data, siapa admin | permission di bawah |

**Yang memutuskan akses tetap `DataAccessService`** dan policy di `app/Policies`. "Data mana" (badan usaha, tim) selalu dihitung di sana; "siapa ADMIN / super admin" dibaca menurut `ACCESS_DRIVER` (lihat [Beralih ke role spatie](#beralih-ke-role-spatie-access_driver)): bawaan `legacy` membaca Jabatan `ADMIN` + `users.data_access`. Permission Shield hanya lapisan "boleh apa" di atasnya, dan hanya untuk tiga hal di bawah. KPI, karyawan, penilaian, dan modul lain **tidak** diatur permission: halaman Peran tidak menawarkan permission untuk resource di luar master data, halaman, atau widget.

Halaman Peran menawarkan tepat permission berikut, dan hanya ini yang diperiksa kode (di kedua nilai `ACCESS_DRIVER`; dijaga `ShieldPermissionCatalogTest`):

**1. Lima permission keamanan** (tab permission custom). Hanya syarat tambahan: baru berlaku bagi akun dengan jangkauan data penuh (super admin). Mencentangnya untuk `Admin Badan Usaha` atau peran buatan sendiri tidak memberi akses apa pun.

| Permission | Label di halaman Peran | Dipakai untuk |
|---|---|---|
| `View:Horizon` | Lihat Horizon (termasuk retry job) | membuka `/horizon` |
| `View:LogViewer` | Lihat Log Viewer | membuka `/log-viewer` |
| `Download:LogViewer` | Unduh file log | unduh log (butuh `View:LogViewer` juga) |
| `Delete:LogViewer` | Hapus file log | hapus log (butuh `View:LogViewer` juga) |
| `Impersonate:User` | Masuk sebagai akun lain | aksi "Masuk sebagai" di menu Karyawan |

**2. Dua permission akses khusus** (tab permission custom). Berbeda dari yang lain, keduanya **memberi** akses kepada pemegangnya tanpa syarat jangkauan data. Dulu ditulis di policy untuk username `darkini` dan user id 3; migrasi `2026_12_06_130000_grant_special_access_and_master_data_permissions` memberikannya langsung ke akun yang sama (bila ada), jadi akses kedua akun itu tidak berubah.

| Permission | Label di halaman Peran | Memberi |
|---|---|---|
| `ManageAll:Attendance` | Kelola kehadiran seluruh karyawan | data kehadiran semua badan usaha (lihat, catat, ubah, hapus, import/export), seperti super admin, tanpa menjadi ADMIN |
| `ManageTeam:Cutpoint` | Kelola potongan poin tim | bagi akun bukan ADMIN: lihat, buat, ubah, hapus potongan poin bawahan approval-nya (langsung + satu level). Untuk akun ADMIN tidak berpengaruh |

- Data login (username, password, No. HP) pemegang `ManageAll:Attendance` hanya bisa diubah super admin (`UserPolicy::changeCredentials`), dan akun itu tidak bisa dimasuki ("Masuk sebagai") oleh akun dengan jangkauan terbatas. Username `darkini` sendiri tidak lagi memberi akses apa pun, tetapi tetap dicadangkan: hanya super admin yang boleh memberikannya ke sebuah akun (form Karyawan, API tambah dan ubah karyawan).
- Belum ada layar untuk memasang peran buatan sendiri atau permission langsung ke akun. Memberi akses khusus ke akun lain dilakukan dari `php artisan tinker`: `App\Models\User::where('username', '...')->firstOrFail()->givePermissionTo('ManageAll:Attendance')` (mencabut: `revokePermissionTo`).

**3. Permission master data** (tab resource): `Create:X`, `Update:X`, `Delete:X` untuk `Area`, `Divisi`, `Position`, `JobLevel` (Jabatan), `ApprovalRule`, `AttendanceComponent`, `ScoringRule`, `KpiCategory`, dan `KpiDescription`; daftarnya di [`app/Support/MasterDataPermissions.php`](app/Support/MasterDataPermissions.php).

- Policy tetap menentukan jangkauan data: master data hanya dikelola super admin. Permission ini syarat tambahan untuk **menulis**; melihat tidak diatur permission. `Delete:X` juga mencakup hapus massal, pulihkan, dan hapus permanen; `Update:AttendanceComponent` mencakup nonaktifkan komponen; `Update:ScoringRule` mencakup ubah nama/catatan versi terkunci. API master (`/api/v1/master/areas|divisis|positions`) memakai policy yang sama, jadi ikut aturan ini.
- Bawaan tidak mengubah apa pun: migrasi memberikan semua key ke `super_admin` dan `Admin Badan Usaha`. Mencabut centang dari `super_admin` benar-benar mencabut hak itu dari semua super admin. Centang pada `Admin Badan Usaha` atau peran lain saat ini tidak berpengaruh, karena aturan jangkauan data sudah menolak akun selain super admin.
- Larangan lain di policy tetap berlaku bagi pemegang permission: versi aturan penilaian yang terkunci, komponen kehadiran yang sudah dipakai, Jabatan `ADMIN` terakhir.
- **Jeda deploy:** syarat ini baru berlaku setelah baris permission-nya ada (`User::holdsMasterDataPermission()`). Di antara `git pull` dan `migrate` barisnya belum ada, jadi super admin tetap bisa menulis master data seperti sebelumnya. Kelonggaran ini hanya untuk key master data di atas; lima permission keamanan dan dua akses khusus ditolak selama barisnya belum ada. Akibatnya menghapus baris permission master data dengan tangan sama dengan mematikan syaratnya; jangan dihapus.
- `KpiReminderSetting` (Pengaturan Pengingat KPI) tidak diatur permission: resource itu tidak punya policy.
- Pengecualian terarah: tambah Posisi langsung dari form Karyawan / Tim Saya tetap terbuka untuk editor yang berhak mengelola karyawan (`UsersFilamentScopeTest::test_inline_position_creation_is_unchanged_for_every_editor`), tambah deskripsi KPI langsung dari form KPI tetap terbuka untuk akun yang berhak membuat atau mengubah KPI tersebut (`KpiScopeTest::test_inline_kpi_description_creation_is_available_to_authorized_kpi_editors`), dan pembuatan deskripsi KPI tugas tambahan staf di `ChecklistKPI` tetap terbuka agar staf dapat mencatat tugas tambahan; sedangkan aksi massal `Ubah Posisi Massal` dan pembuatan `Area`/`Divisi`/`Position` lewat impor karyawan memeriksa izin `Create:*`.

Berlaku untuk semuanya:

- Peran `super_admin` harus memegang semua permission. Tidak ada jalan pintas `Gate::before`: bila sebuah centang dicabut dari `super_admin` di halaman Peran, super admin benar-benar kehilangan akses itu. `php artisan permissions:sync-super-role` membuat baris permission yang belum ada dan memberikan semua permission ke `super_admin` (aman diulang, tidak menyentuh peran lain, tidak melepas apa pun, gagal bila peran `super_admin` belum ada). Migrasi `2026_12_06_120000` dan `2026_12_06_130000` memanggilnya; jalankan juga setelah deploy yang menambah permission.
- `php artisan permissions:prune-stale` mendaftar baris permission yang tidak ada di katalog itu (usang) beserta jumlah pemegangnya; hanya dengan `--force` baris itu dihapus. Jalankan dengan tangan setelah daftarnya dibaca.
- `php artisan foundation:audit` mencetak cek data sebelum rilis (config, pemegang peran dan permission, Jabatan, akun ADMIN per akses data, paritas proyeksi, collation dan FK di MySQL); hanya membaca.
- `Admin Badan Usaha` secara bawaan hanya memegang permission master data.
- Daftar permission ada di `config/filament-shield.php` (`custom_permissions`, `resources.manage`), labelnya di `lang/vendor/filament-shield/id`. Resource atau halaman panel baru wajib ditambahkan ke `exclude` di config itu (dijaga `ShieldPermissionCatalogTest`), kecuali memang akan diatur permission. Policy ditulis tangan: `policies.generate` tetap `false`.

Dua peran dikelola otomatis sebagai proyeksi dari aturan lama ([`app/Services/AccessRoleService.php`](app/Services/AccessRoleService.php)):

| Peran | Dimiliki tepat oleh |
|---|---|
| `super_admin` | Jabatan `ADMIN` dengan akses seluruh badan usaha (`DataAccessService::hasGlobalAccess`) |
| `Admin Badan Usaha` | Jabatan `ADMIN` dengan akses badan usaha tertentu |
| (tanpa keduanya) | semua akun lain |

- Proyeksi berjalan saat akun dibuat, saat `role_id` atau `data_access` berubah, saat akun dipulihkan, dan saat nama Jabatan diubah atau Jabatan dihapus (`AccessRoleObserver`). Akun yang soft-deleted ikut dihitung.
- Penulisan yang melewati event Eloquent (query builder, `insert` massal, SQL langsung) tidak tertangkap. Periksa dan samakan dengan:

  ```bash
  php artisan access:sync-roles --dry-run   # hanya melaporkan; exit 1 bila ada selisih
  php artisan access:sync-roles             # menyamakan; aman diulang
  ```

- Proyeksi adalah satu-satunya penulis dua peran itu, di kedua mode. Jangan memberi atau mencabutnya dengan tangan: `assignRole`/`removeRole`/`syncRoles` langsung disamakan lagi, dan baris yang ditulis langsung ke pivot hilang pada proyeksi berikutnya atas akun itu atau pada `access:sync-roles`. Nama dan guard keduanya tidak bisa diubah ("Nama role sistem tidak boleh diubah karena dipakai langsung oleh aplikasi."), keduanya tidak bisa dihapus (aksi hapusnya tidak tampil di halaman Peran dan model menolak penghapusan), dan hapus massal peran dimatikan. Halaman Peran dan form Karyawan tidak punya pilihan untuk memasang peran ke akun. Peran lain yang dibuat di halaman Peran tidak disentuh dan tidak memberi akses ADMIN.
- Super admin terakhir dijaga dengan pesan yang sama ("Minimal harus ada satu admin dengan akses seluruh area."): tidak bisa melepas Jabatan ADMIN-nya (form Karyawan, API, import Excel), tidak bisa dihapus/dinonaktifkan (aksi hapus, hapus massal, API), dan Jabatan `ADMIN` tidak bisa diganti nama atau dihapus selama tidak ada super admin lain di luar Jabatan itu.
- **Jangan pernah menjalankan `php artisan shield:setup` atau `shield:install`.** `shield:setup` menganggap Shield sudah terpasang karena tabel `roles` ada lalu menawarkan pasang ulang, dan pasang ulang men-drop tabel permission. Keduanya, juga `shield:generate`, `shield:publish`, `shield:seeder`, dan `shield:super-admin`, ditolak lewat `FilamentShield::prohibitDestructiveCommands()` di `AppServiceProvider`. Baris permission dibuat `permissions:sync-super-role`, bukan `shield:generate`. Config dan migrasi Shield/spatie diterbitkan lewat `vendor:publish --tag` dan sudah ada di repository.
- `config/permission.php` `register_permission_check_method` sengaja `false` dan `filament-shield.super_admin.define_via_gate` `false`: tidak ada `Gate::before` dari spatie maupun Shield, dan permission tidak didaftarkan ke Gate; kode memeriksanya lewat `User::holdsPermission()`. Nama permission berformat `Aksi:Subjek`, tidak pernah sama dengan ability policy (`update`, `delete`, ...), sehingga larangan policy seperti versi aturan penilaian yang terkunci tetap berlaku bagi super admin. `register_octane_reset_listener` `false`: aplikasi memakai PHP-FPM dan tidak memasang Laravel Octane. Key cache permission memuat `APP_ENV` (`PERMISSION_CACHE_KEY` untuk menimpanya) supaya staging dan production tidak berbagi cache.

#### Beralih ke role spatie (`ACCESS_DRIVER`)

`config/access.php` `driver` (env `ACCESS_DRIVER`) menentukan dari mana `DataAccessService` membaca "akun ini ADMIN / super admin":

| Nilai | Sumber |
|---|---|
| `legacy` (bawaan) | Jabatan `ADMIN` + `users.data_access` |
| `spatie` | peran `super_admin` (seluruh badan usaha) dan `Admin Badan Usaha` (badan usaha di `user_area_access`) |

Karena kedua peran itu hanya proyeksi dari aturan `legacy`, kedua mode memberi jawaban yang sama selama paritasnya 0, dan flag bisa dibalik kapan saja tanpa migrasi. Cara memberi hak tidak berubah di kedua mode: ubah Jabatan dan akses data di form Karyawan.

Beralih (per environment, production paling akhir):

```bash
php artisan access:sync-roles --dry-run   # harus "Paritas: 0 selisih"; bila tidak, jalankan tanpa --dry-run lalu ulangi
# .env: ACCESS_DRIVER=spatie
php artisan optimize                      # memuat ulang config yang di-cache
php artisan horizon:terminate             # worker membaca config saat start
```

Kembali: set `ACCESS_DRIVER=legacy` (atau hapus barisnya), lalu `php artisan optimize` dan `php artisan horizon:terminate`. Tidak ada data yang perlu dikembalikan.

Selama `spatie` aktif, penulisan `users.role_id`/`users.data_access` atau nama Jabatan yang melewati event Eloquent (query builder, SQL langsung) baru berlaku setelah `php artisan access:sync-roles`; jalankan perintah itu setelah perbaikan data manual. Semua jalur tulis aplikasi (form Karyawan, API, import Excel/JSON, seeder) sudah lewat event atau memanggil proyeksi. Kode baru memakai `DataAccessService::isAdmin()`/`hasGlobalAccess()` untuk satu akun, `DataAccessService::scopeAdminAccounts()`/`scopeGlobalAdmins()` untuk query, dan `DataAccessService::adminRelations()` untuk eager load; jangan membandingkan nama Jabatan dengan `ADMIN` secara langsung.

### Model hierarchy

- `users.approval_id` menunjuk user yang menjadi atasan/approver.
- Scope yang dikelola atasan terdiri dari **bawahan langsung dan satu tingkat di bawahnya**. Scope tidak dihitung rekursif tanpa batas.
- `job_levels.level` adalah label grade jabatan (Staff=10, TL=20, SPV/Coord=30, Manager=40, Chief=50, BOD=60, Admin=100). Level tidak memilih atasan dan tidak mengubah scope approval.
- `divisis.manager_id` mendefinisikan Kepala Divisi / Manager default untuk setiap divisi.
- `approval_rules` (Matriks Aturan Approval) dan [`app/Services/ApprovalResolverService.php`](app/Services/ApprovalResolverService.php) menyarankan Approval Line dari kombinasi Area, Divisi, Posisi, dan Role. Aturan tanpa kriteria diabaikan. Jika beberapa aturan cocok, aturan dengan lebih banyak kriteria menang; bila jumlah kriteria sama, prioritas tertinggi menang; bila masih sama, aturan dengan id lebih kecil dipakai. Kandidat yang membentuk siklus approval dilewati.
- `job_levels.requires_approval` menentukan apakah form user wajib meminta atasan.
- `requires_approval` bukan pemberi permission. Hak akses tetap ditentukan oleh policy dan query setiap resource.

### Akses efektif panel web

| Aktor | Akses utama |
|---|---|
| `ADMIN` | Super admin (akses seluruh badan usaha): seluruh data, master, konfigurasi, jurnal, mutasi lintas divisi, dan seluruh user. Admin badan usaha: data karyawan di badan usaha yang diizinkan beserta timnya (lihat `/admin/panduan-akses-data`) |
| Atasan (`TEAM LEADER`, `COORDINATOR`, `MANAGER`, `CHIEF`, `BOD`, atau user dengan bawahan) | KPI, kehadiran, penilaian, jurnal tim, serta melihat/mengedit profil dan posisi karyawan dalam scope approval (termasuk aksi massal *Ubah Posisi Massal* dan *Ubah Area Massal*) |
| Semua user panel | Melihat leaderboard; widget Checklist KPI menawarkan KPI sendiri serta KPI user dalam approval scope jika ada |
| Pemilik jurnal | CRUD jurnal sendiri pada panel web |
| User yang memiliki bawahan | Dapat melihat jurnal tim sesuai scope |

Semua user aktif dapat masuk ke panel Filament. Resource list umumnya dibatasi oleh policy/scoped query, tetapi custom widget, import, export, dan action harus memiliki guard sendiri. Contohnya, widget `ChecklistKPI` memeriksa cakupan setiap ID detail KPI yang dikirim Livewire lewat `authorizeKpiDetail()` sebelum mutasi; ikuti pola ini untuk custom action baru. Jangan menganggap pilihan yang tampil di UI sebagai boundary authorization.

Role di `DataAccessService::SUPERVISOR_ROLES` (`TEAM LEADER`, `COORDINATOR`, `MANAGER`, `CHIEF`, `BOD`) dan user yang memiliki bawahan diperlakukan sebagai atasan oleh policy KPI, kehadiran, penilaian, daily/weekly/monthly activity, overopen, dan user. Pengecualiannya cutpoint: selain admin, `CutpointPolicy` hanya mengizinkan pemegang permission `ManageTeam:Cutpoint` mengelola cutpoint bawahan approval-nya (lihat [Jabatan dan Peran](#jabatan-dan-peran-role-spatie)). Periksa policy dan action sebelum menambah atau mengubah kemampuan role.

**Masuk sebagai akun lain.** Aksi "Masuk sebagai" di tabel dan halaman edit menu Karyawan (tidak ada di Tim Saya) hanya untuk akun dengan akses seluruh badan usaha (super admin) yang memegang permission `Impersonate:User`; secara bawaan hanya peran `super_admin` yang memegangnya, dan admin area tidak bisa memakainya walaupun permission itu dicentang untuk perannya. Akun yang bisa dimasuki harus memenuhi semua syarat berikut: bukan akun ADMIN (super admin maupun admin area), masih bisa masuk ke panel (bukan akun arsip), jangkauan datanya berada di dalam jangkauan pelaku, dan semua permission-nya (langsung maupun lewat peran) juga dipegang pelaku. Dengan begitu pelaku dengan jangkauan terbatas tidak bisa masuk sebagai akun yang menjangkau seluruh badan usaha. Karena tidak ada `Gate::before`, permission dibandingkan satu per satu; bila permission tidak bisa dibaca, akun itu tidak bisa dimasuki. Pelaku yang kehilangan permission atau jangkauan penuhnya di tengah sesi dikeluarkan saat kembali. Setiap awal dan akhir sesi ditulis ke log aplikasi (`Impersonation started.` / `Impersonation ended.`) beserta id pelaku, id akun tujuan, dan IP. Semua tindakan selama sesi itu tercatat atas nama akun tujuan.

Source of truth untuk scope hierarchy adalah [`app/Services/ApprovalScopeService.php`](app/Services/ApprovalScopeService.php). Policy resource web berada di [`app/Policies`](app/Policies); custom widget/action tetap harus diaudit terpisah.

## Cara kerja aplikasi

```mermaid
flowchart LR
    A[Admin menyiapkan master dan user] --> B[Hubungkan user ke atasan]
    B --> C[Admin atau atasan membuat KPI]
    C --> D[Karyawan mengisi checklist dan realisasi]
    D --> E[Import kehadiran dan penilaian]
    E --> F[Hitung skor dan leaderboard]
    F --> G[Review, export, dan tindak lanjut]
    D --> H[Reminder KPI terjadwal]
    I[Karyawan menulis jurnal harian] --> J[Atasan memantau jurnal tim]
    J --> K[Rekap jurnal dan ringkasan AI opsional]
```

### 1. Bootstrap organisasi dan user

1. Admin menyiapkan area, divisi, posisi, role, kategori KPI, dan indikator KPI melalui resource master. Nested create di form KPI/User belum seluruhnya mengikuti policy master; lihat technical debt.
2. Admin menentukan role yang membutuhkan atasan melalui `requires_approval`.
3. Setiap user dihubungkan ke atasan melalui `approval_id`.
4. Policy dan scoped query menggunakan hierarchy tersebut untuk membatasi resource panel web; custom action tetap harus melakukan authorization eksplisit.

User dapat dibuat manual, di-import dari Excel, atau disinkronkan dari JSON Talenta melalui panel admin. Endpoint `POST /api/v1/users/import-json` menyediakan alur JSON yang sama. Import Excel dan JSON, di panel maupun lewat endpoint ini, khusus super admin (`ADMIN` dengan akses seluruh badan usaha); di API akun lain mendapat 403. Import JSON memiliki perilaku khusus:

- User yang sudah ada hanya diperbarui pada email dan nomor HP yang dikirim eksplisit.
- User baru wajib memiliki employee ID, nama, posisi, dan password awal minimal 12 karakter serta maksimal 72 byte. Password hanya diwajibkan unik antar-user baru dalam file import yang sama, bukan terhadap seluruh user di database.
- Role, area, divisi, posisi, dan flag operasional user baru diwarisi dari peer aktif dengan profil posisi/area/divisi yang sama. Approval Line ikut peer selama atasan peer masih aktif. Jika peer tidak punya atasan aktif, sistem memakai matriks aturan atau Kepala Divisi.
- Import ditolak bila profil peer ambigu, peer menunjuk atasan nonaktif tanpa pengganti dari matriks, identifier konflik, atau nomor kontak tidak valid.
- Nomor HP dinormalisasi ke format WhatsApp Indonesia `08...`.

Baik panel maupun endpoint API memproses JSON langsung dari upload sementara tanpa menyimpan file bisnis pada filesystem server.

#### Manajemen dan mutasi posisi karyawan di panel

- **Pencarian instan**: Kolom nama lengkap, ID karyawan, kontak, posisi, divisi, area, jabatan, dan approval dapat dicari langsung dari kotak pencarian utama (*global search* tabel).
- **Filter dropdown searchable**: Filter Area, Divisi, Jabatan, Posisi, dan Approval pada tabel dilengkapi kotak pencarian teks langsung di dalam dropdown tanpa perlu menggulir manual.
- **Ubah Posisi Massal (*Bulk Action*)**: Admin dan Atasan dapat mencentang beberapa karyawan sekaligus di tabel, lalu memilih menu **"Ubah Posisi Massal"** untuk memindahkan posisi mereka secara serentak melalui panel slide-over samping (`md`).
- **Ubah Area Massal (*Bulk Action*)**: Admin dan Atasan dapat mencentang beberapa karyawan sekaligus, lalu memilih menu **"Ubah Area Massal"** untuk memindahkan badan usaha (area) mereka secara serentak. Di menu Karyawan, admin badan usaha tertentu hanya dapat memilih area dalam cakupannya; di menu Tim Saya, anggota tim boleh dipindah ke area mana pun.
- **Ubah Approval Line Massal (*Bulk Action*)**: Admin dapat mencentang beberapa karyawan sekaligus dan memindahkan Approval Line / Atasan mereka ke atasan baru secara serentak.
- **Sinkronkan Sesuai Matriks Aturan (*Bulk Action*)**: Admin dapat mengevaluasi dan menyinkronkan kembali atasan karyawan terpilih secara otomatis berdasarkan aturan pada matriks approval dan Kepala Divisi.
- **Izin Atasan Berdasarkan Scope**: Atasan di setiap posisi/level (memiliki bawahan tercatat via `approval_id` / `ApprovalScopeService` atau ber-role `TEAM LEADER`, `COORDINATOR`, `MANAGER`, `CHIEF`, `BOD`) memiliki izin untuk melihat dan mengedit profil serta posisi karyawan bawahannya di menu *"Tim Saya"*.
- **Panduan interaktif web**: Panduan operasional ubah posisi dan ubah area dapat dibaca langsung melalui menu sidebar kiri di `/admin/panduan-ubah-posisi` maupun melalui tombol slide-over panduan di header tabel Karyawan.

### 2. Siklus KPI

1. Admin memelihara master kategori dan indikator KPI melalui resource khusus.
2. `ADMIN` atau atasan (role di `SUPERVISOR_ROLES` atau user yang memiliki bawahan) membuat KPI bulanan berdasarkan posisi untuk karyawan dalam scope-nya.
3. Bobot seluruh kategori KPI dalam satu paket harus berjumlah 100%.
4. User panel mengisi indikator miliknya atau indikator user yang muncul dalam approval scope melalui Checklist KPI.
5. Pada widget panel, non-admin dapat mengubah checklist sampai akhir bulan ditambah grace period `KPI_CHECKLIST_LOCK_DAYS`.
6. Nilai KPI, kehadiran, review, dan cutpoint dirangkum pada leaderboard web.

Deadline tersebut (`Kpi::isChecklistLockedFor()`) ditegakkan API pada mutasi detail KPI (`POST /kpis/{id}/details`, `PUT` dan `DELETE /kpi-details/{id}`; balasannya 422 "Periode checklist KPI sudah ditutup."), tetapi belum pada `PUT` dan `DELETE /kpis/{id}`, sehingga API belum bisa dianggap sebagai boundary periode penuh. Widget panel sudah memeriksa deadline dan cakupan setiap ID detail KPI sebelum mutasi.

Jenis indikator KPI:

- `NON`: checklist selesai/belum selesai dengan hasil 1 atau 0.
- `RESULT` positif: pencapaian dihitung dari `min(1, actual / plan)`.
- `RESULT` negatif atau *lower is better*: pencapaian dihitung dari `min(1, plan / max(actual, 1))`.
- Pencapaian satu indikator dibatasi maksimal **100%** (`KpiScoringService::RESULT_CAP`). Kelebihan pencapaian satu indikator tidak menutupi indikator lain yang belum tercapai pada rata-rata KPI, sehingga karyawan tidak hanya mengejar target yang mudah dilampaui. Batas ini hanya untuk skor: kolom Result di checklist web dan field `raw_result` / `exceeds_target` di API (`KpiDetail::raw_result`, dihitung dari plan/actual) tetap menampilkan pencapaian mentah yang bisa di atas 100% (mis. 600%) sebagai penghargaan. Migration `2026_11_05_090000_cap_kpi_detail_value_result_for_open_periods.php` membatasi nilai tersimpan > 100% pada periode yang masih terbuka saat deploy (bulan berjalan, plus bulan sebelumnya selama masih dalam grace `KPI_CHECKLIST_LOCK_DAYS`); periode yang sudah terkunci tidak dinilai ulang.
- Mengubah `value_plan`, `count_type`, atau deskripsi (dengan `is_negative`-nya) lewat form edit KPI admin menghitung ulang `value_result` semua baris `RESULT` KPI itu setelah repeater tersimpan (`EditKpi::afterSave` memanggil `KpiDetail::syncResultValue`), jadi nilai tersimpan tidak basi; baris `NON` tidak disentuh. Jalur lain (checklist, extra task, copy KPI, API) menghitung `value_result` sendiri saat menyimpan.
- `Extra Task`: pekerjaan pengganti/child KPI detail yang dapat memperbarui hasil indikator induk. Field ini berbeda dari field teks `subtasks` pada KPI detail.

#### Rumus nilai kinerja dan aturan penilaian berversi

```text
Skor total       = Skor KPI + Skor Kehadiran + Skor Penilaian      (bobot KPI + Kehadiran + Penilaian = 100)
                   - Cutpoint                                        (dikurangi di leaderboard web)

Skor KPI         = min(bobot KPI, nilai KPI mentah (%) × bobot KPI / 100)
Skor Penilaian   = total poin penilaian / poin maksimal penilaian × bobot Penilaian
Rumus dasar (%)  = (hari kerja − Σ jumlah komponen yang "mengurangi rumus dasar") / hari kerja × 100
Penalti (poin)   = Σ (jumlah komponen × penalti per hari/kejadian)
Pencapaian akhir = max(0, rumus dasar − penalti)
Skor Kehadiran   = pencapaian akhir / 100 × bobot Kehadiran           (hari kerja 0 → skor 0)
```

Bobot, poin maksimal penilaian, dan aturan setiap komponen kehadiran tidak ditulis di kode, tetapi disimpan sebagai **versi aturan** di tabel `scoring_rules`. Setiap versi berlaku mulai bulan `effective_from` (`Y-m`). Satu periode memakai versi terakhir dengan `effective_from <= periode`, dan versi itu dicari lewat `ScoringRuleService::forPeriode()`. Setiap baris memakai aturan periodenya sendiri, bukan aturan hari ini; export tahunan juga dihitung per bulan. Satu set aturan berlaku untuk semua badan usaha. Cara agregasi KPI, pemotongan cutpoint, dan grade tetap mengikuti masing-masing permukaan (leaderboard web, API, export) seperti sebelumnya.

Komponen kehadiran adalah master data di tabel `attendance_components`. Hitungan komponen bawaan disimpan di kolom lama `attendances.late_less_30`, `late_more_30`, dan `sick_days`. Hitungan komponen lain disimpan di `attendances.component_counts[kode]`, sehingga komponen baru tidak memerlukan perubahan kode.

Versi bawaan dari migration `2026_10_18_090100_create_scoring_rules_table.php`:

| Parameter | v1 "Aturan Lama" (mulai 2000-01) | v2 "Aturan Kehadiran November 2026" (mulai 2026-11) |
| --- | --- | --- |
| Bobot KPI / Kehadiran / Penilaian | 70 / 15 / 15 | 70 / 15 / 15 |
| Poin maksimal penilaian | 20 | 20 |
| Terlambat ≤ 30 menit | 1 poin per kejadian, mengurangi rumus dasar | 1 poin per kejadian (yang dihitung hanya terlambat > 5 menit), mengurangi rumus dasar |
| Terlambat > 30 menit | 3 poin per kejadian, mengurangi rumus dasar | 3 poin per kejadian, mengurangi rumus dasar |
| Sakit | 5 poin per hari, mengurangi rumus dasar (kolom lama berisi sakit + izin) | 0 poin, mengurangi rumus dasar |
| Izin | tidak dihitung | 5 poin per hari, tidak mengurangi rumus dasar |
| Mangkir | tidak dihitung | 5 poin per hari, tidak mengurangi rumus dasar |
| Cuti tahunan, cuti lainnya | tidak dihitung | 0 poin, tidak mengurangi rumus dasar |

Deploy branch ini sebelum data kehadiran November 2026 diisi (sekitar 1 Desember 2026). Bila migration berjalan setelah data kehadiran periode 2026-11 atau sesudahnya sudah diisi dengan kode lama (kolom Sakit = sakit + izin, tanpa izin/mangkir sendiri), v2 otomatis mulai bulan sesudah periode data terakhir itu, dan namanya ikut menyesuaikan (mis. "Aturan Kehadiran Desember 2026"). Dengan begitu data tersebut tidak dinilai ulang diam-diam. Periode sesudah bulan deploy (salah ketik) dan data yang sudah dihapus tidak dihitung. Selama versi itu belum terkunci, super admin masih bisa mengubah bulan berlakunya.

Contoh v2 untuk hari kerja 22, terlambat ≤ 30 menit 2 kali, terlambat > 30 menit 1 kali, sakit 1 hari, dan izin 1 hari:

- Rumus dasar = (22 − 4) / 22 × 100 = 81,82%.
- Penalti = 2×1 + 1×3 + 1×0 + 1×5 = 10 poin.
- Pencapaian akhir = 81,82% − 10 = 71,82%.
- Skor Kehadiran = 71,82% × 15 = 10,77.

Cara mengubah aturan (khusus super admin, menu **Settings**):

1. Jika perlu komponen baru, buka **Komponen Kehadiran** lalu tambah komponen dengan kode huruf kecil, nama, dan satuan hari atau kejadian. Komponen yang sudah dipakai versi aturan atau data kehadiran tidak bisa dihapus dan satuannya tidak bisa diubah. Nonaktifkan saja, karena versi lama yang memakainya tetap berlaku. Komponen yang masih dinilai (penalti > 0 atau mengurangi rumus dasar) oleh versi yang dipakai bulan lalu, bulan berjalan, atau versi terjadwal belum bisa dinonaktifkan; buat dulu versi baru yang tidak menilainya. Nama komponen juga tampil sebagai judul kolom template/export Excel; unduh ulang template setelah mengganti nama agar judulnya ikut berubah.
2. Buka **Aturan Penilaian**, lalu pilih **Duplikat jadi versi baru** pada versi terakhir atau **Buat Versi Baru**. Komponen yang sudah nonaktif tidak ikut disalin ke versi baru (form menampilkan peringatan).
3. Pilih bulan berlaku. Paling awal adalah bulan berjalan, dan defaultnya bulan kosong berikutnya.
4. Atur bobot (totalnya harus 100), poin maksimal penilaian (paling kecil 20 = 4 aspek × nilai 5, agar skor Penilaian tidak melebihi bobotnya), serta untuk setiap komponen: apakah mengurangi rumus dasar dan berapa penalti per hari atau kejadian.
5. Periksa bagian **Simulasi**. Bagian ini membandingkan isian form yang belum disimpan dengan versi yang berlaku bulan ini, dan menandai skor yang melebihi bobotnya. Setelah itu simpan.

Setelah versi baru disimpan:

- Bulan sebelum `effective_from` tetap memakai versi lamanya, sehingga nilai lama tidak berubah.
- Versi yang terjadwal atau berlaku mulai bulan berjalan masih bisa diubah atau dihapus.
- Setelah bulan pertamanya berakhir, versi menjadi **terkunci**. Hanya nama dan catatannya yang bisa diubah, dan versi tidak bisa dihapus. Untuk mengubah aturan, buat versi baru.
- Penjaga ini juga ada di model, jadi berlaku untuk panel, tinker, dan seeder: `ScoringRule` mengunci versi; `AttendanceComponent` menolak perubahan kode, kolom lama, dan satuan komponen yang sudah dipakai, penghapusan komponen yang sudah dipakai, serta penonaktifan komponen yang masih dinilai versi bulan lalu, bulan berjalan, atau terjadwal. Penulisan langsung lewat query builder atau SQL tidak dijaga dan harus diikuti `ScoringRuleService::clearCache()`.

Aplikasi mobile membaca aturan lewat endpoint baca saja `GET /api/v1/master/scoring-rules`, `GET /api/v1/master/scoring-rules/resolve?periode=Y-m`, dan `GET /api/v1/master/attendance-components`. Catatan versi (`notes`) bersifat internal dan hanya dikirim ke super admin.

`POST` dan `PUT /api/v1/attendances` menerima field lama (`late_less_30`, `late_more_30`, `sick_days`) dan objek opsional `components` (`{kode: jumlah}`). Sejak November 2026 `sick_days` hanya berisi sakit; izin dikirim di `components.izin`. Respons sukses memuat `warnings` (array, kosong bila tidak ada) yang menyebut komponen yang dinilai aturan periode data tetapi tidak dikirim dan bernilai 0, misalnya klien lama yang hanya mengirim field lama untuk periode November 2026. Data tetap disimpan. `PUT` menolak (422) pemindahan periode data yang menyimpan `sick_days` > 0 dari aturan lama ke periode yang mencatat izin sendiri, kecuali `sick_days` (sakit saja) dan `components.izin` ikut dikirim.

`GET /api/v1/evaluations/user/{id}/score?periode=` mencocokkan periode bulanan yang terbaca (`2026-1`, `2026-01`, `2026-01-15`) persis dengan bentuk `Y-m`-nya, sama seperti leaderboard. Periode berupa tahun saja tetap dicocokkan dengan prefix. `penalty_points` di respons kehadiran dan evaluasi dibulatkan 2 desimal (bilangan bulat tetap dikirim sebagai integer).

Aturan dan komponen di-cache dengan kunci berversi. Observer menaikkan versinya setiap kali ada perubahan lewat Eloquent. Penulisan langsung lewat query builder atau SQL harus diikuti `ScoringRuleService::clearCache()`.

Review karyawan terdiri dari `responsiveness`, `problem_solver`, `helpfulness`, dan `initiative`, masing-masing bernilai 0–5 di panel dan import Excel; API hanya menerima 1–5. Lokasi kode terkait:

- Rumus: [`app/Services/PerformanceScoreCalculator.php`](app/Services/PerformanceScoreCalculator.php).
- Resolusi versi: [`app/Services/ScoringRuleService.php`](app/Services/ScoringRuleService.php).
- Rumus KPI bersama: [`app/Services/KpiScoringService.php`](app/Services/KpiScoringService.php).
- Leaderboard web: [`app/Filament/Widgets/LeaderboardKPI.php`](app/Filament/Widgets/LeaderboardKPI.php).

Panduan visual tersedia di panel:

- `/admin/panduan-kpi-bawahan` untuk operasional karyawan.
- `/admin/panduan-kpi-atasan` untuk alur manajerial.
- `/admin/panduan-ubah-posisi` untuk alur pencarian dan mutasi posisi karyawan.
- `/admin/panduan-akses-data` untuk akses data per badan usaha, menu Karyawan, dan menu Tim Saya (admin dan atasan).
- `/admin/panduan-aturan-penilaian` untuk cara nilai kinerja dihitung, pengisian/import Kehadiran, dan pengelolaan versi aturan penilaian (semua pengguna; bagian pengaturan khusus super admin).

### 3. Kehadiran, review, cutpoint, dan overopen

- Kehadiran menyimpan periode, hari kerja, dan hitungan per komponen kehadiran (master **Komponen Kehadiran**). Terlambat ≤ 30 menit, terlambat > 30 menit, dan sakit memakai kolom lama; izin, mangkir, cuti, dan komponen baru disimpan di `attendances.component_counts`. Sebelum November 2026 kolom sakit berisi sakit + izin. Bila periode data yang menyimpan Sakit/Izin diganti ke periode yang mencatat izin sendiri (mis. Oktober ke November 2026), form Kehadiran meminta HR mengisi Sakit dan Izin secara terpisah lalu mencentang konfirmasi, agar penalti izin tidak hilang.
- Review menyimpan empat dimensi perilaku dengan skala 0–5. Bobotnya mengikuti versi aturan penilaian periode tersebut (bawaan 15%).
- Cutpoint adalah potongan poin manual per periode dan dikurangi dari leaderboard web.
- Overopen adalah counter mingguan yang diisi manual untuk keterlambatan daily, weekly, atau monthly; record-nya tidak berelasi langsung ke record activity. Overopen tidak otomatis menghasilkan cutpoint.
- CRUD dan import kehadiran/review pada panel memakai pembatasan scope.
- Export, template, dan import kehadiran/review mengikuti cakupan yang sama dengan daftarnya di menu (super admin semua, admin badan usaha sesuai badan usahanya, atasan timnya). File export tetap data sensitif.

### 4. Jurnal harian

Perilaku berikut adalah aturan pada panel web:

- Satu jurnal aktif per user per tanggal divalidasi pada aplikasi.
- Aktivitas wajib diisi; catatan/kendala bersifat opsional.
- Karyawan dapat melihat, mengubah, dan menghapus jurnal sendiri.
- Atasan dapat melihat jurnal bawahan dalam scope, tetapi tidak mengubah atau menghapusnya.
- Super admin dapat melihat dan mengelola seluruh jurnal; admin badan usaha hanya jurnal karyawan dalam cakupannya, kecuali jurnal akun ADMIN lain.
- Tersedia filter karyawan, rentang tanggal, pencarian, export seluruh data, dan export pilihan.
- Aksi **Buat Rekap** merangkum jurnal user yang sedang login pada rentang tanggal tertentu.
- Bila `OPENAI_API_KEY` tersedia, rekap mencoba memakai Laravel AI/OpenAI. Bila tidak tersedia atau request AI gagal, sistem memakai ringkasan lokal.

Opsi “PDF” saat ini menghasilkan halaman HTML siap cetak yang dapat disimpan sebagai PDF dari browser. Opsi Word menghasilkan dokumen HTML-compatible dengan ekstensi `.doc`, bukan `.docx` native.

API jurnal kini membatasi list/detail/mutasi ke pemilik atau scope atasan. Saat create, `user_id` dari non-admin diabaikan (jurnal selalu milik user yang login); ADMIN boleh mengisi `user_id` untuk karyawan dalam cakupannya. Validasi satu jurnal per tanggal masih perlu constraint database serta pengecekan ulang pada jalur update.

### 5. Request approval

Request API secara normal dibuat dengan status `PENDING` dan approver default dari `approval_id` user yang sedang login, bukan dari user lain yang mungkin dikirim melalui payload. Endpoint approve/reject mencatat status `APPROVED` atau `REJECTED`, user pemroses, dan waktu pemrosesan.

Endpoint tersebut ditujukan untuk approver. API kini memaksa requester/approver dari user terautentikasi, memastikan hanya approver assigned (atau admin) yang dapat approve/reject, dan membatasi perubahan/penghapusan pada pemilik/admin serta status `PENDING`.

Workflow ini berbeda dari `requires_approval` pada role dan berbeda dari jurnal harian.

### 6. Reminder KPI

Super admin dapat membuat aturan untuk:

- `pembuatan_kpi`: mengingatkan atasan bila minimal satu bawahan langsung belum mempunyai record KPI apa pun pada bulan berjalan. Satu record kategori sudah membuat bawahan dianggap “sudah dibuatkan KPI”; command belum memvalidasi kelengkapan seluruh paket/kategori.
- `pengisian_kpi`: mengingatkan karyawan yang masih memiliki indikator KPI belum lengkap.
- `penilaian`: mengingatkan atasan yang masih memiliki bawahan yang belum dinilai (penilaian karyawan); link-nya menuju `/admin/employee-reviews`.

Target `pembuatan_kpi` ditentukan dari relasi `approval_id`. Atasan yang memiliki bawahan langsung juga diizinkan `KpiPolicy` membuat KPI untuk bawahan tersebut, sehingga setiap penerima reminder dapat menindaklanjuti link-nya.

Setiap aturan menentukan tanggal tenggat, offset hari pengingat, pengiriman setelah tenggat, channel email/WhatsApp, dan template pesan. Placeholder yang tersedia adalah `{nama}`, `{tenggat}`, `{periode}`, dan `{link}`; khusus `penilaian` juga `{bawahan}` (daftar bawahan yang belum dinilai) dan `{jumlah}`.

Sistem menggunakan lock dan deduplikasi per aturan, user, channel, dan tanggal agar pengiriman yang sudah berhasil tidak dikirim ulang pada hari yang sama.

## Arsitektur

```mermaid
flowchart TB
    Browser --> Filament[Filament dan Livewire /admin]
    Filament --> Policies[Policies dan scoped queries]
    ApiClient[API client] --> Sanctum[Sanctum /api/v1]
    Sanctum --> Controllers[Controllers, Form Requests, API Resources]
    Scheduler[Laravel Scheduler] --> Reminder[kpi:send-reminders]
    Filament --> Services[Domain Services]
    Controllers --> Services
    Policies --> Models[Eloquent Models]
    Services --> Models
    Reminder --> Mail[Email]
    Reminder --> WA[WhatsApp gateway]
    Reminder --> Models
    Models --> DB[(MySQL / MariaDB)]
    Services --> AI[Laravel AI / OpenAI opsional]
    Filament --> Files[(Filesystem disk: local, public, atau S3)]
    Controllers --> Files
    Worker[Queue worker] --> Files
```

### Peta source code

| Lokasi | Tanggung jawab |
|---|---|
| `app/Filament/Resources` | CRUD, form, tabel, import/export panel web |
| `app/Filament/Widgets` | Checklist KPI dan leaderboard dashboard |
| `app/Http/Controllers/Api/V1` | Endpoint REST API v1 |
| `app/Http/Requests/Api/V1` | Validasi input API |
| `app/Http/Resources/Api/V1` | Bentuk response JSON API |
| `app/Models` | Model dan relasi Eloquent |
| `app/Policies` | Authorization panel web dan API |
| `app/Services` | Logika domain reusable, scoring, scope, import, dan integrasi |
| `app/Console/Commands` | Reminder dan maintenance KPI, sinkronisasi peran/permission, audit fondasi, dan storage probe |
| `database/migrations` | Evolusi schema database |
| `database/seeders` | Data awal development |
| `routes/api.php` | Seluruh route API v1 |
| `routes/console.php` | Jadwal reminder KPI dan snapshot metrik Horizon |
| `tests` | Unit dan feature test |
| `.github/workflows/pr-to-main.yml` | Penjaga pull request `staging` ke `main` |
| [`AGENTS.md`](AGENTS.md), `CLAUDE.md`, `.claude/skills`, `.agents/skills`, `.mcp.json` | Panduan, skill, dan konfigurasi MCP untuk agen AI, dibuat Laravel Boost dari `boost.json`; perbarui dengan `php artisan boost:update` |

## Tech stack

| Komponen | Teknologi |
|---|---|
| Backend | PHP 8.3+ (`^8.3`), Laravel 13 |
| Admin UI | Filament 5, Livewire 4, Mekaya Theme (`kungfufafa/mekaya-theme`) |
| Plugin panel | Filament Shield, Impersonate |
| Frontend build | Vite 8, Tailwind CSS 4 |
| Database | MySQL (default `.env.example`) atau MariaDB; SQLite in-memory untuk test |
| Filesystem | Disk Laravel `local` (default) atau `public`; Flysystem S3-compatible opsional |
| Authorization | Filament Shield 4, Spatie Permission 8 |
| API auth | Laravel Sanctum 4 |
| API docs | Dedoc Scramble / OpenAPI |
| Import/export | Laravel Excel 4 dan PhpSpreadsheet 5 |
| AI opsional | Laravel AI dengan provider default OpenAI |
| Queue | Laravel Horizon 5 (`php artisan horizon`, `QUEUE_CONNECTION=redis`) |
| Observability | Horizon di `/horizon`, [opcodesio/log-viewer](https://github.com/opcodesio/log-viewer) di `/log-viewer` |
| Deployment | VitoDeploy (Nginx + PHP-FPM), PHP 8.3; Redis untuk Horizon |
| Test | PHPUnit 12 / `php artisan test` |
| Formatter | Laravel Pint |

## Persiapan development

### Prasyarat

- Git.
- PHP 8.3 atau lebih baru (`composer.json` menulis `^8.3`).
- Composer 2.
- Node.js 20.19+ atau 22.12+ (Vite 8).
- MySQL 8+ (atau MariaDB yang kompatibel) untuk development dan deployment.
- Redis untuk queue dan Horizon (`QUEUE_CONNECTION=redis` di `.env.example`).
- Extension PHP: `curl`, `dom`, `fileinfo`, `gd`, `iconv`, `intl`, `mbstring`, `openssl`, `pcntl`, `pdo_mysql`, `posix`, `simplexml`, `xml`, `xmlreader`, `xmlwriter`, `zip`, dan `zlib`. `pcntl` dan `posix` diminta Laravel Horizon, `redis` (phpredis) dibutuhkan untuk koneksi Redis, dan `pdo_sqlite` untuk menjalankan test.

SMTP, WhatsApp gateway, dan OpenAI bersifat opsional untuk development dasar.

### Clone dan dependency

```bash
git clone https://github.com/oceanspacedev/dnd-web.git
cd dnd-web
git switch staging

composer install
cp .env.example .env
php artisan key:generate
npm ci
```

Jangan menjalankan `composer update` hanya untuk setup; gunakan versi dependency yang dikunci oleh `composer.lock`.

### Konfigurasi database

`.env.example` memakai MySQL. Buat database kosong lalu sesuaikan koneksi:

```dotenv
APP_NAME=DnD
APP_ENV=local
APP_DEBUG=true
APP_URL=http://127.0.0.1:8000

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=dnd
DB_USERNAME=root
DB_PASSWORD=
```

#### Fresh onboarding

Pastikan `.env` menunjuk ke database development yang kosong, lalu jalankan:

```bash
php artisan migrate --seed
php artisan storage:link
```

> [!WARNING]
> Jangan menjalankan `php artisan migrate:fresh`, `migrate:refresh`, atau `db:wipe` pada database yang berisi data. Perintah tersebut menghapus tabel/data.

Seluruh migration dan seeder mendukung bootstrap database baru. Seeder membuat data contoh development, termasuk login lokal `admin` / `complete123`. Ganti password itu segera. Seeder belum idempotent, sehingga hanya boleh dijalankan pada database development kosong dan tidak boleh dijalankan berulang atau di production.

## Konfigurasi environment

Jangan commit `.env` atau credential apa pun ke Git.

| Variabel | Wajib | Fungsi |
|---|:---:|---|
| `APP_KEY` | Ya | Kunci enkripsi Laravel; dibuat dengan `php artisan key:generate` |
| `APP_URL` | Ya | Base URL aplikasi dan link pada reminder |
| `DB_CONNECTION` / `DB_*` | Ya | Driver dan koneksi database; `DB_HOST` dan credential hanya diperlukan untuk database server |
| `CACHE_STORE` | Ya | Cache default Laravel; default proyek `database` |
| `FILESYSTEM_DISK` | Ya | Disk filesystem default; `local` (private), `public` (`/storage`), atau `s3` |
| `AWS_ACCESS_KEY_ID` / `AWS_SECRET_ACCESS_KEY` | Untuk S3 | Credential runtime dengan akses minimum ke bucket aplikasi |
| `AWS_BUCKET` / `AWS_DEFAULT_REGION` | Untuk S3 | Bucket dan region object storage |
| `AWS_ENDPOINT` / `AWS_URL` | Untuk S3-compatible | Endpoint API dan base URL bucket |
| `AWS_USE_PATH_STYLE_ENDPOINT` | Untuk S3-compatible | Aktifkan bila provider memerlukan URL path-style |
| `AWS_*_CHECKSUM_*` | Tidak | Mode `when_required` untuk kompatibilitas provider S3 non-AWS |
| `SESSION_DRIVER` | Ya | Penyimpanan session; default proyek `database` |
| `SESSION_LIFETIME` | Tidak | Masa berlaku session dalam menit; default `43200` (30 hari) |
| `QUEUE_CONNECTION` | Ya | Backend queue; default proyek `redis`. Worker: `php artisan horizon` |
| `HORIZON_PATH` | Tidak | UI Horizon; default `horizon` |
| `LOG_VIEWER_ENABLED` / `LOG_VIEWER_PATH` | Tidak | UI [Log Viewer](https://github.com/opcodesio/log-viewer); default `/log-viewer` |
| `REDIS_PASSWORD` | Jika Redis dijalankan | Password Redis; kosong hanya aman bila Redis hanya terbuka di localhost |
| `KPI_CHECKLIST_LOCK_DAYS` | Tidak | Grace period pengisian KPI setelah akhir bulan; default `5` |
| `KPI_CACHE_TTL_*` | Tidak | TTL cache master kategori/deskripsi/posisi (`300` dtk), skor leaderboard (`60` dtk), dan aturan penilaian/komponen kehadiran (`KPI_CACHE_TTL_SCORING_RULES_SECONDS`, `3600` dtk) |
| `MAIL_*` | Untuk email | SMTP dan identitas pengirim; tombol login **Email** (kode OTP + magic link) di `/admin/login` hanya muncul bila `MAIL_MAILER` bukan `log`/`array` |
| `EMAIL_LOGIN_EXPIRES_IN` | Tidak | Masa berlaku kode dan magic link login email; default `600` detik |
| `WAG_URL` | Untuk WhatsApp | Endpoint gateway WhatsApp |
| `WAG_TOKEN` | Untuk WhatsApp | Bearer credential gateway WhatsApp |
| `WA_CONNECT_TIMEOUT` | Tidak | Timeout koneksi gateway; default `5` detik |
| `WA_API_TIMEOUT` | Tidak | Timeout request gateway; default `15` detik |
| `KPI_REMINDER_CACHE_STORE` | Untuk reminder | Store lock command reminder manual maupun terjadwal; default `kpi_reminders` berbasis database |
| `OPENAI_API_KEY` | Tidak | Mengaktifkan ringkasan AI pada rekap jurnal |
| `OPENAI_URL` | Tidak | Endpoint OpenAI-compatible untuk provider OpenAI |
| `API_VERSION` | Tidak | Versi yang tampil pada OpenAPI; default `0.0.1` |
| `SCRAMBLE_DEV_TOOLS` | Tidak | Menyalakan developer tools pada halaman dokumentasi API |

Blok inti `.env.example` memakai nama variabel skeleton Laravel saat ini (`CACHE_STORE`, `FILESYSTEM_DISK`, `BROADCAST_CONNECTION`), dengan `DB_CONNECTION=mysql` sebagai default proyek. Nama lama `CACHE_DRIVER`, `FILESYSTEM_DRIVER`, dan `BROADCAST_DRIVER` tidak digunakan oleh konfigurasi proyek.

Variabel opsional OpenAI dan Scramble sudah tersedia di `.env.example`; biarkan API key kosong bila fitur AI tidak digunakan dan jangan memasukkan credential ke Git.

Untuk local development tanpa SMTP, gunakan:

```dotenv
MAIL_MAILER=log
MAIL_FROM_ADDRESS=dev@example.test
MAIL_FROM_NAME="${APP_NAME}"
```

Repository tidak membawa container Mailhog/Mailpit. Bila memakai SMTP lokal, jalankan servicenya secara terpisah dan sesuaikan `MAIL_HOST` serta `MAIL_PORT`.

AI tidak wajib. Tanpa `OPENAI_API_KEY`, rekap jurnal tetap bekerja dengan generator ringkasan lokal.

## Menjalankan aplikasi

Jalankan backend dan Vite pada terminal terpisah:

```bash
# Terminal 1
php artisan serve
```

```bash
# Terminal 2
npm run dev
```

Buka:

- Aplikasi: `http://127.0.0.1:8000/admin`
- Health check: `http://127.0.0.1:8000/up`
- Dokumentasi API lokal: `http://127.0.0.1:8000/docs/api`

Scheduler tidak wajib untuk menjalankan UI, tetapi harus dijalankan bila sedang mengembangkan reminder:

```bash
php artisan schedule:work
```

Queue default adalah `redis`. Jalankan Horizon saat fitur yang mengantrekan job digunakan:

```bash
php artisan horizon
```

Sebagai alternatif, `composer run dev` menjalankan server Laravel, Horizon, Pail (log di terminal), dan Vite bersama-sama. Perintah ini memanggil `php artisan dev`, yang butuh Node.js 22.13+ di macOS dan Linux (`@laravel/multiplex`) dan Node.js 22+ di Windows (`concurrently`).

Horizon dan Log Viewer hanya untuk akun dengan jangkauan data penuh yang memegang permission `View:Horizon` / `View:LogViewer`; unduh dan hapus log butuh `Download:LogViewer` / `Delete:LogViewer`. Jangkauan data penuh berarti super admin (`ADMIN` dengan akses seluruh badan usaha); permission-nya dicentang di **Settings > Peran** dan secara bawaan hanya dipegang peran `super_admin` (lihat [Jabatan dan Peran](#jabatan-dan-peran-role-spatie)). Tautan keduanya ada di bagian bawah sidebar panel `/admin` dan hanya tampil bagi akun yang berhak.

## API dan dokumentasi

Base URL API:

```text
http://127.0.0.1:8000/api/v1
```

Login adalah satu-satunya endpoint publik. Endpoint lain berada di balik middleware `auth:sanctum`.

```bash
curl --request POST http://127.0.0.1:8000/api/v1/auth/login \
  --header 'Accept: application/json' \
  --header 'Content-Type: application/json' \
  --data '{
    "login": "<username-atau-email>",
    "password": "<password>",
    "device_name": "Local Development"
  }'
```

Gunakan token dari response sebagai bearer token:

```bash
curl http://127.0.0.1:8000/api/v1/auth/me \
  --header 'Accept: application/json' \
  --header 'Authorization: Bearer <token>'
```

Referensi API:

- UI OpenAPI: `/docs/api`
- Spesifikasi JSON: `/docs/api.json`
- Route source: [`routes/api.php`](routes/api.php)

Dokumentasi Scramble otomatis dapat diakses pada `APP_ENV=local`. Pada production, route dokumentasi saat ini mengembalikan 403 karena belum ada Gate `viewApiDocs`; konfigurasi akses harus dibuat secara eksplisit jika dokumentasi production memang dibutuhkan.

Untuk melihat daftar endpoint aktual:

```bash
php artisan route:list --path=api/v1
```

Untuk membuat atau menimpa `api.json` di root repository dari route aktual:

```bash
php artisan scramble:export
```

Response API umumnya menggunakan bentuk berikut:

```json
{
  "success": true,
  "message": "Operasi berhasil.",
  "data": {},
  "meta": {}
}
```

Endpoint update menggunakan method `PUT`; saat ini tidak ada route `PATCH`.

Error validasi FormRequest memakai bentuk `{"success": false, "message": "Validasi gagal.", "errors": {...}}` dengan status 422, juga tanpa header `Accept: application/json`.

### Perubahan kontrak API untuk aplikasi mobile (akses data dan aturan penilaian)

- **Login dan `/auth/me`**: ringkasan akses data (`scope`, `area_ids`, `can_access_employees`, `can_access_team`) ada di kunci tingkat atas `data_access` pada kedua respons. `user.data_access` (di login: `data.user.data_access`; di `/auth/me`: `data.data_access`) adalah nilai mentah `all`, `selected`, atau `null`.
- **`scoring_rule`**: semua endpoint (presensi, review, evaluasi, ringkasan KPI, analytics) mengirim ringkasan dengan bentuk yang sama: `id`, `name`, `effective_from`, `kpi_weight`, `attendance_weight`, `review_weight`, `review_max_points`. Resource lengkap `/master/scoring-rules` dan `/resolve` juga memuat semua kunci itu. Review tetap mengirim `scoring_rule_id`. `/resolve` untuk versi tersimpan sama persis dengan item `/master/scoring-rules` untuk id yang sama.
- **`POST`/`PUT /attendances`**: `periode` harus terbaca sebagai tahun-bulan (`2026-11`, `2026-1`, `2026-11-15`, atau tanggal-jam ISO-8601; disimpan sebagai `Y-m`) dengan tahun 2000–2100, `work_days` 0–31, dan setiap hitungan 0–999. Respons GET mengirim `components` sebagai `{kode: {name, unit, count}}`, sedangkan input `components` adalah `{kode: jumlah}`. Entri input berbentuk objek dari respons GET diabaikan, sehingga body GET bisa diubah lalu dikirim ulang utuh. Bila `count` di salinan itu diubah, nilainya tidak dipakai dan disebut di `warnings`. `PUT` menerima periode tersimpan yang dikirim balik tanpa diubah, termasuk data lama di luar rentang (mis. `1900-01`).
- **`POST /kpis`**: `details[].parent_id` ditolak (422, `errors.details.N.parent_id`) karena KPI baru belum punya detail. Tambahkan sub-detail lewat `POST /kpis/{id}/details`.
- **`GET /kpis/user/{id}/summary`**: selain super admin, id karyawan yang tidak ada atau sudah dihapus mendapat 403 seperti karyawan di luar cakupan, bukan 404.
- **`GET /master/attendance-components?active=`** menerima `1`/`0` dan `true`/`false`. `GET /master/scoring-rules/resolve?periode=` tetap memakai format ketat `Y-m`, sama seperti endpoint analytics.

## Scheduler dan reminder KPI

Scheduler menjalankan `kpi:send-reminders` setiap hari pukul **08:00 WIB** dan `horizon:snapshot` setiap lima menit (metrik Horizon).

### Verifikasi aman tanpa mengirim pesan

```bash
php artisan kpi:send-reminders --dry-run
```

Untuk menguji satu aturan:

```bash
php artisan kpi:send-reminders --setting-id=<id> --dry-run
```

Hapus `--dry-run` hanya setelah mail, WhatsApp, recipient, template, dan tanggal trigger sudah diverifikasi.

### Production scheduler

Laravel scheduler harus dipanggil setiap menit:

```cron
* * * * * cd /absolute/path/to/dnd-web && /absolute/path/to/php artisan schedule:run >> storage/logs/scheduler.log 2>&1
```

Temukan dan verifikasi path binary PHP dengan `command -v php` pada server. Pastikan log scheduler dipantau dan dirotasi, atau arahkan stdout/stderr ke sistem logging deployment. Jangan membuang error scheduler tanpa monitoring.

Pada VitoDeploy, buat cron ini lewat menu Cron Jobs situs; tepat satu entri per server.

Pada deployment multi-server, `KPI_REMINDER_CACHE_STORE` harus menunjuk cache store bersama yang mendukung atomic lock. Migration repository sudah menyediakan tabel cache khusus untuk default store `kpi_reminders`.

Command operasional lain:

| Command | Fungsi |
|---|---|
| `php artisan kpi:clear-cache` | Menghapus cache KPI dengan menaikkan versi kunci cache KPI; cache aplikasi lain tidak ikut terhapus |
| `php artisan kpi:clean-duplicates --dry-run` | Menganalisis duplikasi deskripsi KPI yang digunakan pada 2025 tanpa mengubah data |
| `php artisan optimize:clear` | Menghapus cache config, route, event, view, file compiled, dan cache aplikasi (`cache:clear`) |

Jangan menjalankan `kpi:clean-duplicates` tanpa `--dry-run` sebelum backup dan review hasil, karena mode aktual mengubah relasi serta melakukan soft delete data.

## Deployment

Aplikasi di-deploy sebagai aplikasi Laravel biasa (Nginx + PHP-FPM, MySQL/MariaDB, Redis untuk Horizon) lewat **VitoDeploy**, tanpa Docker. Dua situs Vito dari repository yang sama:

| Situs Vito | Branch | Deploy saat |
|---|---|---|
| staging | `staging` | push/merge ke `staging` |
| production | `main` | merge PR `staging -> main` |

### Deploy script

**Deployment Script** kedua situs di Vito:

```bash
bash deploy.sh
```

[`deploy.sh`](deploy.sh) mengaktifkan mode maintenance (`php artisan down --retry=60` bila `vendor/autoload.php` sudah ada), menarik branch checkout situs itu (`git pull --ff-only`), menjalankan `composer install --no-dev`, `npm ci && npm run build`, `php artisan migrate --force`, `php artisan optimize`, `php artisan permissions:sync-super-role`, `php artisan horizon:terminate` agar worker memuat kode baru, lalu membuka kembali situs (`php artisan up`) hanya jika seluruh langkah sukses. Nyalakan **Auto Deployment** pada kedua situs, sehingga push ke `staging` men-deploy staging dan merge ke `main` men-deploy production. Deploy pertama jalankan manual dari Vito setelah `.env` terisi (dan sebelum merge pertama dari `origin/main` yang `deploy.sh` lamanya berhenti di `horizon:terminate` tanpa `php artisan up`, matikan Auto Deployment sementara, jalankan `php artisan down --retry=60`, tarik `main` terbaru dengan `git pull --ff-only origin main` setelah merge agar `deploy.sh` baru terpasang, jalankan `bash deploy.sh`, pastikan situs kembali online, lalu aktifkan kembali Auto Deployment). Setiap deploy menjalankan `permissions:sync-super-role`, yang menyamakan ulang peran `super_admin` dengan seluruh katalog permission.

### Kebutuhan server

- PHP 8.3+ dengan extension pada [Prasyarat](#prasyarat), termasuk `pcntl`, `posix`, dan `redis` (`phpredis`), serta Node.js 20.19+ atau 22.12+ untuk build Vite.
- MySQL 8+ atau MariaDB, Redis (Horizon). `.env` staging dan production harus berbeda: database, `APP_URL`, `APP_KEY`.
- **Worker**: daemon/supervisor Vito untuk `php artisan horizon` (tepat satu per server).
- **Scheduler**: cron setiap menit, lihat [Production scheduler](#production-scheduler).
- Setelah deploy pertama: `/up`, login panel, upload/import, export queue, dan `php artisan kpi:send-reminders --dry-run`. Aktifkan backup database terjadwal dan uji restore. Review `config/cors.php` (saat ini origin `*`).

### Catatan upgrade deployment existing

- Migration kompatibilitas mengganti nama tabel `password_resets` menjadi `password_reset_tokens`, menetapkan `email` sebagai primary key, dan menyelaraskan kolom nama token Sanctum dengan schema Laravel 12/Sanctum 4. Karena reset password dinonaktifkan, token reset lama dibersihkan saat constraint primary key diterapkan.
- Migration baru menyediakan tabel cache (`cache` dan `cache_locks`), `sessions`, serta `jobs` sesuai default Laravel 12. Pastikan tabel bernama sama belum dibuat manual sebelum migration dijalankan.
- Ganti environment `CACHE_DRIVER` menjadi `CACHE_STORE` dan `FILESYSTEM_DRIVER` menjadi `FILESYSTEM_DISK` sebelum menjalankan cache konfigurasi. Default proyek memakai session/cache `database`, queue Redis + Horizon, dan filesystem `local`. Deployment yang sebelumnya mengandalkan Redis+S3 untuk session/cache/disk harus mengisi `SESSION_DRIVER=redis`, `CACHE_STORE=redis`, `FILESYSTEM_DISK=s3`, dan `SESSION_CONNECTION=session` secara eksplisit. Pengguna dari session lama akan perlu login kembali satu kali.
- Default prefix cache/Redis dan nama cookie session sekarang mengikuti skeleton Laravel 12. Pengguna akan login ulang dan cache lama tidak lagi terbaca setelah deploy, kecuali nilai lama dipertahankan eksplisit melalui `CACHE_PREFIX`, `REDIS_PREFIX`, dan `SESSION_COOKIE`.
- Root disk `local` Laravel 12 berada di `storage/app/private`, sedangkan instalasi lama dapat menyimpan file langsung di `storage/app`. Bila pindah ke S3, inventarisasi seluruh `storage/app`, lalu salin file bisnis private/public ke bucket dengan prefix serta visibility yang sesuai; verifikasi checksum/jumlah object dan backup sumber terlebih dahulu. File import dan `livewire-tmp` bersifat sementara dan tidak perlu dimigrasikan.
- Bila histori export lama harus tetap dapat diunduh setelah pindah ke S3, pindahkan object `filament_exports/{export-id}` dan ubah `exports.file_disk` dari `local` ke `s3` hanya setelah tiap object terverifikasi. Jika histori tidak dipertahankan, hapus/expire record dan file lama sesuai kebijakan retensi.
- Setelah mengubah disk atau driver session/cache/queue, jalankan `php artisan app:storage-probe` dan `php artisan optimize:clear`, lalu ulangi smoke test login, upload/import, export, queue, scheduler, dan reminder dry-run.
- Migration akses data `2026_10_17_090000_add_data_access_to_users_table` menambah `users.data_access` (default `all`, sehingga admin lama tetap melihat seluruh badan usaha) dan pivot `user_area_access`. Bila migration ini di-rollback, admin dengan akses `selected` beserta badan usahanya disimpan di tabel `user_area_access_rollback_backup` dan dipulihkan otomatis saat `migrate` berikutnya, agar admin badan usaha tertentu tidak diam-diam menjadi super admin. Jangan hapus tabel itu selama rollback. Admin yang dibuat atau dipromosikan selama rollback mendapat default `all` seperti saat deploy pertama; periksa daftar admin setelah migrate ulang.

- **Shield + spatie (rilis terpisah setelah rename `roles` -> `job_levels`).** Migrasi `2026_12_06_110000_create_permission_tables` membuat tabel `roles`, `permissions`, dan tiga pivot; ia menolak jalan sebelum DDL apa pun bila masih ada tabel `roles` tanpa kolom `guard_name` (master Jabatan belum di-rename). `2026_12_06_110100_project_access_roles` membuat peran `super_admin` dan `Admin Badan Usaha` lalu memasangnya ke semua akun. Backup database dulu dan jalankan deploy di dalam `php artisan down`: `deploy.sh` menarik kode sebelum `migrate`, dan di jeda itu menghapus permanen sebuah akun gagal karena tabel pivot belum ada. Setelah deploy: `php artisan access:sync-roles --dry-run` harus melaporkan 0 selisih, jumlah `super_admin` dan `Admin Badan Usaha` harus sama dengan daftar admin yang dikenal, `/admin/shield/roles` terbuka untuk super admin dan 403 untuk akun lain, dan `/admin/roles` (Jabatan) tetap berjalan. Rollback berurutan terbalik: migrasi permission dulu, baru rename Jabatan (`down()` rename menolak selama tabel `roles` spatie masih ada).
- **Permission Horizon, Log Viewer, dan "Masuk sebagai".** Migrasi `2026_12_06_120000_sync_super_role_permissions` menjalankan `php artisan permissions:sync-super-role`: lima permission dibuat dan diberikan ke peran `super_admin`. Sejak kode rilis ini aktif sampai migrasi itu selesai (jeda `git pull` -> `migrate` di `deploy.sh`), super admin tidak bisa membuka Horizon/Log Viewer, tidak melihat aksi "Masuk sebagai", dan sesi "Masuk sebagai" yang sedang berjalan diakhiri saat pelakunya kembali; akses lain tidak terpengaruh. Setelah deploy jalankan `php artisan permissions:sync-super-role` sekali lagi (harus melaporkan `0 permission dibuat, 0 permission ditambahkan`), lalu periksa sebagai super admin: tautan Horizon dan Log Viewer tampil di sidebar, aksi "Masuk sebagai" tampil di menu Karyawan, dan halaman Peran berisi tab resource (master data) dan tab permission custom. Migrasinya tidak punya rollback data: permission yang sudah diberikan dibiarkan.
- **Akses khusus dan master data menjadi permission.** Migrasi `2026_12_06_130000_grant_special_access_and_master_data_permissions` menjalankan `permissions:sync-super-role`, memberi permission master data ke `Admin Badan Usaha`, dan memberi `ManageAll:Attendance` langsung ke akun ber-username `darkini` serta `ManageTeam:Cutpoint` langsung ke user id 3 (termasuk bila akunnya diarsipkan; dilewati bila akunnya tidak ada). Sebelum deploy jalankan `php artisan foundation:audit` dan pastikan blok "Akun akses khusus" menampilkan kedua akun yang dimaksud. Di jeda `git pull` -> `migrate` kedua akun itu sementara kehilangan akses khususnya (kembali begitu migrasi selesai); master data tidak terpengaruh. Setelah deploy: `permissions:sync-super-role` melaporkan `0 permission dibuat, 0 permission ditambahkan`, `foundation:audit` menampilkan permission khusus pada kedua akun, `permissions:prune-stale` melaporkan tidak ada permission usang, dan super admin tetap bisa menambah/mengubah/menghapus master data. `down()` hanya mencabut pemberian langsung ke kedua akun itu; kode lama kembali membaca username dan id.
- **`public/build` tidak lagi ikut Git.** Deploy pertama setelah perubahan ini menghapus hasil build lama saat `git pull`, lalu `deploy.sh` membangunnya lagi lewat `npm ci && npm run build`. Selama jeda itu halaman panel gagal dimuat dengan `Vite manifest not found`; jalankan deploy tersebut di dalam `php artisan down` bila jedanya tidak boleh terlihat pengguna. Sejak perubahan ini, build yang gagal di server tidak lagi tertutupi oleh hasil build dari Git.

## Workflow development

Konvensi branch repository saat README ini diperbarui:

- `staging`: branch integrasi development aktif; setiap push di-deploy otomatis ke server staging (lihat [Deployment](#deployment)).
- `main`: branch release; setiap merge di-deploy otomatis ke production. `main` diproteksi: tidak menerima push langsung, dan hanya menerima pull request **dari `staging`** (check GitHub Actions `PR dari staging` di [`.github/workflows/pr-to-main.yml`](.github/workflows/pr-to-main.yml) wajib hijau, berlaku juga untuk admin). Fitur tidak pernah masuk `main` tanpa lewat staging dulu.
- Branch pekerjaan: buat dari `staging` dengan pola `feat/<scope>`, `fix/<scope>`, atau `docs/<scope>`; PR ke `staging`, bukan ke `main`.

### Memulai pekerjaan

```bash
git switch staging
git pull --ff-only origin staging
git switch -c feat/<nama-fitur>
```

Gunakan scope kecil dan satu tujuan per branch. Hindari menggabungkan refactor luas, perubahan schema, dan fitur bisnis yang tidak berkaitan dalam satu PR.

### Lokasi perubahan berdasarkan jenis fitur

| Kebutuhan | Lokasi umum |
|---|---|
| Tambah/ubah tabel | `database/migrations` dan `app/Models` |
| Logika bisnis reusable | `app/Services` |
| Hak akses panel | `app/Policies` dan scoped query Filament |
| Fitur panel web | `app/Filament/Resources`, `Pages`, atau `Widgets` |
| Endpoint API | Controller + FormRequest + API Resource + `routes/api.php` |
| Background operation | `app/Console/Commands` dan `routes/console.php` |
| Import/export | `app/Imports`, `app/Exports`, atau `app/Filament/Exports` |
| Verifikasi | `tests/Unit` atau `tests/Feature` |

### Aturan implementasi

- Jangan mengubah schema melalui migration yang sudah pernah berjalan di shared environment; tambahkan migration baru yang reversible dan uji pada database fresh maupun database existing.
- Gunakan `ApprovalScopeService` untuk hierarchy; jangan membuat ulang query bawahan di banyak tempat.
- Bobot, skor Kehadiran, dan skor Penilaian selalu dihitung lewat `ScoringRuleService::forPeriode()` + `PerformanceScoreCalculator` dengan periode record itu sendiri, jangan dengan rumus atau bobot yang ditulis langsung. Agregasi KPI masih per permukaan; ikuti pipeline `LeaderboardKPI` sampai agregasinya disentralisasi. `calculateKpiScore()` menghasilkan rasio berbobot, sehingga normalisasikan ke unit persen sebelum meneruskannya ke `calculateFinalKpiScore()`; jangan membuat formula baru di controller atau export.
- Endpoint API baru wajib memanggil policy/Gate atau melakukan ownership check yang setara.
- Validasi input API ditempatkan pada FormRequest dan response publik dibentuk melalui API Resource.
- Perubahan pada scoring harus diuji pada checklist, leaderboard web, API, dan export.
- Perubahan konfigurasi wajib diikuti update `.env.example` dan README tanpa memasukkan secret.
- Fitur scheduler/integrasi harus memiliki mode dry-run atau fake pada test dan harus idempotent.
- Tambahkan test regresi untuk setiap perbaikan bug.

### Definition of Done

Sebelum membuka PR ke `staging`, pastikan:

- Scope bisnis dan aktor yang boleh mengakses sudah jelas.
- Migration memiliki `up()` dan `down()` yang aman.
- Policy web dan authorization API sudah diperiksa.
- Validasi error dan empty state sudah ditangani.
- Test terkait ditambahkan dan full test suite berhasil dijalankan.
- `npm run build` berhasil bila ada perubahan frontend/Filament asset.
- Dokumentasi API/Postman diperbarui bila kontrak API berubah.
- Tidak ada `.env`, token, dump database, data pribadi, atau credential di commit.

## Testing dan quality check

`phpunit.xml` mengunci test ke SQLite in-memory (`DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:`), cache/session array, queue sync, dan mail array. Full test suite tidak menggunakan database development dari `.env`, dan tidak membutuhkan `npm run build` karena `tests/TestCase.php` memanggil `withoutVite()`.

Jalankan test berikut:

```bash
# Semua test
php artisan test

# Test tertentu
php artisan test --filter=NamaTest
```

Quality check proyek:

```bash
# Laravel formatter
vendor/bin/pint --test

# Validasi dependency metadata
composer validate --strict
composer audit

# Production frontend bundle
npm run build
npm audit
```

## Batasan dan technical debt

Daftar ini adalah batas perilaku aktual, bukan fitur yang dijanjikan. Setiap butir dilacak di proyek Linear [DND (Do and Done)](https://linear.app/oceanspace/project/dnd-do-and-done-6887d5c9b357); hapus butirnya pada PR yang menutup issue terkait.

1. **Authorization API belum setara dengan panel.** KPI, kehadiran, review, cutpoint, activity, overopen, jurnal, request approval, user, dan reminder sudah memiliki guard role/scope pada endpoint utama. Residual audit masih diperlukan untuk leaderboard/export analytics, custom widget, import/export, dan endpoint domain lama lainnya. Linear: [OCE-36](https://linear.app/oceanspace/issue/OCE-36).
2. **Guard custom panel belum seragam.** Import Excel user (hanya super admin) mencari user termasuk yang sudah diarsipkan (`withTrashed()`), lalu me-restore dan memperbaruinya, serta membuat area/divisi/posisi baru bila belum ada. Nested create pada form KPI/User dapat membuat indikator/posisi tanpa mengikuti policy resource master. Form user hanya menawarkan role `ADMIN` kepada super admin, tetapi role lain (termasuk `CHIEF`/`BOD`) tetap dapat diberikan atasan kepada bawahannya. UI visibility bukan pengganti authorization action. Linear: [OCE-33](https://linear.app/oceanspace/issue/OCE-33), [OCE-34](https://linear.app/oceanspace/issue/OCE-34).
3. **Scoring belum memiliki satu implementasi lintas surface.** Dashboard web, beberapa endpoint API, dan export masih memiliki perbedaan formula, unit, dan grade; cutpoint juga belum selalu dikurangi di API/export. Jadikan pipeline `LeaderboardKPI` sebagai baseline perilaku saat ini sambil memusatkan agregasi ke service. Linear: [OCE-39](https://linear.app/oceanspace/issue/OCE-39).
4. **API KPI hanya mendukung sebagian workflow.** API sudah dapat membuat extra task dengan `parent_id` lewat `POST /kpis/{id}/details` dan menegakkan lock periode (`Kpi::isChecklistLockedFor()`) pada mutasi detail KPI, tetapi belum melakukan roll-up nilai extra task ke indikator induk seperti widget Checklist KPI, dan `PUT`/`DELETE /kpis/{id}` belum memeriksa lock periode. Linear: [OCE-35](https://linear.app/oceanspace/issue/OCE-35), [OCE-44](https://linear.app/oceanspace/issue/OCE-44).
5. **Constraint keunikan sebagian masih di application layer.** Contohnya jurnal per user/tanggal dan sejumlah data per user/periode belum semuanya memakai unique constraint database. Linear: [OCE-40](https://linear.app/oceanspace/issue/OCE-40).
6. **Format rekap jurnal bukan file office native.** “PDF” adalah printable HTML dan Word adalah HTML-compatible `.doc`. Linear: [OCE-42](https://linear.app/oceanspace/issue/OCE-42).
7. **Ada rule bisnis berbasis ID.** Form KPI memakai ID kategori KPI 1–3 yang ditulis langsung. Jangan mengurutkan ulang seed/master ID tanpa audit. Aturan cutpoint yang dulu melekat pada user ber-ID 3 sudah menjadi permission `ManageTeam:Cutpoint`. Linear: [OCE-41](https://linear.app/oceanspace/issue/OCE-41).
8. **CI dan monitoring infra belum dipaketkan penuh.** Horizon dan scheduler dijalankan Vito, tetapi automated quality gate sebelum deployment, alert worker, dan backup off-site tetap harus dikonfigurasi pada platform. Linear: [OCE-30](https://linear.app/oceanspace/issue/OCE-30), [OCE-31](https://linear.app/oceanspace/issue/OCE-31), [OCE-32](https://linear.app/oceanspace/issue/OCE-32).
9. **API docs production belum dikonfigurasi.** Scramble membatasi docs di luar environment local sampai Gate akses dibuat. Linear: [OCE-38](https://linear.app/oceanspace/issue/OCE-38).
10. **CORS masih menerima semua origin.** `config/cors.php` memakai `allowed_origins` `*`. Linear: [OCE-37](https://linear.app/oceanspace/issue/OCE-37).

Gunakan bagian ini sebagai checklist pertama ketika mengerjakan hardening dan onboarding teknis.

## Troubleshooting

### Composer menolak versi PHP

Pastikan CLI dan FPM sama-sama memakai PHP 8.3 atau lebih baru:

```bash
php -v
composer check-platform-reqs
```

### Composer melaporkan `ext-intl` atau `ext-iconv` tidak tersedia

Install/aktifkan extension yang hilang untuk versi PHP yang digunakan, lalu ulangi `composer install`. Jangan memakai `--ignore-platform-reqs` sebagai solusi environment normal.

### `Vite manifest not found`

```bash
npm ci
npm run build
php artisan optimize:clear
```

### Perubahan config atau route tidak terbaca

```bash
php artisan optimize:clear
```

### `/docs/api` mengembalikan 403

Pastikan development memakai `APP_ENV=local`. Untuk production, buat Gate `viewApiDocs` sebelum membuka dokumentasi.

### Reminder tidak terkirim

1. Jalankan `php artisan kpi:send-reminders --dry-run`.
2. Periksa rule aktif, tanggal tenggat, offset hari, dan tipe reminder.
3. Periksa email/nomor HP user.
4. Periksa `MAIL_*`, `WAG_URL`, dan `WAG_TOKEN`.
5. Periksa `storage/logs/laravel.log` dan tabel log reminder.
6. Pastikan scheduler aktif dan `APP_URL` menghasilkan link yang benar.

### Rekap jurnal tidak memakai AI

Pastikan `OPENAI_API_KEY` valid dan config cache sudah dibersihkan. Tanpa key atau saat provider gagal, fallback lokal memang digunakan dan proses rekap tetap dilanjutkan.

---

README ini mendokumentasikan perilaku pada branch `staging`. Bila implementasi, formula, authorization, atau alur deployment berubah, perbarui README pada PR yang sama.
