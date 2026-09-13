<div align="center">
  <img src="https://cdn.phototourl.com/free/2026-09-13-e68a5d0b-4f75-4fbb-bf02-7cc6526902f6.png" alt="SAPTO" width="280" />
  <h1>SAPTO</h1>
  <p>Sistem Akreditasi Perguruan Tinggi Online — Universitas Sriwijaya</p>

  <p>
    <a href="https://sapto.unsri.ac.id"><img src="https://img.shields.io/badge/live-sapto.unsri.ac.id-0969da?style=flat-square" alt="Live" /></a>
    <img src="https://img.shields.io/badge/Laravel-13-FF2D20?style=flat-square&logo=laravel&logoColor=white" />
    <img src="https://img.shields.io/badge/PHP-8.5-777BB4?style=flat-square&logo=php&logoColor=white" />
    <img src="https://img.shields.io/badge/MySQL-8-4479A1?style=flat-square&logo=mysql&logoColor=white" />
    <img src="https://img.shields.io/badge/Tailwind_CSS-4-06B6D4?style=flat-square&logo=tailwindcss&logoColor=white" />
    <img src="https://img.shields.io/badge/Docker-Compose-2496ED?style=flat-square&logo=docker&logoColor=white" />
  </p>
</div>

---

SAPTO menyajikan tabel-tabel akreditasi BAN-PT (Tabel 1 s.d. 8.f) yang dibaca dari data Feeder/PDDikti yang sudah disinkronkan ke database. Aplikasi bersifat **read-only** — tidak ada modul input data. Seluruh angka berasal dari mirror Feeder dan API Pangkalan Data UNSRI.

## Table of Contents

