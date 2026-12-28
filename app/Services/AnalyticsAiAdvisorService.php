<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
<<<<<<< HEAD
=======
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
>>>>>>> 620c970 (perbaikan ai fitur)
use RuntimeException;
use Throwable;

class AnalyticsAiAdvisorService
{
    public function analyze($dashboardPayload, $days, $year, $forceRefresh = false)
    {
        $dashboardPayload = is_array($dashboardPayload) ? $dashboardPayload : [];
        $days         = max(1, (int) $days);
        $year         = max(2000, (int) $year);
        $forceRefresh = (bool) $forceRefresh;

        $apiKey       = config('services.gemini.api_key');
        $primaryModel = config('services.gemini.free_model', 'gemini-4-hydrogen');

        // Daftar model berurutan: model utama dari config dulu, lalu fallback otomatis
        $candidateModels = array_values(array_unique(array_filter([
            $primaryModel,
            'gemini-2.5-flash',
            'gemini-2.5-flash-lite',
            'gemini-2.0-flash',
        ])));

        $dataHash = md5(json_encode([
            'days'                => $days,
            'year'                => $year,
            'kpi'                 => isset($dashboardPayload['kpi']) ? $dashboardPayload['kpi'] : [],
            'growth_metrics'      => isset($dashboardPayload['growth_metrics']) ? $dashboardPayload['growth_metrics'] : [],
            'yearly_trend'        => isset($dashboardPayload['yearly_trend']) ? $dashboardPayload['yearly_trend'] : [],
            'inventory_valuation' => isset($dashboardPayload['inventory_valuation']) ? $dashboardPayload['inventory_valuation'] : [],
            'top_products'        => array_slice(isset($dashboardPayload['top_products']) ? $dashboardPayload['top_products'] : [], 0, 8),
            'category_share'      => isset($dashboardPayload['category_share']) ? $dashboardPayload['category_share'] : [],
            'payment_methods'     => isset($dashboardPayload['payment_methods']) ? $dashboardPayload['payment_methods'] : [],
            'platform_share'      => isset($dashboardPayload['platform_share']) ? $dashboardPayload['platform_share'] : [],
            'peak_hours'          => isset($dashboardPayload['peak_hours']) ? $dashboardPayload['peak_hours'] : [],
            'low_stocks'          => isset($dashboardPayload['low_stocks']) ? $dashboardPayload['low_stocks'] : [],
            'low_retail_products' => isset($dashboardPayload['low_retail_products']) ? $dashboardPayload['low_retail_products'] : [],
        ]));

        $cacheKey = 'analytics_free_ai_v2_' . $primaryModel . '_' . $days . '_' . $year . '_' . $dataHash;

        if ($forceRefresh) {
            Cache::forget($cacheKey);
        } elseif (Cache::has($cacheKey)) {
            $cached = Cache::get($cacheKey);
            if (is_array($cached)) {
                $cached['from_cache'] = true;
                return $cached;
            }
        }

        if (empty($apiKey)) {
            $fallback = $this->buildFallbackAnalysis(
                $dashboardPayload,
                $days,
                $year,
                'GEMINI_API_KEY belum diisi — menampilkan analisis otomatis dari data.'
            );
            Cache::put($cacheKey, $fallback, now()->addHours(2));
            return $fallback;
        }

        $compactContext = [
            'periode_hari'        => $days,
            'tahun'               => $year,
            'hari_ini'            => isset($dashboardPayload['today']) ? $dashboardPayload['today'] : [],
            'kpi'                 => isset($dashboardPayload['kpi']) ? $dashboardPayload['kpi'] : [],
            'growth_metrics'      => isset($dashboardPayload['growth_metrics']) ? $dashboardPayload['growth_metrics'] : [],
            'yearly_trend'        => isset($dashboardPayload['yearly_trend']) ? $dashboardPayload['yearly_trend'] : [],
            'inventory_valuation' => isset($dashboardPayload['inventory_valuation']) ? $dashboardPayload['inventory_valuation'] : [],
            'top_products'        => array_slice(isset($dashboardPayload['top_products']) ? $dashboardPayload['top_products'] : [], 0, 8),
            'category_share'      => array_slice(isset($dashboardPayload['category_share']) ? $dashboardPayload['category_share'] : [], 0, 6),
            'payment_methods'     => isset($dashboardPayload['payment_methods']) ? $dashboardPayload['payment_methods'] : [],
            'platform_share'      => isset($dashboardPayload['platform_share']) ? $dashboardPayload['platform_share'] : [],
            'peak_hours'          => isset($dashboardPayload['peak_hours']) ? $dashboardPayload['peak_hours'] : [],
            'low_stocks'          => isset($dashboardPayload['low_stocks']) ? $dashboardPayload['low_stocks'] : [],
            'low_retail_products' => isset($dashboardPayload['low_retail_products']) ? $dashboardPayload['low_retail_products'] : [],
        ];

        $systemInstruction = implode("\n", [
            'Anda adalah analis data bisnis dan penajaman usaha berbasis data POS, inventori, dan penjualan.',
            'Berikan analisis dan rekomendasi yang praktis, terukur, dan menggunakan Bahasa Indonesia yang jelas.',
            'ATURAN KETAT:',
            '1. Gunakan HANYA data, angka, produk, kategori, channel, jam, atau stok yang ada pada JSON input. Jangan mengarang angka atau mengklaim data yang tidak tercantum.',
            '2. Fokus pada pertumbuhan sehat: keseimbangan omzet vs net profit, rasio HPP/omzet, target net margin sehat (>= 30%), nilai keranjang (AOV), perputaran stok, risiko stok menipis, jam sibuk, dan performa channel.',
            '3. Keluaran wajib berupa JSON valid sesuai skema.',
        ]);

        $userPrompt = 'Analisis data usaha berikut (' . $days . ' hari, tahun ' . $year . ") dan susun rekomendasi terbaik:\n"
            . json_encode($compactContext, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

        $responseSchema = [
            'type' => 'OBJECT',
            'properties' => [
                'ringkasan_eksekutif' => ['type' => 'STRING'],
                'tingkat_kesehatan'   => ['type' => 'STRING', 'enum' => ['Sangat Sehat', 'Perlu Penajaman', 'Kritis']],
                'skor_pertumbuhan'    => ['type' => 'INTEGER'],
                'kekuatan_utama'      => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
                'risiko_kebocoran'    => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
                'rekomendasi_utama'   => [
                    'type' => 'ARRAY',
                    'items' => [
                        'type' => 'OBJECT',
                        'properties' => [
                            'judul'         => ['type' => 'STRING'],
                            'fokus_area'    => ['type' => 'STRING', 'enum' => ['Margin & HPP', 'Produk & AOV', 'Stok & Modal', 'Channel & Jam Sibuk']],
                            'prioritas'     => ['type' => 'STRING', 'enum' => ['Tinggi', 'Sedang']],
                            'bukti_data'    => ['type' => 'STRING'],
                            'langkah_aksi'  => ['type' => 'STRING'],
                            'target_dampak' => ['type' => 'STRING'],
                        ],
                        'required' => ['judul', 'fokus_area', 'prioritas', 'bukti_data', 'langkah_aksi', 'target_dampak'],
                    ],
                ],
                'fokus_bulan_depan'   => ['type' => 'STRING'],
            ],
            'required' => [
                'ringkasan_eksekutif',
                'tingkat_kesehatan',
                'skor_pertumbuhan',
                'kekuatan_utama',
                'risiko_kebocoran',
                'rekomendasi_utama',
                'fokus_bulan_depan',
            ],
        ];

        $requestBody = [
            'systemInstruction' => [
                'parts' => [
                    ['text' => $systemInstruction],
                ],
            ],
            'contents' => [
                [
                    'role'  => 'user',
                    'parts' => [
                        ['text' => $userPrompt],
                    ],
                ],
            ],
            'generationConfig' => [
                'temperature'      => 0.25,
                'responseMimeType' => 'application/json',
                'responseSchema'   => $responseSchema,
            ],
        ];

        $lastError = 'Gagal menghubungi Gemini API.';
        $allRateLimited = true;

        foreach ($candidateModels as $model) {
            $endpoint = 'https://generativelanguage.googleapis.com/v1beta/models/' . $model . ':generateContent?key=' . $apiKey;

<<<<<<< HEAD
            $payload = [
                'systemInstruction' => [
                    'parts' => [
                        ['text' => $systemInstruction],
                    ],
                ],
                'contents' => [
                    [
                        'role'  => 'user',
                        'parts' => [
                            ['text' => $userPrompt],
                        ],
                    ],
                ],
                'generationConfig' => [
                    'temperature'      => 0.25,
                    'responseMimeType' => 'application/json',
                    'responseSchema'   => $responseSchema,
                ],
            ];

            $httpRes     = $this->postJson($endpoint, $payload, 12);
            $statusCode  = $httpRes['status'];
            $decodedBody = $httpRes['body'];

            if ($statusCode === 429) {
                $fallback = $this->buildFallbackAnalysis(
                    $dashboardPayload,
                    $days,
                    $year,
                    'Batas kuota gratis per menit/hari tercapai — menampilkan analisis cadangan dari data aktual.'
                );
                Cache::put($cacheKey, $fallback, now()->addMinutes(3));
                return $fallback;
            }

            if ($statusCode < 200 || $statusCode >= 300) {
                $msg = data_get($decodedBody, 'error.message', 'Gagal menghubungi Gemini API (HTTP ' . $statusCode . ').');
                throw new RuntimeException($msg);
            }

            $rawText = data_get($decodedBody, 'candidates.0.content.parts.0.text');
            if (!is_string($rawText) || trim($rawText) === '') {
                throw new RuntimeException('Respons AI kosong.');
            }
=======
            // 2 percobaan per model untuk mengatasi spike 503 sesaat
            for ($attempt = 1; $attempt <= 2; $attempt++) {
                try {
                    $response = Http::timeout(15)->post($endpoint, $requestBody);
                    $status   = $response->status();

                    if ($response->successful()) {
                        $rawText = data_get($response->json(), 'candidates.0.content.parts.0.text');
                        if (!is_string($rawText) || trim($rawText) === '') {
                            throw new RuntimeException('Respons AI kosong.');
                        }

                        $decoded = $this->decodeJsonSafely($rawText);
                        if (!is_array($decoded)) {
                            throw new RuntimeException('Format JSON respons AI tidak valid.');
                        }

                        $skor = max(0, min(100, (int) (isset($decoded['skor_pertumbuhan']) ? $decoded['skor_pertumbuhan'] : 50)));
                        $rawHealth = isset($decoded['tingkat_kesehatan']) ? $decoded['tingkat_kesehatan'] : 'Perlu Penajaman';
                        $kesehatan = in_array($rawHealth, ['Sangat Sehat', 'Perlu Penajaman', 'Kritis'], true)
                            ? $rawHealth
                            : 'Perlu Penajaman';
>>>>>>> 620c970 (perbaikan ai fitur)

                        $rekomendasi = [];
                        $rawRecs = isset($decoded['rekomendasi_utama']) && is_array($decoded['rekomendasi_utama'])
                            ? $decoded['rekomendasi_utama']
                            : [];

                        foreach ($rawRecs as $row) {
                            if (!is_array($row)) {
                                continue;
                            }
                            $rekomendasi[] = [
                                'judul'         => (string) (isset($row['judul']) ? $row['judul'] : 'Optimasi Bisnis'),
                                'fokus_area'    => (string) (isset($row['fokus_area']) ? $row['fokus_area'] : 'Margin & HPP'),
                                'prioritas'     => (string) (isset($row['prioritas']) ? $row['prioritas'] : 'Sedang'),
                                'bukti_data'    => (string) (isset($row['bukti_data']) ? $row['bukti_data'] : ''),
                                'langkah_aksi'  => (string) (isset($row['langkah_aksi']) ? $row['langkah_aksi'] : ''),
                                'target_dampak' => (string) (isset($row['target_dampak']) ? $row['target_dampak'] : ''),
                            ];
                        }

                        $result = [
                            'ringkasan_eksekutif' => (string) (isset($decoded['ringkasan_eksekutif']) ? $decoded['ringkasan_eksekutif'] : ''),
                            'tingkat_kesehatan'   => $kesehatan,
                            'skor_pertumbuhan'    => $skor,
                            'kekuatan_utama'      => array_values(array_map('strval', isset($decoded['kekuatan_utama']) && is_array($decoded['kekuatan_utama']) ? $decoded['kekuatan_utama'] : [])),
                            'risiko_kebocoran'    => array_values(array_map('strval', isset($decoded['risiko_kebocoran']) && is_array($decoded['risiko_kebocoran']) ? $decoded['risiko_kebocoran'] : [])),
                            'rekomendasi_utama'   => $rekomendasi,
                            'fokus_bulan_depan'   => (string) (isset($decoded['fokus_bulan_depan']) ? $decoded['fokus_bulan_depan'] : ''),
                            'model'               => $model,
                            'mode_label'          => 'AI Gratis (Gemini API)',
                            'notice'              => $model !== $primaryModel
                                ? 'Model utama (' . $primaryModel . ') sedang padat, hasil dihasilkan menggunakan model cadangan ' . $model . '.'
                                : null,
                            'generated_at'        => now()->toDateTimeString(),
                            'from_cache'          => false,
                        ];

                        Cache::put($cacheKey, $result, now()->addHours(4));
                        return $result;
                    }

                    $apiMsg    = data_get($response->json(), 'error.message', 'Gagal menghubungi Gemini API.');
                    $lastError = $apiMsg ?: ('HTTP ' . $status);

                    if ($status !== 429) {
                        $allRateLimited = false;
                    }

                    if (in_array($status, [429, 503], true)) {
                        Log::warning("AnalyticsAiAdvisor {$model} sibuk (HTTP {$status}, attempt {$attempt}): {$lastError}");
                        if ($attempt < 2) {
                            usleep(400000); // jeda 0.4 detik sebelum retry
                            continue;
                        }
                    } else {
                        // Error non-sementara (404/400/dll), langsung pindah ke model berikutnya
                        Log::warning("AnalyticsAiAdvisor {$model} gagal (HTTP {$status}): {$lastError}");
                        break;
                    }
                } catch (Throwable $e) {
                    $allRateLimited = false;
                    $lastError      = $e->getMessage();
                    Log::warning("AnalyticsAiAdvisor exception {$model} (attempt {$attempt}): {$lastError}");
                    if ($attempt < 2) {
                        usleep(300000);
                    }
                }
            }
<<<<<<< HEAD

            $result = [
                'ringkasan_eksekutif' => (string) (isset($decoded['ringkasan_eksekutif']) ? $decoded['ringkasan_eksekutif'] : ''),
                'tingkat_kesehatan'   => $kesehatan,
                'skor_pertumbuhan'    => $skor,
                'kekuatan_utama'      => array_values(array_map('strval', isset($decoded['kekuatan_utama']) && is_array($decoded['kekuatan_utama']) ? $decoded['kekuatan_utama'] : [])),
                'risiko_kebocoran'    => array_values(array_map('strval', isset($decoded['risiko_kebocoran']) && is_array($decoded['risiko_kebocoran']) ? $decoded['risiko_kebocoran'] : [])),
                'rekomendasi_utama'   => $rekomendasi,
                'fokus_bulan_depan'   => (string) (isset($decoded['fokus_bulan_depan']) ? $decoded['fokus_bulan_depan'] : ''),
                'model'               => $model,
                'mode_label'          => 'AI Gratis (Gemini API)',
                'notice'              => null,
                'generated_at'        => now()->toDateTimeString(),
                'from_cache'          => false,
            ];

            Cache::put($cacheKey, $result, now()->addHours(4));
            return $result;
        } catch (Throwable $e) {
            $fallback = $this->buildFallbackAnalysis(
                $dashboardPayload,
                $days,
                $year,
                'Mode cadangan aktif (' . $e->getMessage() . '). Analisis tetap dihitung langsung dari data Anda.'
            );
            Cache::put($cacheKey, $fallback, now()->addMinutes(2));
            return $fallback;
=======
>>>>>>> 620c970 (perbaikan ai fitur)
        }

        $notice = $allRateLimited
            ? 'Batas kuota gratis per menit/hari tercapai — menampilkan analisis cadangan dari data aktual.'
            : 'Mode cadangan aktif (' . $lastError . '). Analisis tetap dihitung langsung dari data Anda.';

        $fallback = $this->buildFallbackAnalysis($dashboardPayload, $days, $year, $notice);
        Cache::put($cacheKey, $fallback, now()->addMinutes($allRateLimited ? 30 : 10));
        return $fallback;
    }

    private function decodeJsonSafely($text)
    {
        if (!is_string($text) || trim($text) === '') {
            return null;
        }
        $clean = trim($text);
        $clean = preg_replace('/^```json\s*/i', '', $clean);$clean = preg_replace('/\s*```$/', '', $clean);
        $decoded = json_decode(trim($clean), true);
        return is_array($decoded) ? $decoded : null;
    }

    private function postJson($url, array $payload, $timeout = 12)
    {
        $ch = curl_init($url);
        $jsonPayload = json_encode($payload, JSON_UNESCAPED_UNICODE);

        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'Accept: application/json',
            ],
            CURLOPT_POSTFIELDS     => $jsonPayload,
            CURLOPT_TIMEOUT        => (int) $timeout,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,
        ]);

        $rawBody = curl_exec($ch);
        $curlErr = curl_error($ch);
        $status  = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($rawBody === false) {
            throw new RuntimeException('Koneksi ke Gemini API gagal: ' . $curlErr);
        }

        $decoded = json_decode($rawBody, true);

        return [
            'status' => $status,
            'body'   => is_array($decoded) ? $decoded : [],
        ];
    }

    private function buildFallbackAnalysis($payload, $days, $year, $notice)
    {
        $payload    = is_array($payload) ? $payload : [];
        $kpi        = isset($payload['kpi']) && is_array($payload['kpi']) ? $payload['kpi'] : [];
        $growth     = isset($payload['growth_metrics']) && is_array($payload['growth_metrics']) ? $payload['growth_metrics'] : [];
        $ratios     = isset($growth['ratios']) && is_array($growth['ratios']) ? $growth['ratios'] : [];
        $topProd    = isset($payload['top_products'][0]) && is_array($payload['top_products'][0]) ? $payload['top_products'][0] : null;
        $peakHours  = isset($payload['peak_hours']) && is_array($payload['peak_hours']) ? $payload['peak_hours'] : [];
        $lowStocks  = isset($payload['low_stocks']) && is_array($payload['low_stocks']) ? $payload['low_stocks'] : [];
        $lowRetail  = isset($payload['low_retail_products']) && is_array($payload['low_retail_products']) ? $payload['low_retail_products'] : [];

        $netSales     = (float) (isset($kpi['net_sales']) ? $kpi['net_sales'] : 0);
        $grossProfit  = (float) (isset($kpi['gross_profit']) ? $kpi['gross_profit'] : 0);
        $margin       = (float) (isset($kpi['margin_percent']) ? $kpi['margin_percent'] : 0);
        $salesGrowth  = (float) (isset($kpi['net_sales_growth']) ? $kpi['net_sales_growth'] : 0);
        $profitGrowth = (float) (isset($kpi['profit_growth']) ? $kpi['profit_growth'] : 0);
        $hppVal       = (float) (isset($kpi['hpp']) ? $kpi['hpp'] : 0);
        $hppRatio     = (float) (isset($ratios['hpp_to_sales_percent']) ? $ratios['hpp_to_sales_percent'] : ($netSales > 0 ? round(($hppVal / $netSales) * 100, 1) : 0));
        $stockRatio   = (float) (isset($ratios['stock_to_sales_ratio']) ? $ratios['stock_to_sales_ratio'] : 0);
        $lowCount     = count($lowStocks) + count($lowRetail);

        $topPeak = null;
        foreach ($peakHours as $ph) {
            if (!is_array($ph)) {
                continue;
            }
            if (!$topPeak || (int) (isset($ph['count']) ? $ph['count'] : 0) > (int) (isset($topPeak['count']) ? $topPeak['count'] : 0)) {
                $topPeak = $ph;
            }
        }

        $score = 50;
        if ($salesGrowth > 0) $score += 12;
        if ($profitGrowth > 0) $score += 15;
        if ($margin >= 30) $score += 13;
        if ($hppRatio > 0 && $hppRatio <= 65) $score += 5;
        if ($lowCount === 0) $score += 5;
        $score = max(10, min(100, $score));

        $health = 'Perlu Penajaman';
        if ($score >= 75 && $margin >= 30) {
            $health = 'Sangat Sehat';
        } elseif ($score < 45 || $grossProfit < 0) {
            $health = 'Kritis';
        }

        $strengths = [];
        if ($topProd) {
            $strengths[] = 'Item terlaris ' . (isset($topProd['title']) ? $topProd['title'] : 'Item')
                . ' menghasilkan omzet Rp ' . number_format((float) (isset($topProd['revenue']) ? $topProd['revenue'] : 0), 0, ',', '.')
                . ' dan laba Rp ' . number_format((float) (isset($topProd['profit']) ? $topProd['profit'] : 0), 0, ',', '.');
        }
        $strengths[] = 'Margin periode ' . $days . ' hari berada di ' . $margin . '% dengan penjualan bersih Rp ' . number_format($netSales, 0, ',', '.');
        if ($topPeak && (int) (isset($topPeak['count']) ? $topPeak['count'] : 0) > 0) {
            $jamStr = str_pad((string) ((int) (isset($topPeak['hour']) ? $topPeak['hour'] : 0)), 2, '0', STR_PAD_LEFT) . ':00';
            $strengths[] = 'Jam transaksi terpadat terjadi sekitar pukul ' . $jamStr . ' (' . $topPeak['count'] . ' transaksi)';
        }

        $risks = [];
        if ($hppRatio > 65) {
            $risks[] = 'Rasio HPP terhadap omzet mencapai ' . $hppRatio . '% (melebihi batas aman 65%)';
        }
        if ($lowCount > 0) {
            $risks[] = 'Terdapat ' . $lowCount . ' item stok kritis/menipis yang berpotensi menghambat penjualan';
        }
        if ($stockRatio > 1.2) {
            $risks[] = 'Rasio stok terhadap penjualan ' . $stockRatio . 'x menunjukkan modal cukup tertahan di persediaan';
        }
        if (empty($risks)) {
            $risks[] = 'Pertahankan konsistensi margin ' . $margin . '% agar tidak tergerus promo atau kenaikan harga bahan';
        }

        $recommendations = [
            [
                'judul'         => 'Jaga Ketersediaan Stok Kritis & Item Terlaris',
                'fokus_area'    => 'Stok & Modal',
                'prioritas'     => $lowCount > 0 ? 'Tinggi' : 'Sedang',
                'bukti_data'    => $lowCount > 0
                    ? $lowCount . ' bahan baku/produk retail berada pada level stok menipis, dengan rasio stok/penjualan ' . $stockRatio . 'x.'
                    : 'Rasio stok terhadap penjualan saat ini ' . $stockRatio . 'x.',
                'langkah_aksi'  => 'Prioritaskan restock item stok kritis dan produk terlaris sebelum jam sibuk agar tidak kehilangan transaksi.',
                'target_dampak' => 'Menghindari kehilangan omzet akibat stockout dan menjaga perputaran modal tetap sehat.',
            ],
            [
                'judul'         => 'Pertajam Margin & Efisiensi HPP',
                'fokus_area'    => 'Margin & HPP',
                'prioritas'     => $margin < 30 ? 'Tinggi' : 'Sedang',
                'bukti_data'    => 'Net margin saat ini ' . $margin . '% (target sehat >= 30%) dengan rasio HPP ' . $hppRatio . '%.',
                'langkah_aksi'  => 'Tinjau harga jual dan biaya HPP pada produk/bahan dengan margin tipis serta dorong item bermargin tinggi.',
                'target_dampak' => 'Meningkatkan net profit tanpa bergantung penuh pada lonjakan volume.',
            ],
        ];

        return [
            'ringkasan_eksekutif' => 'Pada periode ' . $days . ' hari (tahun ' . $year . '), penjualan bersih Rp ' . number_format($netSales, 0, ',', '.')
                . ' menghasilkan net profit Rp ' . number_format($grossProfit, 0, ',', '.') . ' (margin ' . $margin . '%).',
            'tingkat_kesehatan'   => $health,
            'skor_pertumbuhan'    => $score,
            'kekuatan_utama'      => $strengths,
            'risiko_kebocoran'    => $risks,
            'rekomendasi_utama'   => $recommendations,
            'fokus_bulan_depan'   => 'Fokus pada perlindungan margin >= 30%, pengamanan stok kritis, dan penguatan produk/jam ramai terbaik.',
            'model'               => config('services.gemini.free_model', 'gemini-4-hydrogen'),
            'mode_label'          => 'Analisis Data Lokal',
            'notice'              => $notice,
            'generated_at'        => now()->toDateTimeString(),
            'from_cache'          => false,
        ];
    }
}
