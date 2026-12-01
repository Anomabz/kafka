<?php

namespace App\Services;

use App\Services\Concerns\ResolvesSaptoScope;
use App\Services\Concerns\ResolvesSaptoTs;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Tabel 2.a) Seleksi Mahasiswa Baru.
 *
 * Mengikuti scope filter: universitas (tanpa filter), fakultas (semua prodi
 * di fakultas itu), atau satu program studi -- LKPS 2.a diisi per prodi.
 * Baris = tahun akademik TS-4..TS.
 *
 * Definisi yang digunakan:
 * - Daya tampung: jumlah daya_tampung pada tabel daya_tampungs (jalur_ujian_id 1..3).
 * - Pendaftar: jumlah peminat pada tabel peminats (jalur_ujian_id 1..3).
 * - Mahasiswa baru: semua registrasi pada angkatan tersebut di list_mahasiswa,
 *   ditampilkan terpisah sebagai reguler (Peserta Didik Baru) dan transfer
 *   (jenis daftar lainnya).
 * - Lulus: sama dengan jumlah mahasiswa baru.
 * - Mahasiswa aktif: registrasi angkatan tersebut dengan status AKTIF.
 */
class SaptoSeleksiMahasiswaRepository
{
    use ResolvesSaptoScope;
    use ResolvesSaptoTs;

    private const JALUR_UJIAN_IDS = [1, 2, 3];

    private const COLUMNS = [
        ['key' => 'no', 'label' => 'No', 'align' => 'left'],
        ['key' => 'tahun_akademik', 'label' => 'Tahun Akademik', 'align' => 'left'],
        ['key' => 'daya_tampung', 'label' => 'Daya Tampung', 'align' => 'num'],
        ['key' => 'calon_pendaftar', 'label' => 'Pendaftar', 'align' => 'num', 'group' => 'Jumlah Calon Mahasiswa'],
        ['key' => 'calon_lulus', 'label' => 'Lulus', 'align' => 'num', 'group' => 'Jumlah Calon Mahasiswa'],
        ['key' => 'baru_reguler', 'label' => 'Reguler', 'align' => 'num', 'group' => 'Jumlah Mahasiswa Baru'],
        ['key' => 'baru_transfer', 'label' => 'Transfer', 'align' => 'num', 'group' => 'Jumlah Mahasiswa Baru'],
        ['key' => 'aktif_reguler', 'label' => 'Reguler', 'align' => 'num', 'group' => 'Jumlah Mahasiswa Aktif'],
        ['key' => 'aktif_transfer', 'label' => 'Transfer', 'align' => 'num', 'group' => 'Jumlah Mahasiswa Aktif'],
    ];

    public function __construct(
        private readonly SaptoProgramStudiRepository $client,
    ) {}

    public function summary(?int $ts, ?string $fakultasId = null, ?string $programStudiId = null): array
    {
        $programStudis = $this->client->programStudis();
        [$programStudi, $fakultas] = $this->validateScope($programStudis, $fakultasId, $programStudiId);
        $scopeProdiIds = $this->scopeProdiIds($programStudis, $fakultasId, $programStudiId);

        $ts ??= $this->ts();
        $years = [$ts - 4, $ts - 3, $ts - 2, $ts - 1, $ts];

        // [] = scope tanpa prodi (mis. fakultas kosong) -> semua nol.
        $data = $scopeProdiIds === []
            ? array_map(fn (int $y): array => $this->emptyRow($y), array_combine($years, $years))
            : $this->loadData($years, $scopeProdiIds);

        $totals = [
            'daya_tampung' => 0,
            'calon_pendaftar' => 0,
            'calon_lulus' => 0,
            'mahasiswa_baru' => 0,
            'mahasiswa_aktif' => 0,
            'baru_reguler' => 0,
            'baru_transfer' => 0,
            'aktif_reguler' => 0,
            'aktif_transfer' => 0,
        ];

        $rows = [];

        foreach ($years as $i => $year) {
            $row = $data[$year] ?? $this->emptyRow($year);
            $row['no'] = $i + 1;
            $row['tahun_akademik'] = (string) $year . '/' . ($year + 1);
            $row['detail_year'] = $year;
            $rows[] = $row;

            foreach (array_keys($totals) as $key) {
                $totals[$key] += (int) ($row[$key] ?? 0);
            }
        }

        $rows[] = [
            'no' => null,
            'tahun_akademik' => 'Jumlah',
            'daya_tampung' => $totals['daya_tampung'],
            'calon_pendaftar' => $totals['calon_pendaftar'],
            'calon_lulus' => $totals['calon_lulus'],
            'baru_reguler' => $totals['baru_reguler'],
            'baru_transfer' => $totals['baru_transfer'],
            'aktif_reguler' => $totals['aktif_reguler'],
            'aktif_transfer' => $totals['aktif_transfer'],
        ];

        $tsAktif = $data[$ts] ?? [];
        $aktifTotal = (int) ($tsAktif['mahasiswa_aktif'] ?? 0);

        return [
            'table_code' => '2.a',
            'table_name' => 'Seleksi Mahasiswa Baru',
            'ts' => $ts,
            'available_years' => $this->availableYears(),
            'fakultas' => $fakultas,
            'program_studi' => $programStudi,
            'columns' => self::COLUMNS,
            'rows' => $rows,
            'metrics' => [
                ['label' => 'Total pendaftar (TS-4..TS)', 'value' => $totals['calon_pendaftar']],
                ['label' => 'Total lulus seleksi (TS-4..TS)', 'value' => $totals['calon_lulus']],
                ['label' => 'Total mahasiswa baru (TS-4..TS)', 'value' => $totals['mahasiswa_baru']],
                ['label' => 'Total mahasiswa aktif (TS)', 'value' => $aktifTotal],
                ['label' => 'Tahun akademik (TS)', 'value' => $ts],
            ],
            'notice' => $this->buildNotice($data, $years),
            'source' => [
                'name' => 'list_mahasiswa + peminats + daya_tampungs + jenis daftar registrasi',
                'partial' => false,
            ],
        ];
    }

