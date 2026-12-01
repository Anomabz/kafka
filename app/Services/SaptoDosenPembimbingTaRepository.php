<?php

namespace App\Services;

use App\Services\Concerns\ResolvesSaptoTs;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Repository SAPTO Tabel 3.a.2
 *
 * Dosen Pembimbing Utama Tugas Akhir
 *
 * ATURAN BISNIS:
 *
 * 1. Tahun data diambil dari 4 digit pertama id_semester:
 *      20251 -> 2025
 *      20252 -> 2025
 *
 * 2. Homebase dosen ditentukan berdasarkan:
 *      list_penugasan_dosen
 *      a_sp_homebase = '1'
 *      tahun = 4 digit pertama nama_tahun_ajaran
 *
 * 3. Homebase bersifat YEAR-SPECIFIC.
 *    Jika dosen:
 *      2024 -> homebase Prodi A
 *      2025 -> homebase Prodi B
 *    maka bimbingan tahun 2024 dibandingkan dengan Prodi A,
 *    sedangkan bimbingan tahun 2025 dibandingkan dengan Prodi B.
 *
 * 4. Filter Fakultas/Prodi menentukan DOSEN YANG BOLEH MUNCUL
 *    (keputusan pengguna, sama dengan EWMP 3.a.3):
 *      - dosen homebase di scope pada tahun itu (kolom DTPS ✓), DAN
 *      - semua dosen lain yang MEMBIMBING mahasiswa prodi di scope pada
 *        tahun itu -- dosen tetap PS lain maupun tidak tetap / tanpa
 *        homebase (kolom DTPS kosong). DTPS diurutkan lebih dulu.
 *
 * 5. Klasifikasi mahasiswa (isPsDiakreditasi):
 *      - satu prodi dipilih: mahasiswa prodi itu -> PS yang
 *        Diakreditasi, prodi lain -> PS Lain di PT;
 *      - fakultas/universitas: mahasiswa prodi homebase dosen -> PS
 *        yang Diakreditasi, lainnya -> PS Lain di PT.
 *
 * 6. Tidak menggunakan pembimbing_ke = 1 agar pembimbing ke-2
 *    juga dapat muncul jika dosen tersebut merupakan homebase
 *    pada Prodi yang sedang dipilih.
 *
 * 7. Tidak menggunakan "dominant prodi".
 */
class SaptoDosenPembimbingTaRepository
{
    use ResolvesSaptoTs;

    public function __construct(
        private readonly SaptoProgramStudiRepository $client,
    ) {}

