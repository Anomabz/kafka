<?php

namespace App\Services\Concerns;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Aggregat data tracer yang dicocokkan ke lulusan melalui NIM. */
trait CountsTracerLulusanPerProdi
{
    /**
     * @param  array<int, int>  $years
     * @return array<int, array{jumlah_terlacak: int, wt_1: int, wt_2: int, wt_3: int}>
     */
    private function tracerCountsByGraduationYear(string $cacheNamespace, string $prodiId, array $years, bool $diplomaTiga = false): array
    {
        $empty = array_fill_keys($years, [
            'jumlah_terlacak' => 0,
            'wt_1' => 0,
            'wt_2' => 0,
            'wt_3' => 0,
        ]);

        if ($years === [] || $prodiId === '' || ! Schema::hasTable('tracert_iku')) {
            return $empty;
        }

        $normalizedYears = array_values(array_unique(array_map('intval', $years)));
        sort($normalizedYears);

        $cacheKey = "sapto:{$cacheNamespace}:tracer-nim:v2:".md5(json_encode([$prodiId, $normalizedYears, $diplomaTiga]));

        return Cache::remember($cacheKey, $this->cacheTtl(), function () use ($prodiId, $normalizedYears, $empty, $diplomaTiga): array {
            $yearExpr = $this->graduationYearSql();
            $yearStrings = array_map('strval', $normalizedYears);
            $yearPlaceholders = implode(',', array_fill(0, count($yearStrings), '?'));

            $gradRows = DB::table('list_mahasiswa_lulus_do')
                ->select('nim', 'id_prodi')
                ->selectRaw("{$yearExpr} as tahun_lulus")
                ->where('nama_jenis_keluar', 'Lulus')
                ->where('id_prodi', $prodiId)
                ->whereNotNull('nim')
                ->where('nim', '<>', '')
                ->whereRaw("{$yearExpr} IN ({$yearPlaceholders})", $yearStrings)
                ->distinct()
                ->get();

            if ($gradRows->isEmpty()) {
                return $empty;
            }

            // Petakan NIM ternormalisasi (tanpa spasi) ke daftar tahun lulus mahasiswa tersebut.
            $yearsByNormNim = [];
            $nimCandidates = [];
            foreach ($gradRows as $g) {
                $rawNim = (string) ($g->nim ?? '');
                $normNim = trim($rawNim);
                $year = (int) ($g->tahun_lulus ?? 0);
                if ($normNim === '' || $year === 0 || ! isset($empty[$year])) {
                    continue;
                }

                if ($rawNim !== '') {
                    $nimCandidates[$rawNim] = true;
                }
                $nimCandidates[$normNim] = true;
                $yearsByNormNim[$normNim][$year] = true;
            }

            $nimList = array_keys($nimCandidates);
            if ($nimList === []) {
                return $empty;
            }

            // Ambil ID baris tracer terakhir per NIM khusus untuk kandidat NIM prodi & tahun ini.
            $latestIdsByNormNim = [];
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
                        $latestIdsByNormNim[$normNim] = max($latestIdsByNormNim[$normNim] ?? 0, $id);
                    }
                }
            }

            if ($latestIdsByNormNim === []) {
                return $empty;
            }

            $tracerByNormNim = [];
            foreach (array_chunk(array_values(array_unique(array_values($latestIdsByNormNim))), 1000) as $idChunk) {
                $tRows = DB::table('tracert_iku')
                    ->select(['id', 'nim', 'masa_tunggu_bulan'])
                    ->whereIn('id', $idChunk)
                    ->get();

                foreach ($tRows as $t) {
                    $normNim = trim((string) ($t->nim ?? ''));
                    if ($normNim !== '' && ($latestIdsByNormNim[$normNim] ?? 0) === (int) $t->id) {
                        $tracerByNormNim[$normNim] = is_numeric($t->masa_tunggu_bulan)
                            ? (float) $t->masa_tunggu_bulan
                            : null;
                    }
                }
            }

            $distinctNimsByYear = [];
            foreach ($tracerByNormNim as $normNim => $wt) {
                foreach (array_keys($yearsByNormNim[$normNim] ?? []) as $year) {
                    $distinctNimsByYear[$year]['terlacak'][$normNim] = true;

                    if ($wt === null) {
                        continue;
                    }

                    if ($diplomaTiga) {
                        if ($wt < 3) {
                            $distinctNimsByYear[$year]['wt_1'][$normNim] = true;
                        } elseif ($wt <= 6) {
                            $distinctNimsByYear[$year]['wt_2'][$normNim] = true;
                        } else {
                            $distinctNimsByYear[$year]['wt_3'][$normNim] = true;
                        }
                    } else {
                        if ($wt < 6) {
                            $distinctNimsByYear[$year]['wt_1'][$normNim] = true;
                        } elseif ($wt <= 18) {
                            $distinctNimsByYear[$year]['wt_2'][$normNim] = true;
                        } else {
                            $distinctNimsByYear[$year]['wt_3'][$normNim] = true;
                        }
                    }
                }
            }

            $result = $empty;
            foreach (array_keys($empty) as $year) {
                $result[$year] = [
                    'jumlah_terlacak' => count($distinctNimsByYear[$year]['terlacak'] ?? []),
                    'wt_1' => count($distinctNimsByYear[$year]['wt_1'] ?? []),
                    'wt_2' => count($distinctNimsByYear[$year]['wt_2'] ?? []),
                    'wt_3' => count($distinctNimsByYear[$year]['wt_3'] ?? []),
                ];
            }

            return $result;
        });
    }
}