    public function detail(int $year, string $category, int $perPage, int $page, ?string $fakultasId, ?string $programStudiId, ?string $jenisDaftar = null): array
    {
        $programStudis = $this->client->programStudis();
        $this->validateScope($programStudis, $fakultasId, $programStudiId);
        $scope = $this->scopeProdiIds($programStudis, $fakultasId, $programStudiId);
        $allowed = ['calon_lulus', 'mahasiswa_baru', 'mahasiswa_aktif'];
        if (! in_array($category, $allowed, true) || $scope === []) {
            return ['data' => [], 'pagination' => ['total' => 0, 'page' => $page, 'per_page' => $perPage, 'last_page' => 1]];
        }

        $startPeriode = (string) $year;
        $endPeriode = (string) ($year + 1);

        // Jalur cepat: jika tidak memfilter jenisDaftar, paginate list_mahasiswa dulu
        // lalu ambil jenis_daftar hanya untuk id_registrasi_mahasiswa pada halaman aktif.
        if ($jenisDaftar !== 'reguler' && $jenisDaftar !== 'transfer') {
            $base = DB::table('list_mahasiswa as lm')
                ->whereNotNull('lm.id_registrasi_mahasiswa')
                ->where('lm.id_registrasi_mahasiswa', '<>', '')
                ->where('lm.id_periode', '>=', $startPeriode)
                ->where('lm.id_periode', '<', $endPeriode);

            if ($scope !== null) {
                $base->whereIn('lm.id_prodi', $scope);
            }
            if ($category === 'mahasiswa_aktif') {
                $base->whereRaw("UPPER(TRIM(lm.nama_status_mahasiswa)) = 'AKTIF'");
            }

            $total = (int) (clone $base)->distinct()->count('lm.id_registrasi_mahasiswa');
            $rows = $base
                ->selectRaw('lm.id_registrasi_mahasiswa, MAX(lm.nim) as nim, MAX(lm.nama_mahasiswa) as nama, MAX(lm.nama_program_studi) as program_studi, MAX(lm.id_periode) as periode, MAX(lm.nama_status_mahasiswa) as status')
                ->groupBy('lm.id_registrasi_mahasiswa')
                ->orderBy('nama')
                ->forPage($page, $perPage)
                ->get();

            $regIds = $rows->pluck('id_registrasi_mahasiswa')->all();
            $jenisMap = $regIds === []
                ? []
                : DB::table('list_riwayat_pendidikan_mahasiswa')
                    ->selectRaw('id_registrasi_mahasiswa, MAX(nama_jenis_daftar) as jenis_daftar')
                    ->whereIn('id_registrasi_mahasiswa', $regIds)
                    ->groupBy('id_registrasi_mahasiswa')
                    ->pluck('jenis_daftar', 'id_registrasi_mahasiswa')
                    ->all();

            $items = $rows->map(function ($row) use ($category, $jenisMap): array {
                return [
                    'nim' => (string) ($row->nim ?? ''),
                    'nama' => (string) ($row->nama ?? ''),
                    'program_studi' => (string) ($row->program_studi ?? ''),
                    'periode' => (string) ($row->periode ?? ''),
                    'jenis_daftar' => (string) ($jenisMap[$row->id_registrasi_mahasiswa] ?? ''),
                    'status' => (string) ($row->status ?? ($category === 'calon_lulus' ? 'Lulus seleksi' : '-')),
                ];
            })->all();

            return ['data' => $items, 'pagination' => ['total' => $total, 'page' => $page, 'per_page' => $perPage, 'last_page' => max(1, (int) ceil($total / $perPage))]];
        }

        // Jika difilter reguler/transfer, batasi subquery rpd agar hanya mengecek registrasi di scope/tahun ini.
        $jenisDaftarSubquery = DB::table('list_riwayat_pendidikan_mahasiswa')
            ->select('id_registrasi_mahasiswa')
            ->selectRaw('MAX(nama_jenis_daftar) as jenis_daftar')
            ->groupBy('id_registrasi_mahasiswa');

        $query = DB::table('list_mahasiswa as lm')
            ->leftJoinSub($jenisDaftarSubquery, 'rpd', 'rpd.id_registrasi_mahasiswa', '=', 'lm.id_registrasi_mahasiswa')
            ->selectRaw('lm.id_registrasi_mahasiswa, MAX(lm.nim) as nim, MAX(lm.nama_mahasiswa) as nama, MAX(lm.nama_program_studi) as program_studi, MAX(lm.id_periode) as periode, MAX(lm.nama_status_mahasiswa) as status, MAX(rpd.jenis_daftar) as jenis_daftar')
            ->whereNotNull('lm.id_registrasi_mahasiswa')
            ->where('lm.id_registrasi_mahasiswa', '<>', '')
            ->where('lm.id_periode', '>=', $startPeriode)
            ->where('lm.id_periode', '<', $endPeriode)
            ->groupBy('lm.id_registrasi_mahasiswa');

        if ($scope !== null) {
            $query->whereIn('lm.id_prodi', $scope);
        }
        if ($category === 'mahasiswa_aktif') {
            $query->whereRaw("UPPER(TRIM(lm.nama_status_mahasiswa)) = 'AKTIF'");
        }
        if ($jenisDaftar === 'reguler') {
            $query->where(function ($builder): void {
                $builder->whereNull('rpd.jenis_daftar')
                    ->orWhereRaw("UPPER(TRIM(rpd.jenis_daftar)) = 'PESERTA DIDIK BARU'");
            });
        } else {
            $query->whereNotNull('rpd.jenis_daftar')
                ->whereRaw("UPPER(TRIM(rpd.jenis_daftar)) <> 'PESERTA DIDIK BARU'");
        }

        $total = DB::query()->fromSub((clone $query)->reorder(), 'detail_rows')->count();
        $items = $query->orderBy('nama')->forPage($page, $perPage)->get()
            ->map(function ($row) use ($category): array {
                return [
                    'nim' => (string) ($row->nim ?? ''),
                    'nama' => (string) ($row->nama ?? ''),
                    'program_studi' => (string) ($row->program_studi ?? ''),
                    'periode' => (string) ($row->periode ?? ''),
                    'jenis_daftar' => (string) ($row->jenis_daftar ?? ''),
                    'status' => (string) ($row->status ?? ($category === 'calon_lulus' ? 'Lulus seleksi' : '-')),
                ];
            })->all();

        return ['data' => $items, 'pagination' => ['total' => $total, 'page' => $page, 'per_page' => $perPage, 'last_page' => max(1, (int) ceil($total / $perPage))]];
    }