    /**
     * ============================================================
     * SUMMARY
     * ============================================================
     */
    public function summary(
        ?int $ts,
        ?string $fakultasId,
        ?string $programStudiId
    ): array {
        $ts ??= $this->ts();

        $years = $this->years($ts);

        $programStudis = $this->client->programStudis();

        [$programStudi, $fakultas] = $this->resolveScopeEntities(
            $programStudis,
            $fakultasId,
            $programStudiId
        );

        /**
         * Scope PS yang dipilih.
         *
         * null:
         *   tingkat universitas
         *
         * array:
         *   prodi tertentu
         *   atau seluruh prodi dalam fakultas
         */
        $scopeProdiIds = $this->scopeProdiIds(
            $fakultasId,
            $programStudiId,
            $programStudis
        );

        $aggregate = $this->summaryAggregate(
            $years,
            $scopeProdiIds
        );

        $rows = collect($aggregate)
            ->map(function (array $row): array {
                $psDiakreditasi = [
                    'ts_2' => (int) $row['match_ts_2'],
                    'ts_1' => (int) $row['match_ts_1'],
                    'ts'   => (int) $row['match_ts'],
                ];

                $psLainPt = [
                    'ts_2' => (int) $row['other_ts_2'],
                    'ts_1' => (int) $row['other_ts_1'],
                    'ts'   => (int) $row['other_ts'],
                ];

                /**
                 * Rata-rata masing-masing kelompok.
                 */
                $psDiakreditasi['rata_rata'] =
                    $this->average($psDiakreditasi);

                $psLainPt['rata_rata'] =
                    $this->average($psLainPt);

                /**
                 * Sesuai struktur Tabel 3.a.2:
                 *
                 * rata-rata semua PS =
                 * (rata-rata PS yang Diakreditasi
                 *  + rata-rata PS lain di PT) / 2
                 */
                $rataRataSemuaPs = round(
                    (
                        $psDiakreditasi['rata_rata']
                        + $psLainPt['rata_rata']
                    ) / 2,
                    2
                );

                $nidn = $row['nidn'] !== null ? trim((string) $row['nidn']) : '';
                $nuptk = $row['nuptk'] !== null ? trim((string) $row['nuptk']) : '';

                return [
                    'dosen_id' => (string) $row['dosen_id'],

                    'nama_dosen' => (string) $row['nama_dosen'],

                    // ✓ = dosen homebase di scope (DTPS); kosong = dosen
                    // PS lain / tidak tetap yang membimbing mahasiswa PS.
                    'dtps' => ! empty($row['dtps']) ? '✓' : '',

                    'nidn' => $nidn !== '' ? $nidn : null,

                    'nidk' => null,

                    'nip' => null,

                    'identifier' => $nidn !== ''
                        ? $nidn
                        : ($nuptk !== '' ? $nuptk : null),

                    'ps_diakreditasi' => $psDiakreditasi,

                    'ps_lain_pt' => $psLainPt,

                    'rata_rata_semua_ps' => $rataRataSemuaPs,
                ];
            })
            // DTPS dulu, lalu dosen lain yang membimbing; urut nama.
            ->sortBy([
                fn (array $a, array $b): int => ($a['dtps'] === '✓' ? 0 : 1) <=> ($b['dtps'] === '✓' ? 0 : 1),
                fn (array $a, array $b): int => strcmp($a['nama_dosen'], $b['nama_dosen']),
            ])
            ->values()
            ->map(function (array $row, int $index): array {
                $row['no'] = $index + 1;

                return $row;
            })
            ->values();

        return [
            'table_code' => '3.a.2',

            'table_name' => 'Dosen Pembimbing Utama Tugas Akhir',

            'ts' => $ts,

            'year_columns' => $years,

            'available_years' => $this->availableYears(),

            'fakultas' => $fakultas,

            'program_studi' => $programStudi,

            'rows' => $rows,

            'totals' => $this->totals(
                $rows->all()
            ),

            'source' => $this->sourcePayload(),
        ];
    }

