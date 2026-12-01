<?php

namespace App\Services\Concerns;

use Illuminate\Support\Facades\DB;

/**
 * Profil dosen untuk tabel keluarga 3.a (Dosen Tetap 3.a.1, Dosen Tidak Tetap
 * 3.a.4): pendidikan magister/doktor + bidang keahlian, jabatan akademik, dan
 * sertifikat pendidik/kompetensi.
 *
 * id_dosen (feeder) diperlakukan sama dengan id_sdm (SISTER).
 */
trait ResolvesDosenProfil
{
    /**
     * Pendidikan magister/doktor + bidang keahlian per dosen dari
     * sister_list_pendidikan_formal. Sp-1 disetarakan ke level magister, Sp-2 ke
     * level doktor (konvensi BAN-PT untuk prodi kesehatan/profesi). Bila
     * seorang dosen punya lebih dari satu baris di level yang sama, ambil
     * yang tahun_lulus-nya paling baru.
     *
     * @param  array<int, string>  $dosenIds
     * @return array<string, array{magister: ?string, doktor: ?string, bidang_keahlian: ?string}>
     */
    private function pendidikanByDosen(array $dosenIds): array
    {
        if ($dosenIds === []) {
            return [];
        }

        $magisterJenjang = ['S2', 'S2 Terapan', 'Sp-1'];
        $doktorJenjang = ['S3', 'S3 Terapan', 'Sp-2'];
        $rankOf = fn (string $jenjang): int => match (true) {
            in_array($jenjang, $doktorJenjang, true) => 3,
            in_array($jenjang, $magisterJenjang, true) => 2,
            $jenjang === 'S1' => 1,
            default => 0,
        };

        $byDosen = [];

        foreach (array_chunk($dosenIds, 1000) as $chunk) {
            $rows = DB::table('sister_list_pendidikan_formal')
                ->select('id', 'id_sdm', 'jenjang_pendidikan', 'bidang_studi', 'nama_perguruan_tinggi', 'tahun_lulus')
                ->whereIn('id_sdm', $chunk)
                ->whereIn('jenjang_pendidikan', [...$magisterJenjang, ...$doktorJenjang, 'S1'])
                ->orderByRaw('CAST(tahun_lulus AS UNSIGNED) DESC')
                ->orderBy('id', 'desc')
                ->get();

            foreach ($rows as $row) {
                $dosenId = (string) ($row->id_sdm ?? '');
                if ($dosenId === '') {
                    continue;
                }

                $jenjang = trim((string) ($row->jenjang_pendidikan ?? ''));
                // "*" adalah konvensi untuk bidang studi "tidak diisi".
                $rawBidang = trim((string) ($row->bidang_studi ?? ''));
                $bidangStudi = ($rawBidang !== '' && $rawBidang !== '*')
                    ? $rawBidang
                    : null;
                $perguruanTinggi = trim((string) ($row->nama_perguruan_tinggi ?? ''));
                $label = trim(implode(' - ', array_filter([$bidangStudi, $perguruanTinggi ?: null]))) ?: '-';

                $byDosen[$dosenId] ??= ['magister' => null, 'doktor' => null, 'bidang_keahlian' => null, 'rank' => 0];

                if (in_array($jenjang, $magisterJenjang, true) && $byDosen[$dosenId]['magister'] === null) {
                    $byDosen[$dosenId]['magister'] = $label;
                }

                if (in_array($jenjang, $doktorJenjang, true) && $byDosen[$dosenId]['doktor'] === null) {
                    $byDosen[$dosenId]['doktor'] = $label;
                }

                $rank = $rankOf($jenjang);
                if ($bidangStudi !== null && $rank > $byDosen[$dosenId]['rank']) {
                    $byDosen[$dosenId]['bidang_keahlian'] = $bidangStudi;
                    $byDosen[$dosenId]['rank'] = $rank;
                }
            }
        }

        return $byDosen;
    }

