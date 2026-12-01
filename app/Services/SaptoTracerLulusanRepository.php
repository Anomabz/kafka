<?php

namespace App\Services;

use App\Services\Concerns\ComputesGraduationYear;
use App\Services\Concerns\ResolvesSaptoScope;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Detail alumni tracer yang cocok dengan daftar lulusan berdasarkan NIM. */
class SaptoTracerLulusanRepository
{
    use ComputesGraduationYear;
    use ResolvesSaptoScope;

    public function __construct(private readonly SaptoProgramStudiRepository $client) {}

    /**
     * @return array<int, array<string, mixed>>
     */
    public function detail(array $years, string $filter, ?string $fakultasId, ?string $programStudiId): array
    {
        $programStudis = $this->client->programStudis();
        [$programStudi] = $this->validateScope($programStudis, $fakultasId, $programStudiId);
        $scopeProdiIds = $this->scopeProdiIds($programStudis, $fakultasId, $programStudiId);

        if ($scopeProdiIds === [] || $years === [] || ! Schema::hasTable('tracert_iku')) {
            return [];
        }

        $normalizedYears = array_values(array_unique(array_map('intval', $years)));
        sort($normalizedYears);

        $cacheKey = 'sapto:tracer-lulusan:detail:v1:'.md5(json_encode([
            $normalizedYears,
            $filter,
            $fakultasId,
            $programStudiId,
            $scopeProdiIds,
        ]));

        return Cache::remember($cacheKey, $this->cacheTtl(), function () use ($normalizedYears, $filter, $programStudi, $scopeProdiIds): array {
            $yearExpr = $this->graduationYearSql();
            $yearStrings = array_map('strval', $normalizedYears);
            $yearPlaceholders = implode(',', array_fill(0, count($yearStrings), '?'));

            $graduates = DB::table('list_mahasiswa_lulus_do')
                ->select([
                    'nim',
                    'nama_mahasiswa as nama',
                    'nama_program_studi as program_studi',
                    'angkatan',
                    'id_prodi',
                ])
                ->selectRaw("{$yearExpr} as tahun_lulus")
                ->where('nama_jenis_keluar', 'Lulus')
                ->whereNotNull('nim')
                ->where('nim', '<>', '')
                ->whereRaw("{$yearExpr} IN ({$yearPlaceholders})", $yearStrings);

            if ($scopeProdiIds !== null) {
                $graduates->whereIn('id_prodi', $scopeProdiIds);
            }

            $graduates->distinct();

            // Ambil kandidat NIM lulusan terlebih dahulu agar tracer hanya memindai NIM terkait.
            $gradRows = $graduates->get();
            if ($gradRows->isEmpty()) {
                return [];
            }

            $nimCandidates = [];
            foreach ($gradRows as $g) {
                $rawNim = (string) ($g->nim ?? '');
                $trimmedNim = trim($rawNim);
                if ($rawNim !== '') {
                    $nimCandidates[$rawNim] = true;
                }
                if ($trimmedNim !== '') {
                    $nimCandidates[$trimmedNim] = true;
                }
            }

            $nimList = array_keys($nimCandidates);
            if ($nimList === []) {
                return [];
            }

            $latestIds = [];
            foreach (array_chunk($nimList, 1000) as $chunk) {
                $rows = DB::table('tracert_iku')
                    ->selectRaw('MAX(id) as id, TRIM(nim) as norm_nim')
                    ->whereNotNull('nim')
                    ->where('nim', '<>', '')
                    ->whereIn('nim', $chunk)
                    ->groupByRaw('TRIM(nim)')
                    ->get();

                foreach ($rows as $r) {
                    $normNim = (string) ($r->norm_nim ?? '');
                    $id = (int) ($r->id ?? 0);
                    if ($normNim !== '' && $id > 0) {
                        $latestIds[$normNim] = max($latestIds[$normNim] ?? 0, $id);
                    }
                }
            }

            if ($latestIds === []) {
                return [];
            }

            $tracerByNim = [];
            foreach (array_chunk(array_values(array_unique(array_values($latestIds))), 1000) as $idChunk) {
                $tRows = DB::table('tracert_iku')
                    ->select([
                        'id',
                        'nim',
                        'tahun as tahun_tracer',
                        'nama_kegiatan_tracer',
                        'kategori',
                        'masa_tunggu_bulan',
                        'gaji_penghasilan',
                        'ump',
                        'jenis_tempat_kerja_studi',
                        'posisi',
                        'tanggal_respon',
                        'catatan',
                    ])
                    ->whereIn('id', $idChunk)
                    ->get();

                foreach ($tRows as $t) {
                    $normNim = trim((string) ($t->nim ?? ''));
                    if ($normNim !== '' && ($latestIds[$normNim] ?? 0) === (int) $t->id) {
                        $tracerByNim[$normNim] = $t;
                    }
                }
            }

            if ($tracerByNim === []) {
                return [];
            }

            $isD3 = strtoupper(trim((string) ($programStudi['jenjang'] ?? ''))) === 'D3';
            $result = [];

            foreach ($gradRows as $g) {
                $normNim = trim((string) ($g->nim ?? ''));
                $t = $tracerByNim[$normNim] ?? null;
                if ($t === null) {
                    continue;
                }

                if ($filter !== 'jumlah_terlacak') {
                    $wt = is_numeric($t->masa_tunggu_bulan) ? (float) $t->masa_tunggu_bulan : null;
                    $matched = match ($filter) {
                        'wt_1' => $wt !== null && $wt < ($isD3 ? 3 : 6),
                        'wt_2' => $wt !== null && $wt >= ($isD3 ? 3 : 6) && $wt <= ($isD3 ? 6 : 18),
                        'wt_3' => $wt !== null && $wt > ($isD3 ? 6 : 18),
                        default => true,
                    };
                    if (! $matched) {
                        continue;
                    }
                }

                $result[] = [
                    'nim' => (string) $g->nim,
                    'nama' => (string) $g->nama,
                    'program_studi' => (string) $g->program_studi,
                    'angkatan' => $g->angkatan,
                    'tahun_lulus' => $g->tahun_lulus,
                    'tahun_tracer' => $t->tahun_tracer,
                    'nama_kegiatan_tracer' => $t->nama_kegiatan_tracer,
                    'kategori' => $t->kategori,
                    'masa_tunggu_bulan' => $t->masa_tunggu_bulan,
                    'gaji_penghasilan' => $t->gaji_penghasilan,
                    'ump' => $t->ump,
                    'jenis_tempat_kerja_studi' => $t->jenis_tempat_kerja_studi,
                    'posisi' => $t->posisi,
                    'tanggal_respon' => $t->tanggal_respon,
                    'catatan' => $t->catatan,
                ];
            }

            usort($result, static fn (array $a, array $b): int =>
                strcmp((string) ($a['nama'] ?? ''), (string) ($b['nama'] ?? ''))
            );

            return $result;
        });
    }

    private function cacheTtl(): int
    {
        return max(1, (int) config('services.pangkalan_data.cache_ttl', 3600));
    }
}