    /**
     * Agregasi dari sub-cache tingkat universitas (per tahun & id_prodi)
     * sehingga perpindahan filter Fakultas/Prodi tidak mengulang query SQL.
     *
     * @param  array<int, int>  $years
     * @param  array<int, string>|null  $scopeProdiIds  null = seluruh universitas
     * @return array<int, array{daya_tampung: int, calon_pendaftar: int, calon_lulus: int, mahasiswa_baru: int, mahasiswa_aktif: int, baru_reguler: int, baru_transfer: int, aktif_reguler: int, aktif_transfer: int}>
     */
    private function loadData(array $years, ?array $scopeProdiIds): array
    {
        $allProdi = $this->loadAllProdiData($years);
        $scopeSet = $scopeProdiIds === null ? null : array_flip($scopeProdiIds);

        $data = [];
        foreach ($years as $year) {
            $agg = $this->emptyRow($year);

            foreach ($allProdi[$year] ?? [] as $prodiId => $metrics) {
                if ($scopeSet !== null && ! isset($scopeSet[$prodiId])) {
                    continue;
                }

                foreach ($metrics as $key => $val) {
                    $agg[$key] += $val;
                }
            }

            $data[$year] = $agg;
        }

        return $data;
    }

    /**
     * Query 1 kali untuk seluruh universitas (per tahun & id_prodi), lalu di-cache.
     *
     * @param  array<int, int>  $years
     * @return array<int, array<string, array{daya_tampung: int, calon_pendaftar: int, calon_lulus: int, mahasiswa_baru: int, mahasiswa_aktif: int, baru_reguler: int, baru_transfer: int, aktif_reguler: int, aktif_transfer: int}>>
     */
    private function loadAllProdiData(array $years): array
    {
        $cacheKey = 'sapto:seleksi-mahasiswa:all-prodi:v12:' . implode('-', $years);

        return Cache::remember($cacheKey, $this->cacheTtl(), function () use ($years): array {
            $minYear = (string) min($years);
            $maxYearNext = (string) (max($years) + 1);
            $yearSet = array_flip($years);
            $byYearProdi = [];

            $sql = "
                SELECT
                    LEFT(lm.id_periode, 4) AS tahun,
                    COALESCE(lm.id_prodi, '') AS id_prodi,
                    COUNT(DISTINCT lm.id_registrasi_mahasiswa) AS mahasiswa_baru,
                    COUNT(DISTINCT CASE
                        WHEN rpd.jenis_daftar IS NULL OR UPPER(TRIM(rpd.jenis_daftar)) = 'PESERTA DIDIK BARU'
                        THEN lm.id_registrasi_mahasiswa END) AS baru_reguler,
                    COUNT(DISTINCT CASE
                        WHEN rpd.jenis_daftar IS NOT NULL AND UPPER(TRIM(rpd.jenis_daftar)) <> 'PESERTA DIDIK BARU'
                        THEN lm.id_registrasi_mahasiswa END) AS baru_transfer,
                    COUNT(DISTINCT CASE
                        WHEN UPPER(TRIM(lm.nama_status_mahasiswa)) = 'AKTIF'
                        THEN lm.id_registrasi_mahasiswa END) AS mahasiswa_aktif,
                    COUNT(DISTINCT CASE
                        WHEN (rpd.jenis_daftar IS NULL OR UPPER(TRIM(rpd.jenis_daftar)) = 'PESERTA DIDIK BARU')
                         AND UPPER(TRIM(lm.nama_status_mahasiswa)) = 'AKTIF'
                        THEN lm.id_registrasi_mahasiswa END) AS aktif_reguler,
                    COUNT(DISTINCT CASE
                        WHEN rpd.jenis_daftar IS NOT NULL AND UPPER(TRIM(rpd.jenis_daftar)) <> 'PESERTA DIDIK BARU'
                         AND UPPER(TRIM(lm.nama_status_mahasiswa)) = 'AKTIF'
                        THEN lm.id_registrasi_mahasiswa END) AS aktif_transfer
                FROM list_mahasiswa lm
                LEFT JOIN (
                    SELECT id_registrasi_mahasiswa, MAX(nama_jenis_daftar) AS jenis_daftar
                    FROM list_riwayat_pendidikan_mahasiswa
                    GROUP BY id_registrasi_mahasiswa
                ) rpd ON rpd.id_registrasi_mahasiswa = lm.id_registrasi_mahasiswa
                WHERE lm.id_periode >= ?
                  AND lm.id_periode < ?
                  AND lm.id_registrasi_mahasiswa IS NOT NULL
                  AND lm.id_registrasi_mahasiswa <> ''
                GROUP BY LEFT(lm.id_periode, 4), COALESCE(lm.id_prodi, '')
            ";

            foreach (DB::select($sql, [$minYear, $maxYearNext]) as $row) {
                $year = (int) $row->tahun;
                if (! isset($yearSet[$year])) {
                    continue;
                }

                $prodiId = (string) $row->id_prodi;
                $byYearProdi[$year][$prodiId] ??= $this->emptyRow($year);
                $byYearProdi[$year][$prodiId]['mahasiswa_baru'] = (int) $row->mahasiswa_baru;
                $byYearProdi[$year][$prodiId]['calon_lulus'] = (int) $row->mahasiswa_baru;
                $byYearProdi[$year][$prodiId]['mahasiswa_aktif'] = (int) $row->mahasiswa_aktif;
                $byYearProdi[$year][$prodiId]['baru_reguler'] = (int) $row->baru_reguler;
                $byYearProdi[$year][$prodiId]['baru_transfer'] = (int) $row->baru_transfer;
                $byYearProdi[$year][$prodiId]['aktif_reguler'] = (int) $row->aktif_reguler;
                $byYearProdi[$year][$prodiId]['aktif_transfer'] = (int) $row->aktif_transfer;
            }

            // Total peminat per tahun & prodi (jalur_ujian_id 1..3)
            $peminatRows = DB::table('peminats')
                ->selectRaw("tahun, COALESCE(id_prodi, '') AS id_prodi, COALESCE(SUM(peminat), 0) AS total")
                ->whereIn('jalur_ujian_id', self::JALUR_UJIAN_IDS)
                ->whereIn('tahun', $years)
                ->groupBy('tahun', 'id_prodi')
                ->get();

            foreach ($peminatRows as $row) {
                $year = (int) $row->tahun;
                $prodiId = (string) $row->id_prodi;
                $byYearProdi[$year][$prodiId] ??= $this->emptyRow($year);
                $byYearProdi[$year][$prodiId]['calon_pendaftar'] += (int) $row->total;
            }

            // Total daya tampung per tahun & prodi (jalur_ujian_id 1..3)
            $dayaTampungRows = DB::table('daya_tampungs')
                ->selectRaw("tahun, COALESCE(id_prodi, '') AS id_prodi, COALESCE(SUM(daya_tampung), 0) AS total")
                ->whereIn('jalur_ujian_id', self::JALUR_UJIAN_IDS)
                ->whereIn('tahun', $years)
                ->groupBy('tahun', 'id_prodi')
                ->get();

            foreach ($dayaTampungRows as $row) {
                $year = (int) $row->tahun;
                $prodiId = (string) $row->id_prodi;
                $byYearProdi[$year][$prodiId] ??= $this->emptyRow($year);
                $byYearProdi[$year][$prodiId]['daya_tampung'] += (int) $row->total;
            }

            return $byYearProdi;
        });
    }