    /**
     * ============================================================
     * DETAIL
     * ============================================================
     */
    public function detail(
        ?int $ts,
        ?string $fakultasId,
        ?string $programStudiId,
        string $dosenId,
        string $scope,
        string $yearKey
    ): array {
        $ts ??= $this->ts();

        $years = $this->years($ts);

        $programStudis = $this->client->programStudis();

        $this->resolveScopeEntities(
            $programStudis,
            $fakultasId,
            $programStudiId
        );

        if (! array_key_exists($yearKey, $years)) {
            throw new HttpException(
                400,
                'Tahun tidak valid.'
            );
        }

        $programIndex = $programStudis->keyBy('id');

        $scopeProdiIds = $this->scopeProdiIds(
            $fakultasId,
            $programStudiId,
            $programStudis
        );

        $year = $years[$yearKey];

        /**
         * ========================================================
         * HOMEBASE DOSEN PADA TAHUN DETAIL
         * ========================================================
         * Menggunakan keseluruhan tahun ($years) agar berbagi
         * cache yang sama dengan summaryAggregate().
         */
        $homebaseMap = $this->homebaseMap(
            array_values($years)
        );

        $dosenHomebase = $homebaseMap[$dosenId][$year] ?? [];

        $rows = $this->detailRows(
            $dosenId,
            $year
        );

        /**
         * Aturan sama dengan summary: dosen boleh tampil bila lingkup
         * universitas, homebase di scope, ATAU membimbing mahasiswa
         * prodi di scope pada tahun itu (dosen tanpa homebase /
         * tidak tetap juga boleh).
         */
        $homebaseInScope = $dosenHomebase !== [] && (
            $scopeProdiIds === null
            || array_intersect($dosenHomebase, $scopeProdiIds) !== []
        );

        $membimbingDiScope = $scopeProdiIds !== null && collect($rows)->contains(
            fn (object $row): bool => in_array((string) $row->id_prodi, $scopeProdiIds, true)
        );

        if ($scopeProdiIds !== null && ! $homebaseInScope && ! $membimbingDiScope) {
            /**
             * Dosen tidak terkait scope yang dipilih.
             */
            $items = collect();
        } else {
            /**
             * Satu mahasiswa dapat mempunyai beberapa record
             * bimbingan pada tahun yang sama.
             *
             * Kita kelompokkan berdasarkan mahasiswa.
             */
            $items = collect($rows)
                ->groupBy(
                    fn (object $row): string =>
                        (string) (
                            $row->id_registrasi_mahasiswa
                            ?: $row->id_bimbing_mahasiswa
                        )
                )
                ->map(
                    function (
                        Collection $studentRows
                    ) use (
                        $dosenHomebase,
                        $scopeProdiIds
                    ): array {
                        /**
                         * Klasifikasi sama dengan summary
                         * (isPsDiakreditasi): prodi terpilih bila
                         * satu prodi, homebase dosen bila
                         * fakultas/universitas.
                         */
                        $cocok = fn (object $row): bool =>
                            $this->isPsDiakreditasi(
                                (string) $row->id_prodi,
                                $dosenHomebase,
                                $scopeProdiIds
                            );

                        $inScope = $studentRows->contains($cocok);

                        /**
                         * Utamakan baris yang masuk PS yang
                         * Diakreditasi jika ada.
                         */
                        $representative =
                            $studentRows->first($cocok)
                            ?? $studentRows->first();

                        return [
                            'in_scope' => $inScope,
                            'row' => $representative,
                        ];
                    }
                )
                ->filter(
                    fn (array $entry): bool =>
                        $scope === 'ps_diakreditasi'
                            ? $entry['in_scope']
                            : ! $entry['in_scope']
                )
                ->map(
                    function (
                        array $entry
                    ) use (
                        $programIndex,
                        $year
                    ): array {
                        $row = $entry['row'];

                        $program = $programIndex->get(
                            (string) $row->id_prodi
                        );

                        return [
                            'mahasiswa_id' =>
                                (string) (
                                    $row->id_registrasi_mahasiswa
                                    ?: $row->id_bimbing_mahasiswa
                                ),

                            'nim' =>
                                (string) $row->nim,

                            'nama_mahasiswa' =>
                                (string) $row->nama_mahasiswa,

                            'fakultas_id' =>
                                (string) data_get(
                                    $program,
                                    'fakultas_id',
                                    ''
                                ),

                            'fakultas' =>
                                (string) data_get(
                                    $program,
                                    'fakultas',
                                    'Belum Dipetakan'
                                ),

                            'program_studi_id' =>
                                (string) $row->id_prodi,

                            'program_studi' =>
                                (string) data_get(
                                    $program,
                                    'label',
                                    ''
                                ),

                            'judul_tugas_akhir' =>
                                (string) $row->judul,

                            'jenis_tugas_akhir' =>
                                (string) $row->jenis_aktivitas,

                            'tahun' => $year,

                            'status' =>
                                (string) $row->status_sync,

                            'pembimbing_ke' =>
                                (string) $row->pembimbing_ke,

                            'sumber_data' =>
                                'Pangkalan Data UNSRI (sinkronisasi lokal)',
                        ];
                    }
                )
                ->sortBy('nama_mahasiswa')
                ->values();
        }

        $namaDosen = (string) (
            DB::table('dosen_pembimbing')
                ->where('id_dosen', $dosenId)
                ->value('nama_dosen')
            ?? ''
        );

        return [
            'dosen_id' => $dosenId,

            'nama_dosen' =>
                $namaDosen !== ''
                    ? $namaDosen
                    : null,

            'scope' => $scope,

            'year_key' => $yearKey,

            'year' => $year,

            'items' => $items->values(),

            'source' => $this->sourcePayload(),
        ];
    }

    /**
     * ============================================================
     * VALIDASI ENTITAS SCOPE
     * ============================================================
     *
     * @return array{0: ?array, 1: ?array}
     */
    private function resolveScopeEntities(
        Collection $programStudis,
        ?string $fakultasId,
        ?string $programStudiId
    ): array {
        $programStudi = $programStudiId === null
            ? null
            : $this->programStudiById($programStudiId, $programStudis);

        $fakultas = $fakultasId === null
            ? null
            : $this->fakultasById($fakultasId, $programStudis);

        if ($programStudiId !== null && $programStudi === null) {
            throw new HttpException(
                400,
                'Program studi tidak ditemukan.'
            );
        }

        if ($fakultasId !== null && $fakultas === null) {
            throw new HttpException(
                400,
                'Fakultas tidak ditemukan.'
            );
        }

        if (
            $programStudi !== null
            && $fakultasId !== null
            && (string) $programStudi['fakultas_id'] !== $fakultasId
        ) {
            throw new HttpException(
                400,
                'Program studi tidak berada dalam fakultas yang dipilih.'
            );
        }

        return [$programStudi, $fakultas];
    }

