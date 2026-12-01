<?php

namespace App\Services;

use App\Services\Concerns\ResolvesSaptoScope;
use App\Services\Concerns\ResolvesSaptoTs;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Tabel 6.b) Penelitian DTPS yang Menjadi Rujukan Tema Tesis/Disertasi
 * (LKPS: diisi program Magister/Magister Terapan/Doktor/Doktor Terapan).
 *
 * Sumber:
 * - list_aktivitas_mahasiswa: aktivitas berjenis Tesis/Disertasi, beserta
 *   program studi (id_prodi), semester (id_semester) dan judulnya.
 * - dosen_pembimbing: pembimbing tiap aktivitas + nama mahasiswa.
 * - list_penugasan_dosen: DTPS = dosen yang homebase-nya (a_sp_homebase = 1)
 *   di prodi tesis itu pada tahun ajaran yang sama -- definisi yang sama
 *   dengan Tabel 3.a.1.
 *
 * Satu baris = satu (dosen, mahasiswa, judul). Satu tesis bisa tercatat di
 * beberapa semester (dan kadang dobel di dosen_pembimbing); tahunnya diambil
 * dari semester terakhir di jendela TS-2..TS.
 *
 * "Tema Penelitian sesuai Roadmap" tidak ada di PD UNSRI (roadmap penelitian
 * adalah dokumen prodi), jadi dikosongkan dan tabel ditandai sebagian.
 *
 * Versi sebelum 2026-09-30 membaca kolom id_prodi/nama_semester yang tidak
 * ada di list_bimbing_mahasiswa, sehingga tabel ini selalu "Gagal dimuat".
 */
class SaptoPenelitianRujukanTemaRepository
{
    use ResolvesSaptoScope;
    use ResolvesSaptoTs;

    private const TABLE_CODE = '6.b';

    private const TABLE_NAME = 'Penelitian DTPS yang Menjadi Rujukan Tema Tesis/Disertasi';

    private const COLUMNS = [
        ['key' => 'no', 'label' => 'No', 'align' => 'left'],
        ['key' => 'nama_dosen', 'label' => 'Nama Dosen', 'align' => 'left'],
        ['key' => 'tema_penelitian', 'label' => 'Tema Penelitian sesuai Roadmap', 'align' => 'left'],
        ['key' => 'nama_mahasiswa', 'label' => 'Nama Mahasiswa', 'align' => 'left'],
        ['key' => 'judul_tesis', 'label' => 'Judul Tesis/Disertasi', 'align' => 'left'],
        ['key' => 'tahun', 'label' => 'Tahun (YYYY)', 'align' => 'left'],
    ];

    private const SOURCE = 'list_aktivitas_mahasiswa + dosen_pembimbing + list_penugasan_dosen (sinkronisasi PD UNSRI)';

    public function __construct(
        private readonly SaptoProgramStudiRepository $client,
    ) {}

    public function summary(?int $ts, ?string $fakultasId, ?string $programStudiId): array
    {
        $programStudis = $this->client->programStudis();
        [$programStudi, $fakultas] = $this->validateScope($programStudis, $fakultasId, $programStudiId);

        $ts ??= $this->ts();

        if ($programStudi === null) {
            return $this->envelope($ts, $fakultas, null, [],
                'Tabel 6.b disusun per program studi. Pilih satu program studi pada filter di atas untuk menampilkan daftar penelitian yang menjadi rujukan tema tesis/disertasi.');
        }

        $years = [$ts - 2, $ts - 1, $ts];
        $rows = $this->loadRows($years, (string) $programStudi['id']);

        $numbered = [];
        foreach ($rows as $index => $row) {
            $numbered[] = ['no' => $index + 1] + $row;
        }

        return $this->envelope($ts, $fakultas, $programStudi, $numbered,
            'Kolom "Tema Penelitian sesuai Roadmap" tidak tersedia di PD UNSRI (roadmap penelitian adalah dokumen program studi) dan perlu diisi manual. Baris hanya memuat tesis/disertasi yang dibimbing DTPS, yaitu dosen dengan homebase di program studi ini pada tahun yang sama.');
    }