    private function emptyRow(int $year): array
    {
        return [
            'daya_tampung' => 0,
            'calon_pendaftar' => 0,
            'calon_lulus' => 0,
            'mahasiswa_baru' => 0,
            'mahasiswa_aktif' => 0,
            'baru_reguler' => 0,
            'baru_transfer' => 0,
            'aktif_reguler' => 0,
            'aktif_transfer' => 0,
        ];
    }

    private function buildNotice(array $data, array $years): ?string
    {
        $populatedYears = count(array_filter(
            $years,
            fn (int $y): bool =>
                ($data[$y]['daya_tampung'] ?? 0) > 0
                || ($data[$y]['calon_pendaftar'] ?? 0) > 0
                || ($data[$y]['calon_lulus'] ?? 0) > 0
                || ($data[$y]['mahasiswa_baru'] ?? 0) > 0
                || ($data[$y]['mahasiswa_aktif'] ?? 0) > 0
        ));

        if ($populatedYears === 0) {
            return 'Data seleksi mahasiswa baru belum tersedia untuk lingkup ini.';
        }

        $catatan = 'Daya tampung dan pendaftar dijumlahkan dari jalur ujian 1–3 pada tabel daya_tampungs dan peminats. Lulus dan mahasiswa baru dihitung per registrasi pada list_mahasiswa; kategori reguler/transfer mengikuti jenis daftar registrasi. Mahasiswa aktif adalah registrasi pada angkatan tersebut dengan status AKTIF.';

        if ($populatedYears < count($years)) {
            return "{$populatedYears} dari " . count($years) . ' tahun akademik memiliki data. ' . $catatan;
        }

        return $catatan;
    }

    /**
     * @return array<int, int>
     */
    private function availableYears(): array
    {
        return Cache::remember('sapto:seleksi-mahasiswa:years:v7', $this->cacheTtl(), function (): array {
            $rows = DB::select("
                SELECT DISTINCT CAST(LEFT(id_periode, 4) AS UNSIGNED) AS thn
                FROM list_mahasiswa
                WHERE id_periode IS NOT NULL
                  AND id_periode <> ''
                  AND LEFT(id_periode, 4) REGEXP '^[0-9]{4}$'
                ORDER BY thn DESC
                LIMIT 10
            ");

            return array_values(array_filter(
                array_map(fn (object $row): int => (int) $row->thn, $rows),
                fn (int $year): bool => $year >= 2000 && $year <= 2100
            ));
        });
    }

    private function cacheTtl(): int
    {
        return max(1, (int) config('services.pangkalan_data.cache_ttl', 3600));
    }
}