    /**
     * ============================================================
     * SCOPE PRODI
     * ============================================================
     *
     * Jika prodi dipilih:
     *   hanya prodi tersebut.
     *
     * Jika fakultas dipilih:
     *   seluruh prodi dalam fakultas tersebut.
     *
     * Jika tidak ada:
     *   null = seluruh universitas.
     */
    private function scopeProdiIds(
        ?string $fakultasId,
        ?string $programStudiId,
        Collection $programStudis
    ): ?array {
        if ($programStudiId !== null) {
            return [
                (string) $programStudiId
            ];
        }

        if ($fakultasId !== null) {
            return $programStudis
                ->where(
                    'fakultas_id',
                    $fakultasId
                )
                ->pluck('id')
                ->map(
                    fn ($id): string => (string) $id
                )
                ->values()
                ->all();
        }

        return null;
    }

    /**
     * ============================================================
     * SUMMARY AGGREGATE
     * ============================================================
     *
     * Logika:
     *
     * 1. Ambil homebase dosen per tahun (di-cache tingkat universitas).
     * 2. Ambil seluruh data bimbingan (di-cache tingkat universitas).
     * 3. Untuk setiap dosen+tahun:
     *      - cek apakah homebase masuk scope atau membimbing di scope.
     *      - jika tidak -> jangan dihitung.
     * 4. Jika mahasiswa prodi = homebase (atau prodi terpilih):
     *      PS yang Diakreditasi
     *    Jika berbeda:
     *      PS Lain di PT
     */
    private function summaryAggregate(
        array $years,
        ?array $scopeProdiIds
    ): array {
        if ($scopeProdiIds === []) {
            return [];
        }

        $cacheKey =
            'sapto:dosen-pembimbing-ta:summary:v9:'
            . md5(
                json_encode(
                    [
                        $years,
                        $scopeProdiIds,
                    ]
                )
            );

        return Cache::remember(
            $cacheKey,
            $this->cacheTtl(),
            function () use (
                $years,
                $scopeProdiIds
            ): array {
                /**
                 * Homebase dosen per tahun (ter-cache per $years).
                 */
                $homebaseMap =
                    $this->homebaseMap(
                        array_values($years)
                    );

                /**
                 * Bimbingan per dosen/tahun/prodi (ter-cache per $years).
                 */
                $bimbingan =
                    $this->bimbinganAggregate(
                        $years
                    );

                /**
                 * Dosen+tahun yang MEMBIMBING mahasiswa prodi di scope
                 * (keputusan pengguna: seperti EWMP, semua dosen yang
                 * membimbing mahasiswa PS ikut tampil, bukan hanya
                 * dosen homebase).
                 */
                $membimbingDiScope = [];

                if ($scopeProdiIds !== null) {
                    $scopeFlip = array_flip($scopeProdiIds);
                    foreach ($bimbingan as $row) {
                        if (isset($scopeFlip[(string) $row['id_prodi']])) {
                            $membimbingDiScope[(string) $row['dosen_id']][(int) $row['tahun']] = true;
                        }
                    }
                }

                $result = [];

                foreach ($bimbingan as $row) {
                    $dosenId =
                        (string) $row['dosen_id'];

                    $year =
                        (int) $row['tahun'];

                    $studentProdi =
                        (string) $row['id_prodi'];

                    $homebases =
                        $homebaseMap[$dosenId][$year]
                        ?? [];

                    $homebaseInScope = $homebases !== [] && (
                        $scopeProdiIds === null
                        || array_intersect($homebases, $scopeProdiIds) !== []
                    );

                    /**
                     * ==================================================
                     * FILTER DOSEN
                     * ==================================================
                     * Dosen+tahun dihitung bila:
                     *  - lingkup universitas (semua dosen), ATAU
                     *  - homebase di scope, ATAU
                     *  - membimbing mahasiswa prodi di scope pada tahun
                     *    itu (dosen tetap PS lain maupun tidak tetap).
                     */
                    if (
                        $scopeProdiIds !== null
                        && ! $homebaseInScope
                        && ! isset($membimbingDiScope[$dosenId][$year])
                    ) {
                        continue;
                    }

                    $isMatch = $this->isPsDiakreditasi(
                        $studentProdi,
                        $homebases,
                        $scopeProdiIds
                    );

                    if (! isset($result[$dosenId])) {
                        $result[$dosenId] = [
                            'dosen_id' =>
                                $dosenId,

                            'nama_dosen' =>
                                $row['nama_dosen'],

                            'nidn' =>
                                $row['nidn'],

                            'nuptk' =>
                                $row['nuptk'],

                            'dtps' => false,

                            'total_ts_2' => 0,
                            'total_ts_1' => 0,
                            'total_ts' => 0,

                            'match_ts_2' => 0,
                            'match_ts_1' => 0,
                            'match_ts' => 0,

                            'other_ts_2' => 0,
                            'other_ts_1' => 0,
                            'other_ts' => 0,
                        ];
                    }

                    if ($homebaseInScope) {
                        $result[$dosenId]['dtps'] = true;
                    }

                    $count =
                        (int) $row['jumlah_mahasiswa'];

                    if ($year === $years['ts_2']) {
                        $result[$dosenId]['total_ts_2']
                            += $count;

                        if ($isMatch) {
                            $result[$dosenId]['match_ts_2']
                                += $count;
                        } else {
                            $result[$dosenId]['other_ts_2']
                                += $count;
                        }
                    }

                    if ($year === $years['ts_1']) {
                        $result[$dosenId]['total_ts_1']
                            += $count;

                        if ($isMatch) {
                            $result[$dosenId]['match_ts_1']
                                += $count;
                        } else {
                            $result[$dosenId]['other_ts_1']
                                += $count;
                        }
                    }

                    if ($year === $years['ts']) {
                        $result[$dosenId]['total_ts']
                            += $count;

                        if ($isMatch) {
                            $result[$dosenId]['match_ts']
                                += $count;
                        } else {
                            $result[$dosenId]['other_ts']
                                += $count;
                        }
                    }
                }

                /**
                 * Jangan tampilkan dosen yang setelah filtering
                 * ternyata tidak memiliki mahasiswa pada 3 tahun.
                 */
                return array_values(
                    array_filter(
                        $result,
                        fn (array $row): bool =>
                            (
                                $row['match_ts_2']
                                + $row['match_ts_1']
                                + $row['match_ts']
                                + $row['other_ts_2']
                                + $row['other_ts_1']
                                + $row['other_ts']
                            ) > 0
                    )
                );
            }
        );
    }