    /**
     * @param  list<int>  $years
     * @return list<array{nama_dosen: string, tema_penelitian: string, nama_mahasiswa: string, judul_tesis: string, tahun: int}>
     */
    private function loadRows(array $years, string $prodiId): array
    {
        $cacheKey = 'sapto:penelitian-rujukan-tema:v3:'.md5(json_encode([$years, $prodiId]));

        return Cache::remember($cacheKey, $this->cacheTtl(), function () use ($years, $prodiId): array {
            $yearStrings = array_map('strval', $years);
            $yearSet = array_flip($years);

            $raw = DB::table('list_aktivitas_mahasiswa as lam')
                ->join('dosen_pembimbing as dp', 'dp.id_aktivitas', '=', 'lam.id_aktivitas')
                ->select([
                    'dp.id_dosen',
                    'dp.nama_dosen',
                    'dp.id_registrasi_mahasiswa',
                    'dp.nama_mahasiswa',
                    'lam.judul',
                    'lam.id_semester',
                    'lam.nama_jenis_aktivitas',
                ])
                ->where('lam.id_prodi', $prodiId)
                ->whereNotNull('lam.id_semester')
                ->where('lam.id_semester', '<>', '')
                ->where(function ($q) use ($yearStrings): void {
                    foreach ($yearStrings as $idx => $y) {
                        if ($idx === 0) {
                            $q->where('lam.id_semester', 'like', $y.'%');
                        } else {
                            $q->orWhere('lam.id_semester', 'like', $y.'%');
                        }
                    }
                })
                ->where(function ($q): void {
                    $q->where('lam.nama_jenis_aktivitas', 'like', '%tesis%')
                        ->orWhere('lam.nama_jenis_aktivitas', 'like', '%Tesis%')
                        ->orWhere('lam.nama_jenis_aktivitas', 'like', '%TESIS%')
                        ->orWhere('lam.nama_jenis_aktivitas', 'like', '%disertasi%')
                        ->orWhere('lam.nama_jenis_aktivitas', 'like', '%Disertasi%')
                        ->orWhere('lam.nama_jenis_aktivitas', 'like', '%DISERTASI%');
                })
                ->get();

            if ($raw->isEmpty()) {
                return [];
            }

            $dosenIds = [];
            foreach ($raw as $r) {
                $dId = trim((string) ($r->id_dosen ?? ''));
                if ($dId !== '') {
                    $dosenIds[$dId] = true;
                }
            }

            if ($dosenIds === []) {
                return [];
            }

            // Ambil peta homebase dosen pada prodi & tahun ajaran terkait secara terchunk.
            $homebaseByYearDosen = [];
            foreach (array_chunk(array_keys($dosenIds), 1000) as $chunk) {
                $hbRows = DB::table('list_penugasan_dosen')
                    ->select(['id_dosen', 'nama_tahun_ajaran'])
                    ->where('a_sp_homebase', '1')
                    ->where('id_prodi', $prodiId)
                    ->whereIn('id_dosen', $chunk)
                    ->where(function ($q) use ($yearStrings): void {
                        foreach ($yearStrings as $idx => $y) {
                            if ($idx === 0) {
                                $q->where('nama_tahun_ajaran', 'like', $y.'%');
                            } else {
                                $q->orWhere('nama_tahun_ajaran', 'like', $y.'%');
                            }
                        }
                    })
                    ->get();

                foreach ($hbRows as $hb) {
                    $thn = (int) substr(trim((string) ($hb->nama_tahun_ajaran ?? '')), 0, 4);
                    $dId = trim((string) ($hb->id_dosen ?? ''));
                    if ($dId !== '' && isset($yearSet[$thn])) {
                        $homebaseByYearDosen[$thn][$dId] = true;
                    }
                }
            }

            if ($homebaseByYearDosen === []) {
                return [];
            }

            $unik = [];

            foreach ($raw as $row) {
                $jenis = mb_strtolower(trim((string) ($row->nama_jenis_aktivitas ?? '')));
                if (! str_contains($jenis, 'tesis') && ! str_contains($jenis, 'disertasi')) {
                    continue;
                }

                $tahun = (int) substr(trim((string) ($row->id_semester ?? '')), 0, 4);
                $dosenId = trim((string) ($row->id_dosen ?? ''));
                if ($dosenId === '' || ! isset($homebaseByYearDosen[$tahun][$dosenId])) {
                    continue;
                }

                $judul = trim((string) ($row->judul ?? ''));
                $mahasiswa = trim((string) ($row->id_registrasi_mahasiswa ?? ''))
                    ?: mb_strtolower(trim((string) ($row->nama_mahasiswa ?? '')));
                $normalizedJudul = mb_strtolower(preg_replace('/\s+/', ' ', $judul) ?? $judul);
                $kunci = implode('|', [$dosenId, $mahasiswa, $normalizedJudul]);

                if (isset($unik[$kunci]) && $unik[$kunci]['tahun'] >= $tahun) {
                    continue;
                }

                $unik[$kunci] = [
                    'nama_dosen' => trim((string) ($row->nama_dosen ?? '')) ?: '-',
                    'tema_penelitian' => '-',
                    'nama_mahasiswa' => trim((string) ($row->nama_mahasiswa ?? '')) ?: '-',
                    'judul_tesis' => $judul !== '' ? $judul : '-',
                    'tahun' => $tahun,
                ];
            }

            $rows = array_values($unik);
            usort($rows, fn (array $a, array $b): int => [$b['tahun'], $a['nama_dosen'], $a['nama_mahasiswa']] <=> [$a['tahun'], $b['nama_dosen'], $b['nama_mahasiswa']]);

            return $rows;
        });
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function envelope(int $ts, ?array $fakultas, ?array $programStudi, array $rows, string $notice): array
    {
        $dosen = count(array_unique(array_column($rows, 'nama_dosen')));

        return [
            'table_code' => self::TABLE_CODE,
            'table_name' => self::TABLE_NAME,
            'ts' => $ts,
            'available_years' => $this->availableYears(),
            'fakultas' => $fakultas,
            'program_studi' => $programStudi,
            'columns' => $programStudi === null ? [] : self::COLUMNS,
            'rows' => $rows,
            'metrics' => $programStudi === null ? [] : [
                ['label' => 'Tesis/disertasi dibimbing DTPS (TS-2..TS)', 'value' => count($rows)],
                ['label' => 'Tesis/disertasi (TS)', 'value' => count(array_filter($rows, fn (array $r): bool => $r['tahun'] === $ts))],
                ['label' => 'DTPS pembimbing', 'value' => $dosen],
            ],
            'notice' => $notice,
            'source' => ['name' => self::SOURCE, 'partial' => true],
        ];
    }

    /**
     * @return array<int, int>
     */
    private function availableYears(): array
    {
        return Cache::remember('sapto:penelitian-rujukan-tema:years:v3', $this->cacheTtl(), function (): array {
            $semesters = DB::table('list_aktivitas_mahasiswa')
                ->whereNotNull('id_semester')
                ->where('id_semester', '<>', '')
                ->where(function ($q): void {
                    $q->where('nama_jenis_aktivitas', 'like', '%tesis%')
                        ->orWhere('nama_jenis_aktivitas', 'like', '%Tesis%')
                        ->orWhere('nama_jenis_aktivitas', 'like', '%TESIS%')
                        ->orWhere('nama_jenis_aktivitas', 'like', '%disertasi%')
                        ->orWhere('nama_jenis_aktivitas', 'like', '%Disertasi%')
                        ->orWhere('nama_jenis_aktivitas', 'like', '%DISERTASI%');
                })
                ->distinct()
                ->pluck('id_semester');

            $years = [];
            foreach ($semesters as $sem) {
                $jenis = (string) $sem;
                $thn = (int) substr(trim($jenis), 0, 4);
                if ($thn >= 2000 && $thn <= 2100) {
                    $years[$thn] = $thn;
                }
            }

            rsort($years, SORT_NUMERIC);

            return array_values($years);
        });
    }

    private function cacheTtl(): int
    {
        return max(1, (int) config('services.pangkalan_data.cache_ttl', 3600));
    }
}