    /**
     * Jabatan akademik terbaru yang berlaku sampai akhir TS.
     * id_dosen sama dengan id_sdm pada data SISTER.
     *
     * @param  array<int, string>  $dosenIds
     * @return array<string, string>
     */
    private function jabatanAkademikByDosen(array $dosenIds, int $ts): array
    {
        if ($dosenIds === []) {
            return [];
        }

        $tanggalAkhirTs = ($ts + 1).'-08-31';
        $academicRanks = ['Tenaga Pengajar', 'Asisten Ahli', 'Lektor', 'Lektor Kepala', 'Profesor', 'Guru Besar'];

        $byDosen = [];

        foreach (array_chunk($dosenIds, 1000) as $chunk) {
            $rows = DB::table('sister_list_jabatan_fungsional')
                ->select('id_sdm', 'jabatan_fungsional', 'tanggal_mulai')
                ->whereIn('id_sdm', $chunk)
                ->whereIn('jabatan_fungsional', $academicRanks)
                ->whereNotNull('tanggal_mulai')
                ->where('tanggal_mulai', '<=', $tanggalAkhirTs)
                ->orderBy('tanggal_mulai', 'desc')
                ->get();

            foreach ($rows as $row) {
                $dosenId = (string) $row->id_sdm;
                if ($dosenId === '' || isset($byDosen[$dosenId])) {
                    continue;
                }

                $jabatan = trim((string) $row->jabatan_fungsional);
                $byDosen[$dosenId] = in_array($jabatan, ['Profesor', 'Guru Besar'], true)
                    ? 'Guru Besar'
                    : $jabatan;
            }
        }

        return $byDosen;
    }

    /**
     * Sertifikat pendidik dari `sister_list_sertifikasi_dosen` dan
     * sertifikat kompetensi/profesi dari `sister_list_sertifikasi_profesi`.
     * `jenis_sertifikasi` diisikan apa adanya tanpa difilter.
     *
     * @param  array<int, string>  $dosenIds
     * @return array<string, array{pendidik: ?string, kompetensi: ?string}>
     */
    private function sertifikatByDosen(array $dosenIds): array
    {
        if ($dosenIds === []) {
            return [];
        }

        $byDosen = [];

        // 1. Sertifikat pendidik dari sister_list_sertifikasi_dosen
        foreach (array_chunk($dosenIds, 1000) as $chunk) {
            $dosenRows = DB::table('sister_list_sertifikasi_dosen')
                ->select('id', 'id_sdm', 'jenis_sertifikasi', 'tahun_sertifikasi')
                ->whereIn('id_sdm', $chunk)
                ->orderByRaw('CAST(tahun_sertifikasi AS UNSIGNED) DESC')
                ->orderBy('id', 'desc')
                ->get();

            foreach ($dosenRows as $row) {
                $dosenId = (string) ($row->id_sdm ?? '');
                if ($dosenId === '') {
                    continue;
                }

                $byDosen[$dosenId] ??= ['pendidik' => null, 'kompetensi' => null];
                if ($byDosen[$dosenId]['pendidik'] !== null) {
                    continue;
                }

                $jenis = trim((string) ($row->jenis_sertifikasi ?? ''));
                if ($jenis === '') {
                    continue;
                }

                $tahun = trim((string) ($row->tahun_sertifikasi ?? ''));
                $byDosen[$dosenId]['pendidik'] = $tahun !== '' ? "{$jenis} ({$tahun})" : $jenis;
            }
        }

        // 2. Sertifikat kompetensi / profesi dari sister_list_sertifikasi_profesi
        foreach (array_chunk($dosenIds, 1000) as $chunk) {
            $profesiRows = DB::table('sister_list_sertifikasi_profesi')
                ->select('id', 'id_sdm', 'jenis_sertifikasi', 'tahun_sertifikasi')
                ->whereIn('id_sdm', $chunk)
                ->orderByRaw('CAST(tahun_sertifikasi AS UNSIGNED) DESC')
                ->orderBy('id', 'desc')
                ->get();

            foreach ($profesiRows as $row) {
                $dosenId = (string) ($row->id_sdm ?? '');
                if ($dosenId === '') {
                    continue;
                }

                $byDosen[$dosenId] ??= ['pendidik' => null, 'kompetensi' => null];
                if ($byDosen[$dosenId]['kompetensi'] !== null) {
                    continue;
                }

                $jenis = trim((string) ($row->jenis_sertifikasi ?? ''));
                if ($jenis === '') {
                    continue;
                }

                $tahun = trim((string) ($row->tahun_sertifikasi ?? ''));
                $byDosen[$dosenId]['kompetensi'] = $tahun !== '' ? "{$jenis} ({$tahun})" : $jenis;
            }
        }

        return $byDosen;
    }

    /**
     * NIDN; bila kosong, NUPTK (dosen baru yang hanya punya NUPTK).
     */
    private function nidnAtauNuptk(mixed $nidn, mixed $nuptk): string
    {
        $nidn = trim((string) ($nidn ?? ''));

        return $nidn !== '' ? $nidn : trim((string) ($nuptk ?? ''));
    }
}