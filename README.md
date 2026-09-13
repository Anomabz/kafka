<div align="center">

<img src="https://cdn.phototourl.com/free/2026-09-13-e68a5d0b-4f75-4fbb-bf02-7cc6526902f6.png" alt="SAPTO Logo" width="180"/>

# SAPTO

**Sistem Aplikasi Pelaporan Tridharma**
Universitas Sriwijaya

[![Laravel](https://img.shields.io/badge/Laravel-13-FF2D20?style=for-the-badge&logo=laravel&logoColor=white)](https://laravel.com)
[![PHP](https://img.shields.io/badge/PHP-8.5-777BB4?style=for-the-badge&logo=php&logoColor=white)](https://php.net)
[![MySQL](https://img.shields.io/badge/MySQL-8-4479A1?style=for-the-badge&logo=mysql&logoColor=white)](https://mysql.com)
[![Tailwind CSS](https://img.shields.io/badge/Tailwind_CSS-4-06B6D4?style=for-the-badge&logo=tailwindcss&logoColor=white)](https://tailwindcss.com)
[![Docker](https://img.shields.io/badge/Docker-Compose-2496ED?style=for-the-badge&logo=docker&logoColor=white)](https://docker.com)
[![Keycloak](https://img.shields.io/badge/SSO-Keycloak-4C90C0?style=for-the-badge&logo=keycloak&logoColor=white)](https://keycloak.org)

[![Status](https://img.shields.io/badge/Status-Production-brightgreen?style=flat-square)](https://sapto.unsri.ac.id)
[![Read Only](https://img.shields.io/badge/Mode-Read--Only-blue?style=flat-square)](#)
[![BAN-PT](https://img.shields.io/badge/Akreditasi-BAN--PT-orange?style=flat-square)](#)
[![Website](https://img.shields.io/badge/🌐_Live_App-sapto.unsri.ac.id-success?style=flat-square)](https://sapto.unsri.ac.id)

---

*Menyajikan tabel-tabel akreditasi BAN-PT (Tabel 1 s.d. 8.f), dibaca langsung dari data Feeder/PDDikti yang sudah disinkronkan ke database.*

</div>

---

## 📋 Daftar Isi

- [✨ Fitur](#-fitur)
- [🏗️ Arsitektur dan Sumber Data](#️-arsitektur-dan-sumber-data)
- [🚀 Menjalankan Aplikasi](#-menjalankan-aplikasi)
- [⚙️ Konfigurasi](#️-konfigurasi)
- [🔐 Autentikasi dan Hak Akses](#-autentikasi-dan-hak-akses)
- [📡 API](#-api)
- [🧪 Testing](#-testing)
- [🛠️ Catatan Operasional](#️-catatan-operasional)
- [👥 Tim Pengembang](#-tim-pengembang)

---

## ✨ Fitur

> **SAPTO bersifat read-only** — tidak ada modul input data. Seluruh angka berasal dari mirror Feeder dan API Pangkalan Data UNSRI.

```
📊  45 Tabel BAN-PT (Tabel 1 s.d. 8.f)
🔄  Sinkronisasi otomatis dari Feeder/PDDikti
🔒  Single Sign-On via Keycloak UNSRI
👥  Role-based access (Admin / Rektor / Dekan / Korprodi)
⚡  Cache warming otomatis saat container start
🤖  reCAPTCHA v2 Invisible (opsional)
```

---

## 🏗️ Arsitektur dan Sumber Data

```
┌─────────────────────────────────────────────────────────────────┐
│                         SAPTO Stack                             │
│                                                                 │
│   ┌──────────────┐    ┌──────────────┐    ┌──────────────────┐  │
│   │  Laravel 13  │◄──►│   MySQL 8    │◄───│  Feeder/PDDikti  │  │
│   │  PHP 8.5     │    │  (mirror)    │    │  (data source)   │  │
│   │  Blade       │    └──────────────┘    └──────────────────┘  │
│   └──────┬───────┘                                              │
│          │              ┌──────────────┐                        │
│   ┌──────▼───────┐      │   Keycloak   │                        │
│   │  Vite +      │      │  SSO UNSRI   │                        │
│   │  Tailwind 4  │      │  (autentik.) │                        │
│   └──────────────┘      └──────────────┘                        │
└─────────────────────────────────────────────────────────────────┘
```

| Komponen | Versi | Keterangan |
|---|---|---|
| 🐘 Laravel | 13 (PHP 8.5) | Backend dan render Blade |
| ⚡ Vite + Tailwind | 4 | Aset frontend |
| 🐬 MySQL | 8 | Mirror data Feeder |
| 🔑 Keycloak | — | SSO UNSRI (`portal-sso.unsri.ac.id`) |

> **⚠️ Penting:** Tanpa data hasil sync Feeder di tabel-tabel mirror, tabel-tabel BAN-PT akan tampil kosong atau 0 — meski migrasi sudah jalan dan aplikasi berjalan normal. Migrasi hanya membuat skema; isinya terisi lewat proses sync terpisah.

### Proses Sinkronisasi Data

| Metode | Fungsi |
|---|---|
| `sync.py` | Memindahkan `database/database.sqlite` ke MySQL |
| `php artisan sync:mahasiswa` | Sinkron tabel `list_mahasiswa` saja |

---

## 🚀 Menjalankan Aplikasi

### Dengan Docker (Direkomendasikan)

```bash
docker compose up -d --build
```

| Layanan | URL |
|---|---|
| 🌐 Aplikasi | `http://localhost:8020` |
| 🗄️ phpMyAdmin | `http://localhost:8086` |

> **Kredensial phpMyAdmin:** server `db`, user `root`, password `rootpassword`

> ⚠️ Database MySQL **tidak** publish port ke host. Untuk akses langsung gunakan phpMyAdmin atau:
> ```bash
> docker compose exec db mysql -uroot -prootpassword sapto_db
> ```

### Menjalankan Migrasi

Migrasi tidak berjalan otomatis. Jalankan manual:

```bash
docker compose exec app php artisan migrate --seed --force
```

> **Catatan:** Perubahan yang membutuhkan tabel baru harus **dimigrasikan dulu, baru kodenya** — karena kode ter-mount langsung ke container.

### Membangun Aset Frontend

Aset frontend perlu dibangun sekali. Tanpa ini, halaman depan akan error `Vite manifest not found`:

```bash
npm install
npm run build     # production build
# atau
npm run dev       # development dengan HMR
```

### Cache Warming

Entrypoint secara otomatis memanaskan cache tabel di latar belakang setiap kali container start:

```
Tahap 1: Scope universitas  (~10 detik)
Tahap 2: ~97 scope prodi    (~7 menit)
```

```bash
# Jalankan manual jika diperlukan
php artisan sapto:warm
php artisan sapto:warm --prodi
```

---

## ⚙️ Konfigurasi

Salin `.env.example` menjadi `.env`, lalu isi bagian berikut:

```bash
cp .env.example .env
```

### 🗄️ Database

> `docker-compose.yml` sudah menyuntikkan `DB_*` sebagai environment variable container, sehingga menimpa nilai di `.env`.

### 🔑 SSO (Keycloak)

```dotenv
SSO_BASE_URL=https://portal-sso.unsri.ac.id
SSO_REALM=unsri
SSO_CLIENT_ID=app-sapto
SSO_CLIENT_SECRET=rahasia_client
SSO_REDIRECT_URI=http://localhost:8020/auth/callback
```

> **Catatan:** `SSO_REDIRECT_URI` harus sama persis dengan redirect URI yang terdaftar di Keycloak. Direct Access Grants boleh dimatikan — SAPTO tidak punya form kredensial sendiri.

### 🤖 Captcha (Google reCAPTCHA v2 Invisible)

```dotenv
RECAPTCHA_SITE_KEY=
RECAPTCHA_SECRET_KEY=
```

> Kosongkan **keduanya** untuk mematikan captcha. Aktif hanya bila kedua kunci terisi.
> Kunci **wajib bertipe "Invisible reCAPTCHA badge"**.
>
> Untuk uji lokal, gunakan kunci uji resmi Google:
> - Site Key: `6LeIxAcTAAAAAJcZVRqyHh71UMIEGNQ_MXjiZKhI`
> - Secret Key: `6LeIxAcTAAAAAGG-vFI1TnRWxMZNFuojJ4WifJWe`

### 📡 API Pangkalan Data

```dotenv
PANGKALAN_DATA_BASE_URL=https://pangkalan-data.unsri.ac.id
PANGKALAN_DATA_EMAIL=email_api
PANGKALAN_DATA_PASSWORD="password_api"
PANGKALAN_DATA_TIMEOUT=30
PANGKALAN_DATA_CACHE_TTL=3600
```

```dotenv
SAPTO_PERGURUAN_TINGGI_KEYWORD="Universitas Sriwijaya"
SAPTO_API_PRODI_MAX_PAGES=100
SAPTO_API_DATA_MAX_PAGES=10
SAPTO_API_ACTIVITY_LOOKUP_LIMIT=600
SAPTO_API_ACTIVITY_POOL_SIZE=20
```

> Naikkan `SAPTO_API_DATA_MAX_PAGES` dan `SAPTO_API_ACTIVITY_LOOKUP_LIMIT` bila ingin cakupan lebih luas.

---

## 🔐 Autentikasi dan Hak Akses

### Alur Login

```
Tombol "Masuk"
     │
     ▼
 /auth/login ──────► Halaman Login Keycloak (password diketik di sini)
                              │
                              ▼
                      /auth/callback
                              │
                    ┌─────────┴──────────┐
                    │                    │
               Terdaftar?           Tidak terdaftar
                    │                    │
                    ▼                    ▼
               Masuk ✅         Modal "Akses ditolak" ❌
```

> Sesi SSO dipakai bersama aplikasi kampus lain — yang sudah login di aplikasi lain **langsung masuk** tanpa mengetik ulang.

### Peran dan Cakupan Data

| Peran | Sumber | Cakupan |
|---|---|---|
| 👑 **Admin** | `users.is_admin = true` | Semua data + halaman admin |
| 🏛️ **Rektor** | `penugasan`, peran `rektor` | Semua fakultas dan prodi |
| 🎓 **Dekan** | `penugasan`, peran `dekan` | Dikunci ke fakultasnya |
| 📚 **Korprodi** | `penugasan`, peran `korprodi` | Hanya prodinya |

> **Catatan:** Orang yang punya beberapa peran mendapat **peran terluas**. Hak akses dihitung ulang tiap request — **mencabut penugasan berlaku seketika**.

### Kemungkinan Error 403

| Pesan | Sebab |
|---|---|
| `Akun ini belum terdaftar di SAPTO...` | Bukan admin dan tidak ada di `penugasan` |
| `Program studi akun ini tidak ditemukan...` | Kode prodi tidak ada di mirror Feeder (database belum sync) |
| `Fakultas akun ini tidak ditemukan...` | `fakultas_id` dekan tidak ada di data referensi |
| `Program studi ini berada di luar fakultas akun Anda.` | Dekan meminta prodi fakultas lain |

### Menambah Akun Admin

```bash
docker compose exec app php artisan tinker --execute="App\Models\User::updateOrCreate(
    ['email' => 'nama@unsri.ac.id'],
    ['name' => 'Nama Lengkap', 'nomor_identitas' => '197801212008121003', 'is_admin' => true,
     'password' => bcrypt(Illuminate\Support\Str::random(64))]);"
```

### Halaman Admin

| Route | Keterangan |
|---|---|
| `GET /admin/peran` | Kelola peran: daftar, filter, cari, tambah akses |
| `POST /admin/peran` | Tambah penugasan |
| `DELETE /admin/peran/{id}` | Cabut penugasan |
| `GET /admin/login-as` | Login sebagai pengguna lain |
| `POST /admin/login-as` | Mulai menyamar |
| `POST /admin/stop-impersonating` | Kembali ke akun admin |

---

## 📡 API

> Seluruh endpoint bersifat `GET`, membutuhkan **sesi login** (cookie), dan mengembalikan **401** tanpa sesi.

### Cara Uji dengan curl

```bash
# Login lewat browser, salin cookie sapto-session dari devtools
curl -b "sapto-session=..." "http://localhost:8020/api/sapto/tables/ipk-lulusan/summary?ts=2026"
```

### Parameter Umum

| Parameter | Keterangan |
|---|---|
| `ts` | Tahun data |
| `fakultas_id` | Filter fakultas (admin/rektor) |
| `program_studi_id` | Filter program studi (admin/rektor/dekan) |

### Daftar Endpoint

<details>
<summary><strong>📊 Dashboard & Referensi</strong></summary>

| Endpoint | Keterangan |
|---|---|
| `/api/sapto/dashboard/summary` | Ringkasan + `available_years` |
| `/api/sapto/program-studi` | Daftar program studi |
| `/api/sapto/fakultas` | Daftar fakultas |

</details>

<details>
<summary><strong>🤝 Tabel 1 — Kerjasama Tridharma</strong></summary>

| Endpoint | Keterangan |
|---|---|
| `/api/sapto/tables/kerjasama-pendidikan/summary` | Tabel 1 — Pendidikan |
| `/api/sapto/tables/kerjasama-penelitian/summary` | Tabel 1 — Penelitian |
| `/api/sapto/tables/kerjasama-pkm/summary` | Tabel 1 — PkM |

</details>

<details>
<summary><strong>🧑‍🏫 Tabel 2 — Mahasiswa Asing</strong></summary>

| Endpoint | Keterangan |
|---|---|
| `/sapto/mahasiswa-asing` | Tabel 2.b (jalur web) |
| `/sapto/mahasiswa-asing/detail` | Tabel 2.b (rincian) |

</details>

<details>
<summary><strong>👨‍🎓 Tabel 3 — Dosen</strong></summary>

| Endpoint | Keterangan |
|---|---|
| `/api/sapto/tables/dosen-tetap-pt/summary` | Tabel 3.a.1 — Dosen Tetap PT |
| `/api/sapto/tables/dosen-pembimbing-ta/summary` | Tabel 3.a.2 — Dosen Pembimbing TA |
| `/api/sapto/tables/dosen-pembimbing-ta/detail` | Tabel 3.a.2 (rincian) |
| `/api/sapto/tables/dosen-tidak-tetap/summary` | Tabel 3.a.4 — Dosen Tidak Tetap |
| `/api/sapto/tables/penelitian-dtps/summary` | Tabel 3.b.2 — Penelitian DTPS |
| `/api/sapto/tables/pkm-dtps/summary` | Tabel 3.b.3 — PkM DTPS |
| `/api/sapto/tables/publikasi-ilmiah-dtps/summary` | Tabel 3.b.4 — Publikasi Ilmiah DTPS |
| `/api/sapto/tables/pagelaran-dtps/summary` | Tabel 3.b.4 — Pagelaran/Pameran/Presentasi DTPS |
| `/api/sapto/tables/hki-paten-dtps/summary` | Tabel 3.b.7 — HKI (Paten) |
| `/api/sapto/tables/hki-hak-cipta-dtps/summary` | Tabel 3.b.7 — HKI (Hak Cipta) |
| `/api/sapto/tables/teknologi-dtps/summary` | Tabel 3.b.7 — Teknologi Tepat Guna |
| `/api/sapto/tables/buku-dtps/summary` | Tabel 3.b.7 — Buku ber-ISBN |

</details>

<details>
<summary><strong>🎓 Tabel 8 — Lulusan & Alumni</strong></summary>

| Endpoint | Keterangan |
|---|---|
| `/api/sapto/tables/ipk-lulusan/summary` | Tabel 8.a — IPK Lulusan |
| `/api/sapto/tables/prestasi-akademik/summary` | Tabel 8.b.1 — Prestasi Akademik |
| `/api/sapto/tables/prestasi-non-akademik/summary` | Tabel 8.b.2 — Prestasi Non-Akademik |
| `/api/sapto/tables/masa-studi/summary` | Tabel 8.c — Masa Studi |
| `/api/sapto/tables/waktu-tunggu/summary` | Tabel 8.d.1 — Waktu Tunggu Lulusan |
| `/api/sapto/tables/kesesuaian-bidang-kerja/summary` | Tabel 8.d.2 — Kesesuaian Bidang Kerja |
| `/api/sapto/tables/tempat-kerja/summary` | Tabel 8.e.1 — Tempat Kerja Lulusan |
| `/api/sapto/tables/referensi-kepuasan-pengguna/summary` | Tabel Referensi 8.e.2 |

> **⚠️ Catatan Tabel 8.d–8.e:** Kolom yang butuh hasil survei tracer study alumni selalu bernilai 0 karena sumber datanya belum tersinkron. Respons API menandainya lewat `source.partial: true`.

</details>

---

## 🧪 Testing

```bash
docker compose exec app php artisan test
```

Test suite berjalan di atas **SQLite in-memory** dan tidak pernah menyentuh database MySQL.

### Proteksi Isolasi Database

> **⚠️ Jangan hapus guard berikut ini!**

| File | Fungsi |
|---|---|
| `tests/TestCase.php` | Memaksa koneksi sqlite `:memory:` di dalam kode |
| `tests/Feature/DatabaseIsolationGuardTest.php` | Menegaskan koneksi aktif benar-benar sqlite |

Guard ini ada setelah **insiden 2026-07-02**, ketika `RefreshDatabase` sempat menjalankan `migrate:fresh` pada database live.

---

## 🛠️ Catatan Operasional

### ⚠️ Manajemen Port

Server menjalankan belasan project Docker Compose sekaligus. Port yang bentrok baru ketahuan saat reboot — yang kalah balapan mati dengan exit 255.

```bash
# Cek port yang sudah terpakai sebelum menambah ports:
ss -ltn | awk '{print $4}' | grep -oE '[0-9]+$' | sort -un
```

| Service | Port Host |
|---|---|
| App | `8020` |
| phpMyAdmin | `8086` |
| DB (MySQL) | *(tidak publish port)* |

**Aturan wajib:**
- ❌ Jangan publish port host kecuali benar-benar diakses dari luar
- ❌ Jangan pakai `container_name:` — bisa bentrok dengan project lain
- ✅ Selalu cek port bebas sebelum menambah `ports:`

### 🔄 Hot Reload Kode

Container `app` me-mount root project ke `/var/www/html` — **perubahan kode langsung berlaku tanpa rebuild**, dengan jeda sampai 60 detik (opcache `revalidate_freq=60`).

> Aset Vite tetap harus di-build ulang (`npm run build`) agar class Tailwind baru ikut ter-compile.

### 🐕 Watchdog

`docker/watchdog.sh` (cron tiap 5 menit) menyalakan ulang stack bila `/up` mati atau ada service yang tidak `running`.

```
Log: storage/logs/watchdog.log
```

### 💾 Backup Database

`docker/backup-db.sh` (cron tiap hari 03:00) men-dump `sapto_db` ke `BACKUPP_SAPTO_PROD/sapto_db_<timestamp>.sql.gz` — retensi 14 hari.

> **Ini satu-satunya sumber pemulihan untuk:**
> - Tabel `users` (daftar admin)
> - Tabel `penugasan` (hak akses korprodi/dekan/rektor)
>
> Tabel lain adalah mirror Feeder yang bisa disinkron ulang.

```
Log: storage/logs/backup.log
```

### 🌿 Branch Strategy

| Branch | Fungsi |
|---|---|
| `main` | Branch utama (production) |
| `dev-prod` / `DEV` | Kerja harian |
| `dev-<nama>` | Branch pribadi developer |
| `archive/*` | Branch tidak aktif yang diarsipkan |

> Semua perubahan digabung ke `main` lewat **pull request**.

---

## 👥 Tim Pengembang

<div align="center">

<table>
  <tr>
    <td align="center">
      <a href="https://github.com/XPPawto">
        <img src="https://github.com/XPPawto.png" width="80" height="80" style="border-radius:50%"/><br/>
        <sub><b>XPPawto</b></sub>
      </a>
    </td>
    <td align="center">
      <a href="https://github.com/HazI66">
        <img src="https://github.com/HazI66.png" width="80" height="80" style="border-radius:50%"/><br/>
        <sub><b>HazI66</b></sub>
      </a>
    </td>
    <td align="center">
      <a href="https://github.com/Anomabz">
        <img src="https://github.com/Anomabz.png" width="80" height="80" style="border-radius:50%"/><br/>
        <sub><b>Anomabz</b></sub>
      </a>
    </td>
    <td align="center">
      <a href="https://github.com/AryaKusuma222">
        <img src="https://github.com/AryaKusuma222.png" width="80" height="80" style="border-radius:50%"/><br/>
        <sub><b>AryaKusuma222</b></sub>
      </a>
    </td>
  </tr>
</table>

</div>

---

<div align="center">

**SAPTO** — Sistem Aplikasi Pelaporan Tridharma Universitas Sriwijaya

[![Website](https://img.shields.io/badge/🌐_sapto.unsri.ac.id-Visit-blue?style=for-the-badge)](https://sapto.unsri.ac.id)

*Built with ❤️ at Universitas Sriwijaya*

</div>