    /**
     * ============================================================
     * KLASIFIKASI PS YANG DIAKREDITASI
     * ============================================================
     *
     * Satu prodi dipilih:
     *   mahasiswa prodi itu = PS yang Diakreditasi, prodi lain =
     *   PS Lain di PT (sama dengan EWMP 3.a.3). Berlaku untuk semua
     *   dosen, homebase maupun bukan.
     *
     * Fakultas / universitas:
     *   mahasiswa dari prodi homebase dosen pada tahun itu = PS yang
     *   Diakreditasi (aturan lama); dosen tanpa homebase -> semua
     *   bimbingannya PS Lain di PT.
     *
     * @param  array<int, string>  $homebases
     * @param  array<int, string>|null  $scopeProdiIds
     */
    private function isPsDiakreditasi(
        string $studentProdi,
        array $homebases,
        ?array $scopeProdiIds
    ): bool {
        if ($scopeProdiIds !== null && count($scopeProdiIds) === 1) {
            return $studentProdi === (string) $scopeProdiIds[0];
        }

        return in_array($studentProdi, $homebases, true);
    }

    /**
     * ============================================================
     * BIMBINGAN AGGREGATE
     * ============================================================
     *
     * Di-cache di tingkat universitas berdasarkan $years agar
     * pemanasan 97 prodi (sapto:warm --prodi) tidak mengeksekusi
     * ulang JOIN 480rb baris berkali-kali.
     */
    private function bimbinganAggregate(
    array $years
): array {
    $ts2 = (string) $years['ts_2'];
    $ts1 = (string) $years['ts_1'];
    $ts0 = (string) $years['ts'];
    $minSem = $ts2;
    $maxSem = (string) ((int) $ts0 + 1);
    $allowedYears = array_flip([(int) $ts2, (int) $ts1, (int) $ts0]);

    $cacheKey = 'sapto:dosen-pembimbing-ta:bimbingan-raw:v4:' . md5(json_encode([$ts2, $ts1, $ts0]));

    return Cache::remember(
        $cacheKey,
        $this->cacheTtl(),
        function () use ($minSem, $maxSem, $allowedYears): array {
            $rows = DB::table('list_aktivitas_mahasiswa as lam')
                ->join('dosen_pembimbing as dp', 'dp.id_aktivitas', '=', 'lam.id_aktivitas')
                ->selectRaw("
                    dp.id_dosen as dosen_id,
                    MAX(dp.nama_dosen) as nama_dosen,
                    MAX(dp.nidn) as nidn,
                    MAX(dp.nuptk) as nuptk,
                    SUBSTR(lam.id_semester, 1, 4) as tahun,
                    lam.id_prodi as id_prodi,
                    COUNT(DISTINCT dp.id_registrasi_mahasiswa) as jumlah_mahasiswa
                ")
                ->whereNotNull('lam.id_semester')
                ->where('lam.id_semester', '>=', $minSem)
                ->where('lam.id_semester', '<', $maxSem)
                ->whereNotNull('dp.id_dosen')
                ->where('dp.id_dosen', '<>', '')
                ->whereNotNull('lam.id_prodi')
                ->where('lam.id_prodi', '<>', '')
                ->where(function ($q): void {
                    $q->where('dp.jenis_aktivitas', 'like', '%tugas akhir%')
                        ->orWhere('dp.jenis_aktivitas', 'like', '%Tugas Akhir%')
                        ->orWhere('dp.jenis_aktivitas', 'like', '%skripsi%')
                        ->orWhere('dp.jenis_aktivitas', 'like', '%Skripsi%')
                        ->orWhere('dp.jenis_aktivitas', 'like', '%tesis%')
                        ->orWhere('dp.jenis_aktivitas', 'like', '%Tesis%')
                        ->orWhere('dp.jenis_aktivitas', 'like', '%disertasi%')
                        ->orWhere('dp.jenis_aktivitas', 'like', '%Disertasi%')
                        ->orWhere('dp.jenis_aktivitas', 'like', '%laporan akhir studi%')
                        ->orWhere('dp.jenis_aktivitas', 'like', '%Laporan Akhir Studi%');
                })
                ->where(function ($q): void {
                    $q->whereNull('lam.judul')
                        ->orWhere(function ($sub): void {
                            $sub->where('lam.judul', 'not like', 'kerja prakt%')
                                ->where('lam.judul', 'not like', 'Kerja Prakt%')
                                ->whereRaw("LOWER(TRIM(lam.judul)) <> 'pkl'");
                        });
                })
                ->groupByRaw("dp.id_dosen, SUBSTR(lam.id_semester, 1, 4), lam.id_prodi")
                ->get();

            $result = [];
            foreach ($rows as $row) {
                $year = (int) ($row->tahun ?? 0);
                if (! isset($allowedYears[$year])) {
                    continue;
                }

                $result[] = [
                    'dosen_id' => (string) $row->dosen_id,
                    'nama_dosen' => (string) ($row->nama_dosen ?? ''),
                    'nidn' => $row->nidn,
                    'nuptk' => $row->nuptk,
                    'tahun' => $year,
                    'id_prodi' => (string) $row->id_prodi,
                    'jumlah_mahasiswa' => (int) ($row->jumlah_mahasiswa ?? 0),
                ];
            }

            return $result;
        }
    );
}

    /**
     * ============================================================
     * HOMEBASE MAP
     * ============================================================
     *
     * Struktur:
     *
     * [
     *     dosen_id => [
     *         2024 => ['prodi-a'],
     *         2025 => ['prodi-b'],
     *     ]
     * ]
     */
    private function homebaseMap(
        array $years
    ): array {
        $yearInts = array_values(
            array_unique(
                array_map(
                    fn ($year): int => (int) $year,
                    $years
                )
            )
        );
        sort($yearInts);

        if ($yearInts === []) {
            return [];
        }

        $yearStrings = array_map('strval', $yearInts);
        $yearSet = array_flip($yearInts);
        $cacheKey = 'sapto:dosen-pembimbing-ta:homebase-map:v3:'.md5(json_encode($yearStrings));

        return Cache::remember(
            $cacheKey,
            $this->cacheTtl(),
            function () use ($yearStrings, $yearSet): array {
                $rows = DB::table('list_penugasan_dosen')
                    ->select(['id_dosen', 'id_prodi', 'nama_tahun_ajaran'])
                    ->where('a_sp_homebase', '1')
                    ->whereNotNull('id_dosen')
                    ->where('id_dosen', '<>', '')
                    ->whereNotNull('id_prodi')
                    ->where('id_prodi', '<>', '')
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

                $map = [];

                foreach ($rows as $row) {
                    $year = (int) substr(trim((string) ($row->nama_tahun_ajaran ?? '')), 0, 4);
                    if (! isset($yearSet[$year])) {
                        continue;
                    }

                    $dosenId = trim((string) ($row->id_dosen ?? ''));
                    $prodiId = trim((string) ($row->id_prodi ?? ''));
                    if ($dosenId === '' || $prodiId === '') {
                        continue;
                    }

                    $map[$dosenId][$year] ??= [];

                    if (! in_array($prodiId, $map[$dosenId][$year], true)) {
                        $map[$dosenId][$year][] = $prodiId;
                    }
                }

                return $map;
            }
        );
    }

    /**
     * ============================================================
     * DETAIL ROWS
     * ============================================================
     */
    private function detailRows(
        string $dosenId,
        int $year
    ): array {
        $yearStr = (string) $year;

        $rows = DB::table('dosen_pembimbing as dp')
            ->join('list_aktivitas_mahasiswa as lam', 'lam.id_aktivitas', '=', 'dp.id_aktivitas')
            ->select([
                'dp.id_registrasi_mahasiswa',
                'dp.id_bimbing_mahasiswa',
                'dp.nim',
                'dp.nama_mahasiswa',
                'dp.jenis_aktivitas',
                'dp.pembimbing_ke',
                'lam.id_prodi',
                'lam.id_semester',
                'lam.judul',
                'lam.status_sync',
            ])
            ->where('dp.id_dosen', $dosenId)
            ->where('lam.id_semester', 'like', $yearStr.'%')
            ->get();

        $result = [];
        $seen = [];

        foreach ($rows as $row) {
            if (! $this->isThesisRecord((string) ($row->jenis_aktivitas ?? ''), (string) ($row->judul ?? ''))) {
                continue;
            }

            $rowYear = (int) substr(trim((string) ($row->id_semester ?? '')), 0, 4);
            if ($rowYear !== $year) {
                continue;
            }

            $dedupKey = implode('|', [
                (string) ($row->id_registrasi_mahasiswa ?? ''),
                (string) ($row->id_bimbing_mahasiswa ?? ''),
                (string) ($row->nim ?? ''),
                (string) ($row->nama_mahasiswa ?? ''),
                (string) ($row->jenis_aktivitas ?? ''),
                (string) ($row->pembimbing_ke ?? ''),
                (string) ($row->id_prodi ?? ''),
                (string) ($row->judul ?? ''),
                (string) ($row->status_sync ?? ''),
            ]);
            if (isset($seen[$dedupKey])) {
                continue;
            }
            $seen[$dedupKey] = true;

            $result[] = $row;
        }

        return $result;
    }

    /**
     * ============================================================
     * AVAILABLE YEARS
     * ============================================================
     */
    public function availableYears(): array
    {
        return Cache::remember(
            'sapto:dosen-pembimbing-ta:years:v3',
            $this->cacheTtl(),
            function (): array {
                $rows = DB::table('list_aktivitas_mahasiswa as lam')
                    ->join('dosen_pembimbing as dp', 'dp.id_aktivitas', '=', 'lam.id_aktivitas')
                    ->select(['lam.id_semester', 'dp.jenis_aktivitas', 'lam.judul'])
                    ->whereNotNull('lam.id_semester')
                    ->where('lam.id_semester', '<>', '')
                    ->distinct()
                    ->get();

                $years = [];
                foreach ($rows as $row) {
                    if (! $this->isThesisRecord((string) ($row->jenis_aktivitas ?? ''), (string) ($row->judul ?? ''))) {
                        continue;
                    }

                    $thn = (int) substr(trim((string) ($row->id_semester ?? '')), 0, 4);
                    if ($thn >= 2000 && $thn <= 2100) {
                        $years[$thn] = $thn;
                    }
                }

                rsort($years, SORT_NUMERIC);

                return array_values($years);
            }
        );
    }

    /**
     * ============================================================
     * FILTER TUGAS AKHIR
     * ============================================================
     */
    private function isThesisRecord(string $jenisAktivitas, string $judul): bool
    {
        $jenis = mb_strtolower(trim($jenisAktivitas));
        $matchesJenis = str_contains($jenis, 'tugas akhir')
            || str_contains($jenis, 'skripsi')
            || str_contains($jenis, 'tesis')
            || str_contains($jenis, 'disertasi')
            || str_contains($jenis, 'laporan akhir studi');

        if (! $matchesJenis) {
            return false;
        }

        $judulNorm = mb_strtolower(trim(preg_replace('/\s+/', ' ', $judul) ?? $judul));
        if ($judulNorm === 'pkl' || str_starts_with($judulNorm, 'kerja prakt')) {
            return false;
        }

        return true;
    }

    /**
     * ============================================================
     * CACHE TTL
     * ============================================================
     */
    private function cacheTtl(): int
    {
        return max(
            1,
            (int) config(
                'services.pangkalan_data.cache_ttl',
                3600
            )
        );
    }

    /**
     * ============================================================
     * PROGRAM STUDI
     * ============================================================
     */
    private function programStudiById(
        string $id,
        ?Collection $programStudis = null
    ): ?array {
        return ($programStudis ?? $this->client->programStudis())
            ->first(
                fn (array $programStudi): bool =>
                    (string) $programStudi['id'] === $id
            );
    }

    /**
     * ============================================================
     * FAKULTAS
     * ============================================================
     */
    private function fakultasById(
        string $id,
        ?Collection $programStudis = null
    ): ?array {
        $programStudi =
            ($programStudis ?? $this->client->programStudis())
                ->first(
                    fn (array $item): bool =>
                        (string) (
                            $item['fakultas_id'] ?? ''
                        ) === $id
                );

        if ($programStudi === null) {
            return null;
        }

        return [
            'id' =>
                $programStudi['fakultas_id'],

            'nama' =>
                $programStudi['fakultas'],

            'label' =>
                $programStudi['fakultas'],
        ];
    }

    /**
     * ============================================================
     * SOURCE
     * ============================================================
     */
    private function sourcePayload(): array
    {
        return [
            'name' =>
                'Pangkalan Data UNSRI (sinkronisasi lokal)',

            'partial' => false,
        ];
    }

    /**
     * ============================================================
     * YEARS
     * ============================================================
     */
    private function years(int $ts): array
    {
        return [
            'ts_2' => $ts - 2,

            'ts_1' => $ts - 1,

            'ts' => $ts,
        ];
    }

    /**
     * ============================================================
     * BLANK COUNTS
     * ============================================================
     */
    private function blankYearCounts(): array
    {
        return [
            'ts_2' => 0,

            'ts_1' => 0,

            'ts' => 0,
        ];
    }

    /**
     * ============================================================
     * AVERAGE
     * ============================================================
     */
    private function average(
        array $counts
    ): float {
        return round(
            (
                $counts['ts_2']
                + $counts['ts_1']
                + $counts['ts']
            ) / 3,
            2
        );
    }

    /**
     * ============================================================
     * TOTALS
     * ============================================================
     */
    private function totals(
        array $rows
    ): array {
        $totals = [
            'ps_diakreditasi' =>
                $this->blankYearCounts(),

            'ps_lain_pt' =>
                $this->blankYearCounts(),
        ];

        foreach ($rows as $row) {
            foreach (
                [
                    'ts_2',
                    'ts_1',
                    'ts'
                ] as $yearKey
            ) {
                $totals[
                    'ps_diakreditasi'
                ][$yearKey]
                    += $row[
                        'ps_diakreditasi'
                    ][$yearKey];

                $totals[
                    'ps_lain_pt'
                ][$yearKey]
                    += $row[
                        'ps_lain_pt'
                    ][$yearKey];
            }
        }

        $totals[
            'ps_diakreditasi'
        ]['rata_rata'] =
            $this->average(
                $totals['ps_diakreditasi']
            );

        $totals[
            'ps_lain_pt'
        ]['rata_rata'] =
            $this->average(
                $totals['ps_lain_pt']
            );

        return $totals;
    }
}