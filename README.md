# SAPTO

Aplikasi pelaporan Tridharma Universitas Sriwijaya. Menyajikan tabel-tabel
akreditasi BAN-PT (Tabel 1 s.d. 8.f), dibaca dari data Feeder/PDDikti yang sudah
disinkronkan ke database. Tab default saat aplikasi dibuka adalah Tabel 1
Kerjasama Tridharma - Pendidikan.

Aplikasi bersifat **read-only**: tidak ada modul input data. Seluruh angka
berasal dari mirror Feeder dan API Pangkalan Data UNSRI.

## Daftar isi

- [Arsitektur dan sumber data](#arsitektur-dan-sumber-data)
- [Menjalankan aplikasi](#menjalankan-aplikasi)
- [Konfigurasi](#konfigurasi)
- [Autentikasi dan hak akses](#autentikasi-dan-hak-akses)
- [API](#api)
- [Testing](#testing)
- [Catatan operasional](#catatan-operasional)

## Arsitektur dan sumber data

| Komponen | Keterangan |
| --- | --- |
| Laravel 13 (PHP 8.4.1+) | Backend dan render Blade |
| Vite + Tailwind 4 | Aset frontend |
| MySQL 8 | Mirror data Feeder |
| Keycloak | SSO UNSRI (`portal-sso.unsri.ac.id`) |

Data referensi (program studi, fakultas, dosen, mahasiswa) dibaca dari
**database mirror Feeder**, bukan dari API secara langsung — lihat
`SaptoProgramStudiRepository::programStudis()` yang memakai `DB::select` dengan
cache. API Pangkalan Data (`PangkalanDataApiClient`) dipakai untuk data yang
belum tersedia di mirror.

Konsekuensinya: **tanpa database berisi hasil sync Feeder, seluruh tabel akan
kosong dan API membalas 403**, meski aplikasi berjalan normal.

### Ketergantungan lintas project di server

Di server produksi, repo ini berjalan sebagai compose project **`sapto-prod`**
(port 8020), tetapi databasenya **menumpang milik project `sapto`** (container
`sapto-db-1`, port 8001) yang berisi hasil sync Feeder:

```
project sapto-prod (repo ini)          project sapto
┌─────────────────────┐                ┌─────────────────────┐
│ sapto-prod-app-1    │───────┐        │ sapto-app-1  :8001  │
│           :8020     │       │        │ sapto-db-1 ◄────────┼── hasil sync Feeder
│ sapto-prod-db-1     │       └────────┼─► (via network sapto_default)
└─────────────────────┘                └─────────────────────┘
```

Inilah sebabnya `docker-compose.yml` memakai `DB_HOST: sapto-db-1` dan
mendeklarasikan network `sapto_default` sebagai `external`. **Jangan diubah
tanpa memindahkan sumber datanya lebih dulu** — mengarahkan `DB_HOST` ke service
`db` lokal akan membuat aplikasi tetap jalan tetapi menampilkan database kosong.

`sync.py` menyalin isi `database/database.sqlite` ke MySQL, dipakai saat
memindahkan hasil sync antar-lingkungan.

## Menjalankan aplikasi

```bash
docker compose up -d --build
```

Aplikasi tersedia di `http://localhost:8020`, phpMyAdmin di
`http://localhost:8085` (server `db`, user `root`, password `rootpassword`).

Menjalankan di luar Docker praktis tidak disarankan: `composer.json` menyatakan
`"php": "^8.3"`, tetapi `composer.lock` menuntut **PHP >= 8.4.1**, sehingga
`artisan` pada PHP 8.3 langsung gagal di `platform_check.php`. Image Docker
memakai PHP 8.5.

Aset frontend perlu dibangun sekali, jika tidak `/login` akan error 500
(`Vite manifest not found`):

```bash
npm install
npm run build     # atau: npm run dev (HMR)
```

Migrasi tidak berjalan otomatis kecuali `RUN_MIGRATIONS=true`. Untuk menyiapkan
skema pada database kosong:

```bash
docker compose exec app php artisan migrate --seed --force
```

Seeder mengisi tabel `korprodi` dari `database/data/korprodi.csv` (98 baris).
`ProgramStudiSeeder` sengaja dinonaktifkan — lihat penjelasannya di
`database/seeders/DatabaseSeeder.php`.

## Konfigurasi

Salin `.env.example` menjadi `.env`, lalu isi bagian berikut.

### Database

`docker-compose.yml` sudah menyuntikkan `DB_*` sebagai environment variable
container, sehingga menimpa nilai di `.env`. Perlu diketahui: `php artisan
serve` membaca ulang `.env` untuk proses anaknya, jadi **pastikan `.env` tidak
menyatakan koneksi yang berbeda dari `docker-compose.yml`** — perbedaan itu
membuat perintah `artisan` dan permintaan web memakai database yang berlainan.

### SSO (Keycloak)

```dotenv
SSO_BASE_URL=https://portal-sso.unsri.ac.id
SSO_REALM=unsri
SSO_CLIENT_ID=app-sapto
SSO_CLIENT_SECRET=rahasia_client
SSO_REDIRECT_URI=http://localhost:8020/auth/callback
```

`SSO_REDIRECT_URI` harus sama persis dengan redirect URI yang terdaftar di
Keycloak untuk client tersebut. Login form sendiri memakai grant
`password` (Direct Access Grants harus aktif di client).

### API Pangkalan Data

```dotenv
PANGKALAN_DATA_BASE_URL=https://pangkalan-data.unsri.ac.id
PANGKALAN_DATA_EMAIL=email_api
PANGKALAN_DATA_PASSWORD="password_api"
PANGKALAN_DATA_TIMEOUT=30
PANGKALAN_DATA_CACHE_TTL=3600
```

Endpoint `all-prodi` mengembalikan data nasional, sehingga aplikasi mengambil
profil PT UNSRI lalu memfilter daftar prodi dari halaman-halaman `all-prodi`.
Batas penelusuran diatur lewat:

```dotenv
SAPTO_PERGURUAN_TINGGI_KEYWORD="Universitas Sriwijaya"
SAPTO_API_PRODI_MAX_PAGES=100
SAPTO_API_DATA_MAX_PAGES=10
SAPTO_API_ACTIVITY_LOOKUP_LIMIT=600
SAPTO_API_ACTIVITY_POOL_SIZE=20
```

Naikkan `SAPTO_API_DATA_MAX_PAGES` dan `SAPTO_API_ACTIVITY_LOOKUP_LIMIT` bila
ingin cakupan lebih luas. Respons menyertakan `source.partial` untuk menandai
data yang masih terkena batas lookup.

## Autentikasi dan hak akses

Seluruh halaman dan endpoint API berada di balik middleware `sso.auth`. Tanpa
sesi SSO yang sah: permintaan web dialihkan ke `/login`, permintaan API dibalas
**401**.

Alurnya:

1. `/login` — form milik SAPTO sendiri. Kredensial divalidasi ke Keycloak
   server-side (`grant_type=password`).
2. Bila Keycloak tidak bisa memutuskan (direct grant nonaktif, MFA, required
   action), pengguna diarahkan ke halaman SSO resmi lewat `/auth/login`.
3. Akun yang **valid di SSO tetapi bukan korprodi terdaftar ditolak** —
   NIP (`nomor_identitas`) dicocokkan ke tabel `korprodi`.

### Cakupan data

Cakupan **selalu diturunkan dari identitas sesi, tidak pernah dipercaya dari
klien** (lihat `App\Support\SaptoUserContext`). Ada dua level:

| Role | Siapa | Cakupan |
| --- | --- | --- |
| `prodi` | Korprodi (NIP cocok di tabel `korprodi`) | Hanya prodi yang dipegang |
| `universitas` | Akun admin (`users.is_admin = true`) | Seluruh fakultas/prodi |

Role `fakultas` belum dipakai. NIP korprodi yang tidak cocok **ditolak
sepenuhnya**, bukan diturunkan ke akses penuh.

> **Catatan:** versi lama README mendokumentasikan header `X-SAPTO-Role`,
> `X-SAPTO-Fakultas-Id`, dan `X-SAPTO-Program-Studi-Id` sebagai penentu role.
> Header itu **sudah dihapus** — dulu siapa pun bisa mengaku sebagai
> `universitas` dan memperoleh akses penuh. Satu-satunya sisa adalah
> `X-SAPTO-Program-Studi-Id`/`program_studi_id`, yang hanya dihormati untuk
> korprodi dengan jabatan ganda, dan hanya bila menyebut prodi yang memang
> dipegang NIP tersebut.

Kemungkinan balasan 403:

| Pesan | Sebab |
| --- | --- |
| `Akun SSO tidak memiliki nomor identitas...` | Klaim `nomor_identitas` kosong |
| `Akun ini belum terdaftar sebagai koordinator program studi di SAPTO.` | NIP tidak ada di tabel `korprodi` |
| `Program studi akun ini tidak ditemukan pada data referensi SAPTO.` | Prodi tidak ada di mirror Feeder (**biasanya karena database belum disinkron**) |

### Akun admin dan impersonation

Akun admin/developer SAPTO **tidak ada di Keycloak**. Login lewat form `/login`
yang sama, tetapi kredensialnya dicek secara lokal: `username` dicocokkan ke
`users.nomor_identitas` (dengan `is_admin = true`) dan password diverifikasi
terhadap hash bcrypt di `users.password` — lihat
`SsoController::attemptLocalAdminLogin()`.

Untuk menguji tampilan sebagai korprodi tertentu, admin memakai fitur "login
sebagai":

| Route | Keterangan |
| --- | --- |
| `GET /admin/login-as` | Daftar korprodi yang bisa dipakai |
| `POST /admin/login-as` | Mulai menyamar sebagai satu NIP |
| `POST /admin/stop-impersonating` | Kembali ke akun admin |

Semuanya berada di balik `sso.auth` dan dikunci `is_admin`; akun non-admin
dibalas **403**.

> **Catatan:** route `/dev/login-as` yang ada di versi sebelumnya **sudah
> dihapus**. Route itu di-gate `app()->environment('local')`, tetapi container
> memang berjalan dengan `APP_ENV=local`, sehingga gate-nya tidak pernah aktif —
> siapa pun yang bisa menjangkau aplikasi dapat menyamar menjadi korprodi mana
> pun tanpa password. `/admin/login-as` adalah penggantinya.

## API

Seluruh endpoint bersifat `GET`, **membutuhkan sesi login** (cookie), dan
menerima parameter `ts` (tahun) serta `program_studi_id`. Tanpa sesi: **401**.

Paling mudah diuji lewat browser setelah login. Untuk `curl`, ambil cookie sesi
dari form `/login` (butuh `_token` CSRF), lalu:

```bash
curl -b cookies.txt "http://localhost:8020/api/sapto/tables/ipk-lulusan/summary?ts=2026"
```

| Endpoint | Keterangan |
| --- | --- |
| `/api/sapto/dashboard/summary` | Ringkasan + `available_years` (halaman dashboard sudah dihapus, endpoint masih ada) |
| `/api/sapto/program-studi` | Daftar program studi |
| `/api/sapto/fakultas` | Daftar fakultas |
| `/api/sapto/tables/kerjasama-pendidikan/summary` | Tabel 1 — Pendidikan |
| `/api/sapto/tables/kerjasama-penelitian/summary` | Tabel 1 — Penelitian |
| `/api/sapto/tables/kerjasama-pkm/summary` | Tabel 1 — PkM |
| `/api/sapto/tables/dosen-tetap-pt/summary` | Tabel 3.a.1 |
| `/api/sapto/tables/dosen-pembimbing-ta/summary` | Tabel 3.a.2 |
| `/api/sapto/tables/dosen-pembimbing-ta/detail` | Tabel 3.a.2 (rincian) |
| `/api/sapto/tables/dosen-tidak-tetap/summary` | Tabel 3.a.4 |
| `/api/sapto/tables/penelitian-dtps/summary` | Tabel 3.b.2 |
| `/api/sapto/tables/ipk-lulusan/summary` | Tabel 8.a |
| `/api/sapto/tables/masa-studi/summary` | Tabel 8.c |
| `/sapto/mahasiswa-asing` | Tabel 2.b (jalur web, tanpa prefix `api`) |
| `/sapto/mahasiswa-asing/detail` | Tabel 2.b (rincian) |

Sidebar menampilkan seluruh 45 tabel BAN-PT; endpoint di atas adalah yang sudah
terimplementasi. Sisanya masih placeholder.

## Testing

```bash
docker compose exec app php artisan test
```

Test suite berjalan di atas **SQLite in-memory** dan tidak pernah menyentuh
database MySQL. Isolasi ini dijaga di dua tempat:

- `tests/TestCase.php` — memaksa koneksi sqlite `:memory:` **di dalam kode**,
  karena `docker-compose.yml` menyuntikkan `DB_CONNECTION=mysql` sebagai
  environment variable OS yang mengalahkan `<env>` di `phpunit.xml`. Guard ini
  ada setelah insiden 2026-07-02, ketika `RefreshDatabase` sempat menjalankan
  `migrate:fresh` pada database live. **Jangan dihapus.**
- `tests/Feature/DatabaseIsolationGuardTest.php` — menegaskan koneksi aktif
  benar-benar sqlite, bukan mysql.

Perlu diketahui: `<env>` di `phpunit.xml` hanya menulis `$_ENV`/`putenv()`,
sedangkan Laravel membaca `$_SERVER` lebih dulu. Karena itu `APP_ENV` memakai
`<server>` — tanpa itu, Laravel tidak sadar sedang testing, CSRF tetap
ditegakkan, dan seluruh `POST /login` gagal dengan 419.

## Catatan operasional

**Nama folder project harus bukan `sapto`.** Compose menamai default network
sebuah project `<project>_default`. Bila folder bernama `sapto`, network itu
menjadi `sapto_default` dan bertabrakan dengan network `external` yang
dideklarasikan, sehingga `docker compose up` gagal:

```
network sapto_default declared as external, but could not be found
```

Di server tidak terjadi karena project bernama `sapto-prod`. Untuk pengembangan
lokal, pakai nama folder lain (mis. `sapto-prod`), atau buat network stub:

```bash
docker network create --label com.docker.compose.project=sapto \
  --label com.docker.compose.network=default sapto_default
```

**Branch.** `main` adalah branch utama; kerja harian lewat `dev-prod`, `DEV`,
atau branch pribadi (`dev-<nama>`), digabung ke `main` lewat pull request.
Branch tidak aktif diarsipkan ke namespace `archive/`.