- [Architecture](#architecture)
- [Getting Started](#getting-started)
- [Configuration](#configuration)
- [Authentication & Access Control](#authentication--access-control)
- [API Reference](#api-reference)
- [Testing](#testing)
- [Operations](#operations)
- [Contributors](#contributors)

---

## Architecture

| Component | Detail |
|---|---|
| Laravel 13 (PHP 8.5) | Backend dan render Blade |
| Vite + Tailwind 4 | Aset frontend |
| MySQL 8 | Mirror data Feeder |
| Keycloak | SSO UNSRI — `portal-sso.unsri.ac.id` |

Data referensi (program studi, fakultas, dosen, mahasiswa) dibaca dari **database mirror Feeder**, bukan dari API secara langsung. API Pangkalan Data (`PangkalanDataApiClient`) dipakai untuk data yang belum tersedia di mirror.

> **Perhatian:** Tanpa data hasil sync Feeder di tabel-tabel mirror (`list_mahasiswa_lulus_do`, `program_studi`, `list_dosen`, dst.), tabel-tabel BAN-PT akan tampil kosong atau `0` — meski migrasi sudah jalan. Migrasi hanya membuat skema; isinya terisi lewat proses sync terpisah.

| Metode sync | Fungsi |
|---|---|
| `sync.py` | Memindahkan `database/database.sqlite` ke MySQL |
| `php artisan sync:mahasiswa` | Sinkron tabel `list_mahasiswa` saja |

---

## Getting Started

### Prerequisites

- Docker & Docker Compose
- Node.js (untuk build aset frontend)

> Menjalankan di luar Docker tidak disarankan. `composer.json` menyatakan `"php": "^8.3"` namun image Docker memakai PHP 8.5 — jalankan di versi lain berisiko perilaku berbeda dari yang dipakai di server.

### Running the App

```bash
docker compose up -d --build
```

| Service | URL |
|---|---|
| Aplikasi | http://localhost:8020 |
| phpMyAdmin | http://localhost:8086 |

Database MySQL tidak publish port ke host. Untuk akses langsung:

```bash
docker compose exec db mysql -uroot -prootpassword sapto_db
```

### Migrations

Migrasi tidak berjalan otomatis jika `.env` disalin dari `.env.example` (nilai `RUN_MIGRATIONS=false` mengalahkan default compose). Jalankan manual:

```bash
docker compose exec app php artisan migrate --seed --force
```

`KorprodiSeeder` mengisi tabel `penugasan` dari `database/data/korprodi.csv` (98 baris) — hanya bila `penugasan` belum berisi korprodi, sehingga seeding ulang tidak menghidupkan kembali akses yang sudah dicabut.

> Perubahan yang membutuhkan tabel baru harus **dimigrasikan dulu, baru kodenya** — migrasi dibuat aditif agar kode lama tetap berjalan selama jeda tersebut.

### Frontend Assets

```bash
npm install
npm run build   # production
npm run dev     # development dengan HMR
```

Tanpa build awal, halaman depan akan error `Vite manifest not found`.

### Cache Warming

Setiap kali container start, entrypoint memanaskan cache tabel di latar belakang dalam dua tahap:

```
php artisan sapto:warm           # scope universitas  (~10 detik)
php artisan sapto:warm --prodi   # ~97 scope prodi    (~7 menit)
```

Proses ini berjalan otomatis agar pengunjung pertama setelah cache habis tidak menanggung query berat (mis. `dosen-pembimbing-ta` full scan ~400rb baris).

---

## Configuration

```bash
cp .env.example .env
```

### Database

`docker-compose.yml` menyuntikkan `DB_*` sebagai environment variable container sehingga menimpa nilai di `.env`. Pastikan `.env` tidak menyatakan koneksi yang berbeda dari `docker-compose.yml` — perbedaan itu membuat perintah `artisan` dan permintaan web memakai database yang berlainan.

### SSO (Keycloak)

```dotenv
SSO_BASE_URL=https://portal-sso.unsri.ac.id
SSO_REALM=unsri
SSO_CLIENT_ID=app-sapto
SSO_CLIENT_SECRET=rahasia_client
SSO_REDIRECT_URI=http://localhost:8020/auth/callback
```

`SSO_REDIRECT_URI` harus sama persis dengan redirect URI yang terdaftar di Keycloak. Login menggunakan authorization code flow — SAPTO tidak punya form kredensial sendiri. Direct Access Grants boleh dimatikan di client.

### Captcha (Google reCAPTCHA v2 Invisible)

```dotenv
RECAPTCHA_SITE_KEY=
RECAPTCHA_SECRET_KEY=
```

Kosongkan keduanya untuk mematikan captcha. Aktif hanya bila kedua kunci terisi — satu kunci saja dianggap mati. Kunci **wajib bertipe "Invisible reCAPTCHA badge"** (bukan tipe *"I'm not a robot" Checkbox*).

Untuk pengujian lokal (kunci terikat hostname, ditolak jika dibuka via `localhost` atau IP):

| | Kunci uji resmi Google |
|---|---|
| Site Key | `6LeIxAcTAAAAAJcZVRqyHh71UMIEGNQ_MXjiZKhI` |
| Secret Key | `6LeIxAcTAAAAAGG-vFI1TnRWxMZNFuojJ4WifJWe` |

Captcha ini bukan pengganti password — password tetap diketik di halaman Keycloak. Fungsinya menahan bot yang membanjiri `POST /auth/login`. Google yang tidak bisa dihubungi dari server dianggap lolos (dicatat sebagai warning) agar satu gangguan tidak mengunci semua pengguna keluar.

### API Pangkalan Data

```dotenv
PANGKALAN_DATA_BASE_URL=https://pangkalan-data.unsri.ac.id
PANGKALAN_DATA_EMAIL=email_api
PANGKALAN_DATA_PASSWORD="password_api"
PANGKALAN_DATA_TIMEOUT=30
PANGKALAN_DATA_CACHE_TTL=3600

SAPTO_PERGURUAN_TINGGI_KEYWORD="Universitas Sriwijaya"
SAPTO_API_PRODI_MAX_PAGES=100
SAPTO_API_DATA_MAX_PAGES=10
SAPTO_API_ACTIVITY_LOOKUP_LIMIT=600
SAPTO_API_ACTIVITY_POOL_SIZE=20
```

Naikkan `SAPTO_API_DATA_MAX_PAGES` dan `SAPTO_API_ACTIVITY_LOOKUP_LIMIT` untuk cakupan lebih luas. Respons menyertakan `source.partial` untuk menandai data yang masih terkena batas lookup.

---

## Authentication & Access Control

Seluruh halaman dan endpoint API berada di balik middleware `sso.auth`. Tanpa sesi yang sah, halaman depan menampilkan welcome page di URL yang sama, halaman lain dialihkan ke `/`, dan permintaan API dibalas **401**.

### Login Flow

1. Tombol **Masuk** di welcome page → `/auth/login` → halaman login resmi Keycloak.
2. Keycloak kembali ke `/auth/callback`. Akun valid di SSO tapi tidak terdaftar di SAPTO ditolak dengan modal "Akses ditolak".
3. Sesi SSO dipakai bersama aplikasi kampus lain — yang sudah login di aplikasi lain langsung masuk tanpa mengetik ulang.

**Single logout.** `EnsureSsoAuthenticated` memvalidasi ulang sesi ke Keycloak via refresh token, paling sering sekali per 60 detik. Begitu sesi SSO berakhir dari aplikasi manapun, SAPTO ikut keluar dalam ≤60 detik.

### Roles

Cakupan selalu diturunkan dari identitas sesi di server (`App\Support\SaptoUserContext`), tidak pernah dipercaya dari klien.

| Peran | Cakupan |
|---|---|
| Admin (`users.is_admin = true`) | Semua data + halaman admin |
| Rektor (`penugasan`, peran `rektor`) | Semua fakultas dan prodi |
| Dekan (`penugasan`, peran `dekan`) | Dikunci ke fakultasnya; boleh memilih prodi di dalamnya |
| Korprodi (`penugasan`, peran `korprodi`) | Hanya prodinya |

Orang yang punya beberapa peran mendapat peran terluas. Hak akses dihitung ulang tiap request — **mencabut penugasan berlaku seketika**. Status admin disimpan di sesi saat login; pencabutan admin baru berlaku di login berikutnya.

### 403 Responses

| Pesan | Sebab |
|---|---|
| `Akun ini belum terdaftar di SAPTO...` | Bukan admin dan tidak ada di `penugasan` |
| `Program studi akun ini tidak ditemukan pada data referensi SAPTO.` | Kode prodi tidak ada di mirror Feeder — biasanya database belum disinkron |
| `Fakultas akun ini tidak ditemukan pada data referensi SAPTO.` | `fakultas_id` dekan tidak ada di data referensi |
| `Program studi ini berada di luar fakultas akun Anda.` | Dekan meminta prodi fakultas lain |

### Adding an Admin

Admin adalah akun SSO biasa yang ditandai `is_admin = true` di tabel `users`. Tidak ada login lokal — kolom `password` tidak dipakai. Admin tidak bisa dikelola dari UI.

```bash
docker compose exec app php artisan tinker --execute="App\Models\User::updateOrCreate(
    ['email' => 'nama@unsri.ac.id'],
    ['name' => 'Nama Lengkap', 'nomor_identitas' => '197801212008121003', 'is_admin' => true,
     'password' => bcrypt(Illuminate\Support\Str::random(64))]);"
```

### Admin Routes

| Route | Keterangan |
|---|---|
| `GET /admin/peran` | Kelola peran: daftar, filter, cari, tambah akses |
| `POST /admin/peran` | Tambah penugasan |
| `DELETE /admin/peran/{id}` | Cabut penugasan |
| `GET /admin/login-as` | Pilih pengguna untuk disasar |
| `POST /admin/login-as` | Mulai menyamar |
| `POST /admin/stop-impersonating` | Kembali ke akun admin |

Semua route dikunci `is_admin`. Setiap pemberian, pencabutan, dan penyamaran dicatat ke `storage/logs/laravel.log`.

---

## API Reference

Seluruh endpoint bersifat `GET`, membutuhkan sesi login (cookie), dan menerima parameter `ts` (tahun), `fakultas_id` (admin/rektor), dan `program_studi_id` (admin/rektor/dekan).

```bash
# Uji via curl setelah login di browser (salin cookie dari devtools)
curl -b "sapto-session=..." "http://localhost:8020/api/sapto/tables/ipk-lulusan/summary?ts=2026"
```

### Tabel 1 — Kerjasama Tridharma

| Endpoint | Tabel |
|---|---|
| `/api/sapto/tables/kerjasama-pendidikan/summary` | 1 — Pendidikan |
| `/api/sapto/tables/kerjasama-penelitian/summary` | 1 — Penelitian |
| `/api/sapto/tables/kerjasama-pkm/summary` | 1 — PkM |

### Tabel 2 — Mahasiswa Asing

| Endpoint | Tabel |
|---|---|
| `/sapto/mahasiswa-asing` | 2.b |
| `/sapto/mahasiswa-asing/detail` | 2.b (rincian) |

### Tabel 3 — Dosen

| Endpoint | Tabel |
|---|---|
| `/api/sapto/tables/dosen-tetap-pt/summary` | 3.a.1 |
| `/api/sapto/tables/dosen-pembimbing-ta/summary` | 3.a.2 |
| `/api/sapto/tables/dosen-pembimbing-ta/detail` | 3.a.2 (rincian) |
| `/api/sapto/tables/dosen-tidak-tetap/summary` | 3.a.4 |
| `/api/sapto/tables/penelitian-dtps/summary` | 3.b.2 |
| `/api/sapto/tables/pkm-dtps/summary` | 3.b.3 |
| `/api/sapto/tables/publikasi-ilmiah-dtps/summary` | 3.b.4 — Publikasi Ilmiah |
| `/api/sapto/tables/pagelaran-dtps/summary` | 3.b.4 — Pagelaran/Pameran/Presentasi |
| `/api/sapto/tables/hki-paten-dtps/summary` | 3.b.7 — HKI (Paten) |
| `/api/sapto/tables/hki-hak-cipta-dtps/summary` | 3.b.7 — HKI (Hak Cipta) |
| `/api/sapto/tables/teknologi-dtps/summary` | 3.b.7 — Teknologi Tepat Guna |
| `/api/sapto/tables/buku-dtps/summary` | 3.b.7 — Buku ber-ISBN |

### Tabel 8 — Lulusan

| Endpoint | Tabel |
|---|---|
| `/api/sapto/tables/ipk-lulusan/summary` | 8.a |
| `/api/sapto/tables/prestasi-akademik/summary` | 8.b.1 |
| `/api/sapto/tables/prestasi-non-akademik/summary` | 8.b.2 |
| `/api/sapto/tables/masa-studi/summary` | 8.c |
| `/api/sapto/tables/waktu-tunggu/summary` | 8.d.1 |
| `/api/sapto/tables/kesesuaian-bidang-kerja/summary` | 8.d.2 |
| `/api/sapto/tables/tempat-kerja/summary` | 8.e.1 |
| `/api/sapto/tables/referensi-kepuasan-pengguna/summary` | Referensi 8.e.2 |

> Tabel 8.d.1, 8.d.2, 8.e.1, dan Referensi 8.e.2 hanya mengisi baris "Jumlah Lulusan" secara otomatis. Kolom yang membutuhkan hasil survei tracer study alumni selalu bernilai `0` — sumber datanya belum tersinkron. Respons menandainya dengan `source.partial: true`.

### Referensi

| Endpoint | Keterangan |
|---|---|
| `/api/sapto/dashboard/summary` | Ringkasan + `available_years` |
| `/api/sapto/program-studi` | Daftar program studi |
| `/api/sapto/fakultas` | Daftar fakultas |

Sidebar menampilkan seluruh 45 tabel BAN-PT; endpoint di atas adalah yang sudah terimplementasi. Sisanya masih placeholder.

---

## Testing

```bash
docker compose exec app php artisan test
```

Test suite berjalan di atas SQLite in-memory dan tidak pernah menyentuh database MySQL. Isolasi ini dijaga di dua tempat:

- **`tests/TestCase.php`** — memaksa koneksi sqlite `:memory:` di dalam kode, karena `docker-compose.yml` menyuntikkan `DB_CONNECTION=mysql` sebagai environment variable OS yang mengalahkan `<env>` di `phpunit.xml`.
- **`tests/Feature/DatabaseIsolationGuardTest.php`** — menegaskan koneksi aktif benar-benar sqlite, bukan mysql.

> **Jangan hapus kedua guard ini.** Guard ada setelah insiden 2026-07-02, ketika `RefreshDatabase` sempat menjalankan `migrate:fresh` pada database live.

Perlu diketahui: `<env>` di `phpunit.xml` hanya menulis `$_ENV`/`putenv()`, sedangkan Laravel membaca `$_SERVER` lebih dulu. Karena itu `APP_ENV` memakai `<server>` — tanpa itu, CSRF tetap ditegakkan dan seluruh request `POST` di test gagal dengan 419.

---

## Operations

### Port Management

Server ini menjalankan belasan project Docker Compose sekaligus. Port yang bentrok baru ketahuan saat reboot — yang kalah balapan mati dengan exit 255 dan Docker tidak mencoba lagi (insiden 2026-07-26, seluruh stack mati selama 25 jam).

```bash
# Cek port yang sudah terpakai
ss -ltn | awk '{print $4}' | grep -oE '[0-9]+$' | sort -un
```

Port yang digunakan project ini:

| Service | Port |
|---|---|
| App | `8020` |
| phpMyAdmin | `8086` |
| DB | tidak publish port ke host |

Jangan pakai `container_name:` — mematikan namespacing compose dan bisa bentrok dengan project lain yang punya nama service sama.

### Code Hot Reload

Container `app` me-mount root project ke `/var/www/html` — perubahan kode langsung berlaku tanpa rebuild, dengan jeda sampai 60 detik (`opcache.revalidate_freq=60`). Aset Vite tetap harus di-build ulang (`npm run build`) agar class Tailwind baru ikut ter-compile.

### Watchdog

`docker/watchdog.sh` dipasang via cron tiap 5 menit. Menyalakan ulang stack bila `/up` tidak merespons atau ada service compose yang tidak `running`.

```
Log: storage/logs/watchdog.log
```

### Database Backup

`docker/backup-db.sh` dijalankan via cron tiap hari pukul 03:00. Men-dump `sapto_db` ke `BACKUPP_SAPTO_PROD/sapto_db_<timestamp>.sql.gz` dengan retensi 14 hari.

Ini satu-satunya sumber pemulihan untuk tabel `users` (daftar admin) dan `penugasan` (hak akses korprodi/dekan/rektor). Tabel lain adalah mirror Feeder yang bisa disinkron ulang.

```
Log: storage/logs/backup.log
```

### Branch Strategy

| Branch | Keterangan |
|---|---|
| `main` | Branch utama — production |
| `dev-prod`, `DEV` | Kerja harian |
| `dev-<nama>` | Branch pribadi developer |
| `archive/*` | Branch tidak aktif |

Semua perubahan digabung ke `main` lewat pull request.

---

## Contributors

<table>
  <tr>
    <td align="center">
      <a href="https://github.com/XPPawto">
        <img src="https://github.com/XPPawto.png" width="64" height="64" style="border-radius:50%" /><br />
        <sub>XPPawto</sub>
      </a>
    </td>
    <td align="center">
      <a href="https://github.com/HazI66">
        <img src="https://github.com/HazI66.png" width="64" height="64" style="border-radius:50%" /><br />
        <sub>HazI66</sub>
      </a>
    </td>
    <td align="center">
      <a href="https://github.com/Anomabz">
        <img src="https://github.com/Anomabz.png" width="64" height="64" style="border-radius:50%" /><br />
        <sub>Anomabz</sub>
      </a>
    </td>
    <td align="center">
      <a href="https://github.com/AryaKusuma222">
        <img src="https://github.com/AryaKusuma222.png" width="64" height="64" style="border-radius:50%" /><br />
        <sub>AryaKusuma222</sub>
      </a>
    </td>
  </tr>
</table>

---

<sub>Universitas Sriwijaya — <a href="https://sapto.unsri.ac.id">sapto.unsri.ac.id</a></sub>
