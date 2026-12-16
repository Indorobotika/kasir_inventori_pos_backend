<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;
use Illuminate\Support\Facades\Mail;

class OrderCheckoutController extends Controller
{
    /**
     * Bersihkan cache katalog produk dan bahan baku agar stok selalu konsisten.
     */
    private function clearInventoryCache()
    {
        $keys = [
            'products_all_all',
            'products_all_retail',
            'products_all_resep',
            'products_all_recipe',
            'raw_materials_all',
        ];

        foreach ($keys as $key) {
            Cache::forget($key);
        }
    }

    /**
     * Deteksi tabel cashflow kasir yang tersedia di database.
     *
     * @return string|null
     */
    private function resolveCashflowTable()
    {
        $candidates = [
            'cashflows',
            'cash_flows',
            'cashier_cashflows',
            'cashier_transactions',
            'kasir_cashflows',
        ];

        foreach ($candidates as $table) {
            if (Schema::hasTable($table)) {
                return $table;
            }
        }

        return null;
    }

    /**
     * Hitung nominal uang riil bersih order setelah potongan tax dan platform fee,
     * mengikuti pola perhitungan kasir.
     *
     * @param object|array $order
     * @param Request|null $request
     * @return array ['gross' => float, 'tax' => float, 'platform_fee' => float, 'net' => float]
     */
    public function calculateCleanOrderAmount($order, Request $request = null)
    {
        $orderArr = is_object($order) ? (array) $order : (array) $order;

        $subtotal = (float) ($orderArr['subtotal'] ?? 0);
        $shipping = (float) ($orderArr['shipping_cost'] ?? 0);
        $gross = (float) ($orderArr['total_amount'] ?? ($orderArr['total_bill'] ?? ($subtotal + $shipping)));
        if ($gross <= 0 && ($subtotal > 0 || $shipping > 0)) {
            $gross = $subtotal + $shipping;
        }

        // Ambil nominal tax (PPN) dari order, request, atau company_profiles / settings
        $tax = 0.0;
        foreach (['tax_amount', 'tax', 'ppn_amount', 'ppn'] as $taxCol) {
            if (array_key_exists($taxCol, $orderArr) && $orderArr[$taxCol] !== null && (float) $orderArr[$taxCol] > 0) {
                $tax = (float) $orderArr[$taxCol];
                break;
            }
        }

        if ($tax <= 0 && $request) {
            if ($request->filled('tax_amount')) {
                $tax = (float) $request->input('tax_amount');
            } elseif ($request->filled('tax_percent') && (float) $request->input('tax_percent') > 0) {
                $taxBase = $subtotal > 0 ? $subtotal : $gross;
                $tax = round(($taxBase * (float) $request->input('tax_percent')) / 100, 2);
            }
        }

        if ($tax <= 0) {
            $company = Schema::hasTable('company_profiles')
                ? DB::table('company_profiles')->orderBy('id', 'asc')->first()
                : null;
            if ($company) {
                foreach (['tax_percent', 'ppn_percent', 'tax_rate'] as $rateCol) {
                    if (isset($company->$rateCol) && (float) $company->$rateCol > 0) {
                        $taxBase = $subtotal > 0 ? $subtotal : $gross;
                        $tax = round(($taxBase * (float) $company->$rateCol) / 100, 2);
                        break;
                    }
                }
            }
        }

        // Ambil potongan biaya platform / admin / marketplace
        $platformFee = 0.0;
        foreach ([
            'platform_fee',
            'platform_amount',
            'platform_deduction',
            'admin_fee',
            'service_fee',
            'marketplace_fee',
        ] as $platCol) {
            if (array_key_exists($platCol, $orderArr) && $orderArr[$platCol] !== null && (float) $orderArr[$platCol] > 0) {
                $platformFee = (float) $orderArr[$platCol];
                break;
            }
        }

        if ($platformFee <= 0 && $request) {
            if ($request->filled('platform_fee')) {
                $platformFee = (float) $request->input('platform_fee');
            } elseif ($request->filled('platform_percent') && (float) $request->input('platform_percent') > 0) {
                $platBase = $gross > 0 ? $gross : $subtotal;
                $platformFee = round(($platBase * (float) $request->input('platform_percent')) / 100, 2);
            }
        }

        if ($platformFee <= 0 && Schema::hasTable('company_profiles')) {
            $company = DB::table('company_profiles')->orderBy('id', 'asc')->first();
            if ($company) {
                foreach (['platform_fee', 'default_platform_fee', 'admin_fee'] as $platCfgCol) {
                    if (isset($company->$platCfgCol) && (float) $company->$platCfgCol > 0) {
                        $platformFee = (float) $company->$platCfgCol;
                        break;
                    }
                }
                if ($platformFee <= 0) {
                    foreach (['platform_percent', 'platform_fee_percent'] as $platPctCol) {
                        if (isset($company->$platPctCol) && (float) $company->$platPctCol > 0) {
                            $platBase = $gross > 0 ? $gross : $subtotal;
                            $platformFee = round(($platBase * (float) $company->$platPctCol) / 100, 2);
                            break;
                        }
                    }
                }
            }
        }

        $gross = max(0.0, round($gross, 2));
        $tax = max(0.0, round($tax, 2));
        $platformFee = max(0.0, round($platformFee, 2));
        $net = max(0.0, round($gross - $tax - $platformFee, 2));

        return [
            'gross'        => $gross,
            'tax'          => $tax,
            'platform_fee' => $platformFee,
            'net'          => $net,
        ];
    }

    /**
     * Catat pemasukan bersih (setelah tax & platform) ke cashflow kasir
     * HANYA untuk pesanan yang sudah berstatus selesai ('completed').
     *
     * @param object $order
     * @param Request|null $request
     * @return array
     */
    public function recordCompletedOrderCashflow($order, Request $request = null)
    {
        $status = strtolower(trim((string) ($order->order_status ?? '')));
        if ($status !== 'completed') {
            return ['recorded' => false, 'breakdown' => null];
        }

        $table = $this->resolveCashflowTable();
        if (!$table) {
            return ['recorded' => false, 'breakdown' => null];
        }

        $calc = $this->calculateCleanOrderAmount($order, $request);
        $orderCode = (string) ($order->order_code ?? ('ORDER-' . ($order->id ?? '')));

        // Hindari duplikasi pencatatan untuk order yang sama
        $existingQuery = DB::table($table);
        $hasFilter = false;
        if (Schema::hasColumn($table, 'reference_code')) {
            $existingQuery->where('reference_code', $orderCode);
            $hasFilter = true;
        }
        if ($hasFilter && Schema::hasColumn($table, 'category')) {
            $existingQuery->where('category', 'Penjualan E-Commerce Selesai');
        } elseif (Schema::hasColumn($table, 'description')) {
            $existingQuery->where('description', 'like', '%' . $orderCode . '%');
            $hasFilter = true;
        }

        if ($hasFilter && $existingQuery->exists()) {
            return ['recorded' => false, 'breakdown' => $calc];
        }

        $row = [];
        if (Schema::hasColumn($table, 'user_id')) {
            $row['user_id'] = auth()->id() ?? ($order->user_id ?? null);
        }
        if (Schema::hasColumn($table, 'type')) {
            $row['type'] = 'IN';
        } elseif (Schema::hasColumn($table, 'flow_type')) {
            $row['flow_type'] = 'in';
        }
        if (Schema::hasColumn($table, 'category')) {
            $row['category'] = 'Penjualan E-Commerce Selesai';
        }
        foreach (['amount', 'nominal', 'net_amount'] as $amtCol) {
            if (Schema::hasColumn($table, $amtCol)) {
                $row[$amtCol] = $calc['net'];
                break;
            }
        }
        if (Schema::hasColumn($table, 'tax_amount')) {
            $row['tax_amount'] = $calc['tax'];
        }
        if (Schema::hasColumn($table, 'platform_fee')) {
            $row['platform_fee'] = $calc['platform_fee'];
        }
        if (Schema::hasColumn($table, 'reference_code')) {
            $row['reference_code'] = $orderCode;
        }
        foreach (['description', 'notes', 'keterangan'] as $descCol) {
            if (Schema::hasColumn($table, $descCol)) {
                $row[$descCol] = sprintf(
                    'Pendapatan Bersih Order Selesai #%s (Tax: %s, Platform: %s)',
                    $orderCode,
                    number_format($calc['tax'], 0, ',', '.'),
                    number_format($calc['platform_fee'], 0, ',', '.')
                );
                break;
            }
        }
        foreach (['transaction_date', 'tanggal'] as $dateCol) {
            if (Schema::hasColumn($table, $dateCol)) {
                $row[$dateCol] = now()->toDateString();
                break;
            }
        }
        if (Schema::hasColumn($table, 'created_at')) {
            $row['created_at'] = now();
        }
        if (Schema::hasColumn($table, 'updated_at')) {
            $row['updated_at'] = now();
        }

        if (empty($row)) {
            return ['recorded' => false, 'breakdown' => $calc];
        }

        DB::table($table)->insert($row);

        return ['recorded' => true, 'breakdown' => $calc];
    }

    /**
     * Kembalikan / hapus dampak cashflow kasir saat order yang sudah selesai dibatalkan,
     * mengikuti pola pembatalan kasir.
     *
     * @param object $order
     * @return bool
     */
    private function revertCompletedOrderCashflow($order)
    {
        $table = $this->resolveCashflowTable();
        if (!$table) {
            return false;
        }

        $orderCode = (string) ($order->order_code ?? '');
        if ($orderCode === '') {
            return false;
        }

        $deleted = 0;
        if (Schema::hasColumn($table, 'reference_code')) {
            $deleted += DB::table($table)->where('reference_code', $orderCode)->delete();
        }
        if ($deleted === 0 && Schema::hasColumn($table, 'description')) {
            $deleted += DB::table($table)->where('description', 'like', '%' . $orderCode . '%')->delete();
        }

        return $deleted > 0;
    }

    /**
     * Validasi file bukti pembayaran secara ketat (ukuran, MIME aktual, dan pemetaan ekstensi aman)
     * Kompatibel dengan PHP 7.3.
     *
     * @param \Illuminate\Http\UploadedFile $file
     * @param int $maxKb
     * @return array ['ok' => bool, 'ext' => string|null, 'message' => string|null]
     */
    private function validatePaymentProofFile($file, $maxKb = 5120)
    {
        $allowedMimes = [
            'image/jpeg' => 'jpg',
            'image/jpg' => 'jpg',
            'image/pjpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'application/pdf' => 'pdf',
        ];

        $validator = Validator::make(
            ['file' => $file],
            [
                'file' => [
                    'required',
                    'file',
                    'max:' . (int) $maxKb,
                    'mimetypes:image/jpeg,image/pjpeg,image/png,image/webp,application/pdf',
                ],
            ]
        );

        if ($validator->fails()) {
            $maxMb = round(((int) $maxKb) / 1024, 1);
            return [
                'ok' => false,
                'ext' => null,
                'message' => 'Bukti transfer tidak valid. Gunakan format JPG, PNG, WEBP, atau PDF maksimal ' . $maxMb . ' MB.',
            ];
        }

        $detectedMime = (string) $file->getMimeType();
        if (function_exists('finfo_open') && is_file($file->getRealPath())) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            if ($finfo !== false) {
                $realMime = finfo_file($finfo, $file->getRealPath());
                finfo_close($finfo);
                if (is_string($realMime) && $realMime !== '') {
                    $detectedMime = $realMime;
                }
            }
        }

        $detectedMime = strtolower(trim($detectedMime));
        if (!isset($allowedMimes[$detectedMime])) {
            return [
                'ok' => false,
                'ext' => null,
                'message' => 'Tipe konten bukti transfer (' . ($detectedMime ?: 'unknown') . ') tidak diizinkan.',
            ];
        }

        return [
            'ok' => true,
            'ext' => $allowedMimes[$detectedMime],
            'message' => null,
        ];
    }

    private function resolveAllowedProductTypeSnapshot($desiredType)
    {
        $cleanType = strtolower(trim((string) $desiredType));
        if ($cleanType === '') {
            $cleanType = 'retail';
        }

        try {
            if (Schema::hasTable('ecommerce_order_items') && Schema::hasColumn('ecommerce_order_items', 'product_type_snapshot')) {
                $col = DB::selectOne("SHOW COLUMNS FROM `ecommerce_order_items` LIKE 'product_type_snapshot'");
                $colType = strtolower((string) ($col->Type ?? ''));

                if (strpos($colType, 'enum(') === 0 && preg_match_all("/'([^']+)'/", $colType, $matches)) {
                    $allowedEnum = array_map('strtolower', $matches[1] ?? []);
                    if (in_array($cleanType, $allowedEnum, true)) {
                        return $cleanType;
                    }
                    if ($cleanType === 'raw_material' && in_array('retail', $allowedEnum, true)) {
                        return 'retail';
                    }
                    return $allowedEnum[0] ?? 'retail';
                }
            }
        } catch (Throwable $e) {
            Log::warning('Gagal memeriksa tipe kolom product_type_snapshot: ' . $e->getMessage());
        }

        return $cleanType === 'raw_material' ? 'retail' : $cleanType;
    }

    private function getAppSubfolderBaseUrl(Request $request)
{
    $appUrl = trim((string) config('app.url'));
    $appUrlPath = '';
    if ($appUrl !== '') {
        $parsedPath = parse_url($appUrl, PHP_URL_PATH);
        if (is_string($parsedPath) && $parsedPath !== '' && $parsedPath !== '/') {
            $appUrlPath = rtrim($parsedPath, '/');
        }
    }

    $scriptName = str_replace('\\', '/', (string) $request->server('SCRIPT_NAME', ''));
    $requestUri = str_replace('\\', '/', (string) $request->server('REQUEST_URI', ''));

    $basePath = '';
    if ($scriptName !== '' && preg_match('#^(.*?)/index\.php$#i', $scriptName, $m)) {
        $basePath = rtrim($m[1], '/');
    } elseif ($requestUri !== '') {
        $uriPath = (string) parse_url($requestUri, PHP_URL_PATH);
        if ($uriPath !== '' && preg_match('#^(.*?)/api(?:/|$)#i', $uriPath, $m)) {
            $basePath = rtrim($m[1], '/');
        }
    }

    if ($basePath === '' && $appUrlPath !== '') {
        $basePath = $appUrlPath;
    }

    $publicCandidate = public_path();
    $hasPublicDir = is_string($publicCandidate) && basename($publicCandidate) === 'public';
    if ($hasPublicDir && substr($basePath, -7) !== '/public') {
        $basePath = ($basePath === '' ? '' : $basePath) . '/public';
    }

    if ($appUrl !== '' && stripos($appUrl, 'http://localhost') !== 0 && stripos($appUrl, 'http://127.0.0.1') !== 0) {
        $scheme = parse_url($appUrl, PHP_URL_SCHEME);
        $host = parse_url($appUrl, PHP_URL_HOST);
        $port = parse_url($appUrl, PHP_URL_PORT);

        $hostBase = (is_string($scheme) && $scheme !== '' && is_string($host) && $host !== '')
            ? ($scheme . '://' . $host . (!empty($port) ? ':' . $port : ''))
            : '';

        if ($hostBase === '') {
            $hostBase = rtrim((string) $request->getSchemeAndHttpHost(), '/');
        }
    } else {
        $hostBase = rtrim((string) $request->getSchemeAndHttpHost(), '/');
        if ($hostBase === '' && $appUrl !== '') {
            $hostBase = rtrim($appUrl, '/');
        }
    }

    return rtrim($hostBase, '/') . $basePath;
}

    private function buildStorageUrl(Request $request, $relativePath)
    {
        $cleanPath = ltrim(str_replace('\\', '/', (string) $relativePath), '/');
        if ($cleanPath === '') {
            return null;
        }

        $rootUrl = $this->getAppSubfolderBaseUrl($request);
        return $rootUrl . '/storage/' . $cleanPath;
    }

    /**
     * @return array
     */
    private function getAllowedPublicStorageRoots()
    {
        $candidates = [
            public_path('storage'),
            base_path('../public_html/storage'),
        ];

        $roots = [];
        foreach ($candidates as $dir) {
            if (!is_string($dir) || $dir === '') {
                continue;
            }
            if (!is_dir($dir)) {
                if (!@mkdir($dir, 0775, true) && !is_dir($dir)) {
                    Log::warning('Gagal membuat direktori storage mirror: ' . $dir);
                    continue;
                }
            }
            $realRoot = realpath($dir);
            if ($realRoot !== false) {
                $roots[] = rtrim($realRoot, '/\\');
            }
        }

        return array_values(array_unique($roots));
    }

    /**
     * @param string $rootReal
     * @param string $targetPath
     * @return string|null
     */
    private function resolveSafeTargetPath($rootReal, $targetPath)
    {
        $normRoot = rtrim(str_replace('\\', '/', $rootReal), '/') . '/';
        $normTarget = str_replace('\\', '/', $targetPath);

        $parentDir = dirname($normTarget);
        $realParent = realpath($parentDir);
        if ($realParent === false) {
            return null;
        }

        $normRealParent = rtrim(str_replace('\\', '/', $realParent), '/') . '/';
        if (strpos($normRealParent, $normRoot) !== 0 && $normRealParent !== $normRoot) {
            return null;
        }

        return $normRealParent . basename($normTarget);
    }

    private function syncFileToPublicMirrors($relativePath)
    {
        $cleanPath = ltrim(str_replace('\\', '/', (string) $relativePath), '/');
        if ($cleanPath === '' || strpos($cleanPath, '..') !== false) {
            return;
        }

        $sourceFile = storage_path('app/public/' . $cleanPath);
        if (!is_file($sourceFile)) {
            return;
        }

        $roots = $this->getAllowedPublicStorageRoots();
        foreach ($roots as $rootReal) {
            $subDir = $rootReal . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, dirname($cleanPath));
            if (!is_dir($subDir)) {
                if (!@mkdir($subDir, 0775, true) && !is_dir($subDir)) {
                    Log::warning('Gagal membuat subfolder mirror: ' . $subDir);
                    continue;
                }
            }

            $safeDest = $this->resolveSafeTargetPath($rootReal, $subDir . DIRECTORY_SEPARATOR . basename($cleanPath));
            if ($safeDest === null) {
                Log::warning('Diblokir path mirror di luar root storage: ' . $subDir);
                continue;
            }

            if (!@copy($sourceFile, $safeDest)) {
                Log::warning('Gagal menyalin file ke mirror storage: ' . $safeDest);
            }
        }
    }

    private function deleteStoredMedia($urlOrPath)
    {
        $value = trim((string) $urlOrPath);
        if ($value === '') {
            return;
        }

        $pathOnly = parse_url($value, PHP_URL_PATH);
        $target = (is_string($pathOnly) && $pathOnly !== '') ? $pathOnly : $value;

        $pos = strpos($target, '/storage/');
        if ($pos === false) {
            return;
        }

        $relativePath = ltrim(str_replace('\\', '/', substr($target, $pos + strlen('/storage/'))), '/');
        if ($relativePath === '' || strpos($relativePath, '..') !== false) {
            return;
        }

        if (Storage::disk('public')->exists($relativePath)) {
            if (!Storage::disk('public')->delete($relativePath)) {
                Log::warning('Gagal menghapus bukti transfer lama dari disk public: ' . $relativePath);
            }
        }

        $roots = $this->getAllowedPublicStorageRoots();
        foreach ($roots as $rootReal) {
            $candidate = $rootReal . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
            $safeFile = $this->resolveSafeTargetPath($rootReal, $candidate);
            if ($safeFile !== null && is_file($safeFile)) {
                if (!@unlink($safeFile)) {
                    Log::warning('Gagal menghapus file bukti transfer mirror: ' . $safeFile);
                }
            }
        }
    }

    public function createOrder(Request $request)
    {
        $customerName = trim((string) $request->input('customer_name', ''));
        $customerPhone = trim((string) $request->input('customer_phone', ''));
        $customerEmail = trim((string) $request->input('customer_email', ''));
        $shippingAddress = trim((string) $request->input('shipping_address', ''));
        $notes = trim((string) $request->input('notes', ''));
        $items = $request->input('items', []);

        if ($customerName === '' || $customerPhone === '' || $customerEmail === '' || $shippingAddress === '') {
            return response()->json([
                'status' => 'error',
                'message' => 'Nama, nomor WhatsApp, email, dan alamat pengiriman wajib diisi.',
            ], 422);
        }

        if (!filter_var($customerEmail, FILTER_VALIDATE_EMAIL)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Format email pelanggan tidak valid.',
            ], 422);
        }

        if (!is_array($items) || count($items) === 0) {
            return response()->json([
                'status' => 'error',
                'message' => 'Keranjang pesanan masih kosong.',
            ], 422);
        }

        try {
            $company = DB::table('company_profiles')->orderBy('id', 'asc')->first();
            $shippingCost = $company ? max(0, (float) ($company->default_shipping_cost ?? 0)) : 0.0;

            $hasOrderItemRawMaterialId = Schema::hasTable('ecommerce_order_items')
                && Schema::hasColumn('ecommerce_order_items', 'raw_material_id');

            $orderItemProductIdNullable = false;
            if (Schema::hasTable('ecommerce_order_items') && Schema::hasColumn('ecommerce_order_items', 'product_id')) {
                $col = DB::selectOne("SHOW COLUMNS FROM `ecommerce_order_items` LIKE 'product_id'");
                if ($col && isset($col->Null) && strtoupper((string) $col->Null) === 'YES') {
                    $orderItemProductIdNullable = true;
                }
            }

            $result = DB::transaction(function () use (
                $request,
                $customerName,
                $customerPhone,
                $customerEmail,
                $shippingAddress,
                $shippingCost,
                $notes,
                $items,
                $hasOrderItemRawMaterialId,
                $orderItemProductIdNullable
            ) {
                $subtotal = 0.0;
                $preparedItems = [];

                foreach ($items as $item) {
                    $rawIdStr = isset($item['id']) ? (string) $item['id'] : '';
                    $rawId = (int) ($item['product_id'] ?? (is_numeric($rawIdStr) ? $rawIdStr : 0));
                    $rawMaterialId = (int) ($item['raw_material_id'] ?? (strpos($rawIdStr, 'rm_') === 0 ? str_replace('rm_', '', $rawIdStr) : 0));
                    $sourceType = strtolower(trim((string) ($item['source_type'] ?? ($item['product_type'] ?? ''))));
                    $qty = (float) ($item['qty'] ?? ($item['quantity'] ?? 0));

                    if ($qty <= 0 || ($rawId <= 0 && $rawMaterialId <= 0)) {
                        throw new RuntimeException('Data item pesanan tidak valid.');
                    }

                    $isRawMaterial = in_array($sourceType, ['raw_material', 'bahan_baku'], true)
                        || $rawMaterialId > 0
                        || strpos($rawIdStr, 'rm_') === 0;

                    if ($isRawMaterial) {
                        $rmId = $rawMaterialId > 0 ? $rawMaterialId : $rawId;
                        $rm = DB::table('raw_materials')->where('id', $rmId)->lockForUpdate()->first();
                        if (!$rm) {
                            throw new RuntimeException("Bahan baku ID #{$rmId} tidak ditemukan.");
                        }

                        $rmTitle = $rm->name ?? ($rm->title ?? 'Bahan Baku');
                        if (isset($rm->is_sellable) && !$rm->is_sellable) {
                            throw new RuntimeException("Bahan baku '{$rmTitle}' sedang tidak aktif dijual.");
                        }

                        $unitPrice = (float) (($rm->sell_price ?? 0) > 0
                            ? $rm->sell_price
                            : (($rm->price ?? 0) > 0 ? $rm->price : ($item['price'] ?? ($rm->cost_price ?? 0))));
                        $costPrice = (float) ($rm->cost_price ?? $unitPrice);
                        $currentStock = (float) ($rm->stock ?? 0);

                        if ($currentStock < $qty) {
                            throw new RuntimeException("Stok bahan baku '{$rmTitle}' tidak mencukupi (Butuh: {$qty}, Tersedia: {$currentStock}).");
                        }

                        DB::table('raw_materials')
                            ->where('id', $rmId)
                            ->update(['stock' => DB::raw('stock - ' . $qty)]);

                        $lineSubtotal = $unitPrice * $qty;
                        $subtotal += $lineSubtotal;

                        $rowItem = [
                            'product_id' => $orderItemProductIdNullable ? null : 0,
                            'raw_material_id' => $hasOrderItemRawMaterialId ? $rmId : null,
                            'sku_snapshot' => 'RM-' . $rmId,
                            'title_snapshot' => $rmTitle,
                            'unit_snapshot' => $rm->unit ?? 'pcs',
                            'product_type_snapshot' => $this->resolveAllowedProductTypeSnapshot('raw_material'),
                            'qty' => $qty,
                            'cost_price_snapshot' => $costPrice,
                            'unit_price' => $unitPrice,
                            'subtotal' => $lineSubtotal,
                        ];

                        $preparedItems[] = $rowItem;
                        continue;
                    }

                    $prod = DB::table('products')->where('id', $rawId)->lockForUpdate()->first();
                    if (!$prod) {
                        throw new RuntimeException("Produk ID #{$rawId} tidak ditemukan.");
                    }

                    $unitPrice = (float) $prod->price;
                    $unitCost = (float) ($prod->cost_price ?? 0);
                    $productType = strtolower(trim((string) ($prod->product_type ?? $prod->type ?? 'retail')));

                    if ($productType === 'retail') {
                        $currentStock = (float) ($prod->stock ?? 0);
                        if ($currentStock < $qty) {
                            throw new RuntimeException("Stok {$prod->title} tidak mencukupi (sisa {$currentStock}).");
                        }
                        DB::table('products')
                            ->where('id', $rawId)
                            ->update(['stock' => DB::raw('stock - ' . $qty)]);
                    } elseif ($productType === 'resep' || $productType === 'recipe') {
                        $unitCost = 0.0;
                        $recipes = DB::table('product_recipes as pr')
                            ->join('raw_materials as rm', 'rm.id', '=', 'pr.raw_material_id')
                            ->select('pr.raw_material_id', 'pr.qty_needed', 'rm.name', 'rm.stock', 'rm.cost_price')
                            ->where('pr.product_id', $rawId)
                            ->lockForUpdate()
                            ->get();

                        if ($recipes->count() === 0) {
                            throw new RuntimeException("Produk resep {$prod->title} tidak memiliki komponen bahan baku.");
                        }

                        foreach ($recipes as $rec) {
                            $needed = (float) $rec->qty_needed * $qty;
                            if ((float) $rec->stock < $needed) {
                                throw new RuntimeException("Bahan baku '{$rec->name}' untuk {$prod->title} tidak mencukupi (Butuh: {$needed}, Tersedia: {$rec->stock}).");
                            }
                            DB::table('raw_materials')
                                ->where('id', (int) $rec->raw_material_id)
                                ->update(['stock' => DB::raw('stock - ' . $needed)]);

                            $unitCost += ((float) ($rec->cost_price ?? 0) * (float) $rec->qty_needed);
                        }
                    }

                    $lineSubtotal = $unitPrice * $qty;
                    $subtotal += $lineSubtotal;

                    $rowItem = [
                        'product_id' => $rawId,
                        'raw_material_id' => $hasOrderItemRawMaterialId ? null : null,
                        'sku_snapshot' => $prod->sku,
                        'title_snapshot' => $prod->title,
                        'unit_snapshot' => $prod->unit,
                        'product_type_snapshot' => $this->resolveAllowedProductTypeSnapshot($productType),
                        'qty' => $qty,
                        'cost_price_snapshot' => $unitCost,
                        'unit_price' => $unitPrice,
                        'subtotal' => $lineSubtotal,
                    ];

                    $preparedItems[] = $rowItem;
                }

                $totalAmount = $subtotal + $shippingCost;
                $orderCode = 'EC-' . date('ymd') . '-' . strtoupper(Str::random(6));

                $calc = $this->calculateCleanOrderAmount([
                    'order_code' => $orderCode,
                    'subtotal' => $subtotal,
                    'shipping_cost' => $shippingCost,
                    'total_amount' => $totalAmount,
                ], $request);

                $orderInsert = [
                    'order_code' => $orderCode,
                    'customer_name' => $customerName,
                    'customer_phone' => $customerPhone,
                    'shipping_address' => $shippingAddress,
                    'notes' => $notes !== '' ? $notes : null,
                    'subtotal' => $subtotal,
                    'shipping_cost' => $shippingCost,
                    'total_amount' => $totalAmount,
                    'payment_method' => 'bank_transfer',
                    'payment_status' => 'pending_upload',
                    'order_status' => 'new',
                ];

                if (Schema::hasColumn('ecommerce_orders', 'customer_email')) {
                    $orderInsert['customer_email'] = $customerEmail;
                }
                if (Schema::hasColumn('ecommerce_orders', 'tax_amount')) {
                    $orderInsert['tax_amount'] = $calc['tax'];
                }
                if (Schema::hasColumn('ecommerce_orders', 'platform_fee')) {
                    $orderInsert['platform_fee'] = $calc['platform_fee'];
                }
                if (Schema::hasColumn('ecommerce_orders', 'net_amount')) {
                    $orderInsert['net_amount'] = $calc['net'];
                }

                $orderId = DB::table('ecommerce_orders')->insertGetId($orderInsert);

                foreach ($preparedItems as $pi) {
                    $insertRow = [
                        'ecommerce_order_id' => $orderId,
                        'product_id' => $pi['product_id'],
                        'sku_snapshot' => $pi['sku_snapshot'],
                        'title_snapshot' => $pi['title_snapshot'],
                        'unit_snapshot' => $pi['unit_snapshot'],
                        'product_type_snapshot' => $pi['product_type_snapshot'],
                        'qty' => $pi['qty'],
                        'cost_price_snapshot' => $pi['cost_price_snapshot'],
                        'unit_price' => $pi['unit_price'],
                        'subtotal' => $pi['subtotal'],
                    ];
                    if ($hasOrderItemRawMaterialId && array_key_exists('raw_material_id', $pi)) {
                        $insertRow['raw_material_id'] = $pi['raw_material_id'];
                    }
                    DB::table('ecommerce_order_items')->insert($insertRow);
                }

                $createdOrder = DB::table('ecommerce_orders')->where('id', $orderId)->first();
                return ['order' => $createdOrder, 'items' => $preparedItems];
            });

            $this->clearInventoryCache();

            $createdOrder = $result['order'];
            $createdItems = $result['items'];
            $ecommerceUrl = rtrim((string) config('app.ecommerce_url', 'https://indorobotika.com'), '/');
            $trackingUrl = $ecommerceUrl . '/tracking/' . urlencode((string) $createdOrder->order_code);
            $targetEmail = $customerEmail !== ''
                ? $customerEmail
                : (string) ($createdOrder->customer_email ?? '');

            $emailSent = false;
            if ($targetEmail !== '') {
                $bodyLines = [
                    "Halo {$createdOrder->customer_name},",
                    "",
                    "Pesanan Anda telah berhasil dibuat dengan detail berikut:",
                    "Kode Order : {$createdOrder->order_code}",
                    "Total Bayar: Rp " . number_format((float) $createdOrder->total_amount, 0, ',', '.'),
                    "Link Tracking Order: {$trackingUrl}",
                ];

                if (!empty($createdItems)) {
                    $bodyLines[] = "";
                    $bodyLines[] = "Detail Item:";
                    foreach ($createdItems as $pi) {
                        $title = $pi['title_snapshot'] ?? 'Item';
                        $qty = $pi['qty'] ?? 0;
                        $unit = $pi['unit_snapshot'] ?? '';
                        $bodyLines[] = "- {$title} ({$qty} {$unit})";
                    }
                }

                $bodyLines[] = "";
                $bodyLines[] = "Simpan kode order dan link di atas untuk memantau status pesanan Anda.";

                try {
                    Mail::raw(implode("\n", $bodyLines), function ($message) use ($targetEmail, $createdOrder) {
                        $message->to($targetEmail)
                            ->subject("Kode Order & Tracking Pesanan #{$createdOrder->order_code}");
                    });
                    $emailSent = true;
                } catch (Throwable $mailError) {
                    Log::error('Gagal mengirim email tracking order', [
                        'order_code' => $createdOrder->order_code,
                        'email' => $targetEmail,
                        'error' => $mailError->getMessage(),
                    ]);
                }
            }

            return response()->json([
                'status' => 'success',
                'message' => 'Pesanan berhasil dibuat.',
                'data' => $createdOrder,
                'tracking_url' => $trackingUrl,
                'email_sent' => $emailSent,
                'whatsapp_url' => $this->buildWhatsappUrl($createdOrder, $createdItems),
            ], 201);
        } catch (Throwable $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 400);
        }
    }

    /**
     * Cancel order: kembalikan stok bahan baku / produk jadi, dan jika pesanan
     * sudah berstatus selesai ('completed'), hapus/batalkan entri cashflow kasir
     * terkait nomor order tersebut.
     */
    public function cancelOrder(Request $request, $code)
{
    $orderCode = strtoupper(trim(urldecode((string) $code)));
    if ($orderCode === '') {
        return response()->json([
            'status' => 'error',
            'message' => 'Kode order wajib diisi.',
        ], 422);
    }

    $reason = trim((string) $request->input('reason', 'Dibatalkan'));
    if ($reason === '') {
        $reason = 'Dibatalkan';
    }

    try {
        $result = DB::transaction(function () use ($orderCode, $reason) {
            $order = DB::table('ecommerce_orders')
                ->where('order_code', $orderCode)
                ->lockForUpdate()
                ->first();

            if (!$order) {
                throw new \RuntimeException("Pesanan {$orderCode} tidak ditemukan.", 404);
            }

            $currentStatus = strtolower(trim((string) ($order->order_status ?? '')));
            if ($currentStatus === 'cancelled') {
                throw new \RuntimeException("Pesanan {$orderCode} sudah dibatalkan sebelumnya.", 422);
            }

            $items = DB::table('ecommerce_order_items')
                ->where('ecommerce_order_id', $order->id)
                ->get();

            $hasRmCol = Schema::hasColumn('ecommerce_order_items', 'raw_material_id');

            foreach ($items as $item) {
                $qty = (float) ($item->qty ?? 0);
                if ($qty <= 0) {
                    continue;
                }

                $rmId = $hasRmCol ? (int) ($item->raw_material_id ?? 0) : 0;
                $productId = (int) ($item->product_id ?? 0);
                $type = strtolower(trim((string) ($item->product_type_snapshot ?? 'retail')));
                $sku = strtoupper(trim((string) ($item->sku_snapshot ?? '')));

                // 1. Item raw material langsung
                if ($rmId > 0 || strpos($sku, 'RM-') === 0) {
                    $targetRmId = $rmId > 0 ? $rmId : (int) preg_replace('/\D/', '', substr($sku, 3));
                    if ($targetRmId > 0) {
                        $rmRow = DB::table('raw_materials')
                            ->where('id', $targetRmId)
                            ->lockForUpdate()
                            ->first();
                        if ($rmRow) {
                            DB::table('raw_materials')
                                ->where('id', $rmRow->id)
                                ->update(['stock' => DB::raw('COALESCE(stock, 0) + ' . $qty)]);
                        }
                    }
                    continue;
                }

                if ($productId <= 0) {
                    continue;
                }

                // 2. Produk berbasis resep / bahan baku
                if ($type === 'resep' || $type === 'recipe') {
                    $recipes = DB::table('product_recipes')
                        ->where('product_id', $productId)
                        ->get();

                    foreach ($recipes as $rec) {
                        $recRmId = (int) ($rec->raw_material_id ?? 0);
                        $restoreQty = (float) ($rec->qty_needed ?? 0) * $qty;
                        if ($restoreQty > 0 && $recRmId > 0) {
                            $rmRow = DB::table('raw_materials')
                                ->where('id', $recRmId)
                                ->lockForUpdate()
                                ->first();
                            if ($rmRow) {
                                DB::table('raw_materials')
                                    ->where('id', $rmRow->id)
                                    ->update(['stock' => DB::raw('COALESCE(stock, 0) + ' . $restoreQty)]);
                            }
                        }
                    }
                } else {
                    // 3. Produk retail / reguler
                    $prodRow = DB::table('products')
                        ->where('id', $productId)
                        ->lockForUpdate()
                        ->first();
                    if ($prodRow) {
                        DB::table('products')
                            ->where('id', $prodRow->id)
                            ->update(['stock' => DB::raw('COALESCE(stock, 0) + ' . $qty)]);
                    }
                }
            }

            // Hanya order yang sudah selesai ('completed') yang masuk cashflow
            $cashflowReverted = false;
            if ($currentStatus === 'completed') {
                $cashflowReverted = (bool) $this->revertCompletedOrderCashflow($order);
            }

            $currentPaymentStatus = strtolower(trim((string) ($order->payment_status ?? '')));
            $nextPaymentStatus = $currentPaymentStatus === 'paid' ? 'paid' : 'rejected';

            if (Schema::hasTable('ecommerce_orders') && Schema::hasColumn('ecommerce_orders', 'payment_status')) {
                try {
                    $col = DB::selectOne("SHOW COLUMNS FROM `ecommerce_orders` LIKE 'payment_status'");
                    $colType = strtolower((string) ($col->Type ?? ''));
                    if (strpos($colType, 'enum(') === 0 && preg_match_all("/'([^']+)'/", $colType, $matches)) {
                        $allowedEnum = array_map('strtolower', $matches[1] ?? []);
                        if (!in_array($nextPaymentStatus, $allowedEnum, true)) {
                            if (in_array('rejected', $allowedEnum, true)) {
                                $nextPaymentStatus = 'rejected';
                            } elseif ($currentPaymentStatus !== '' && in_array($currentPaymentStatus, $allowedEnum, true)) {
                                $nextPaymentStatus = $currentPaymentStatus;
                            } elseif (!empty($allowedEnum)) {
                                $nextPaymentStatus = $allowedEnum[0];
                            }
                        }
                    }
                } catch (\Throwable $e) {
                    // Pertahankan nilai fallback yang sudah ditentukan
                }
            }

            $updateOrder = [
                'order_status' => 'cancelled',
                'payment_status' => $nextPaymentStatus,
            ];
            if (Schema::hasColumn('ecommerce_orders', 'cancel_reason')) {
                $updateOrder['cancel_reason'] = $reason;
            }
            if (Schema::hasColumn('ecommerce_orders', 'updated_at')) {
                $updateOrder['updated_at'] = now();
            }

            DB::table('ecommerce_orders')
                ->where('id', $order->id)
                ->update($updateOrder);

            return [
                'order' => DB::table('ecommerce_orders')->where('id', $order->id)->first(),
                'cashflow_reverted' => $cashflowReverted,
            ];
        });

        $this->clearInventoryCache();

        return response()->json([
            'status' => 'success',
            'message' => $result['cashflow_reverted']
                ? 'Pesanan dibatalkan, stok dikembalikan, dan cashflow order selesai diperbarui.'
                : 'Pesanan dibatalkan dan stok berhasil dikembalikan.',
            'data' => $result['order'],
        ]);
    } catch (\RuntimeException $e) {
        $codeStatus = (int) $e->getCode();
        $httpCode = in_array($codeStatus, [404, 422], true) ? $codeStatus : 400;

        return response()->json([
            'status' => 'error',
            'message' => $e->getMessage(),
        ], $httpCode);
    } catch (\Throwable $e) {
        return response()->json([
            'status' => 'error',
            'message' => 'Gagal membatalkan pesanan: ' . $e->getMessage(),
        ], 500);
    }
}

    public function uploadPaymentProof(Request $request, $code)
{
    $orderCode = strtoupper(trim(urldecode((string) $code)));
    $order = DB::table('ecommerce_orders')->where('order_code', $orderCode)->first();
    if (!$order) {
        return response()->json(['status' => 'error', 'message' => 'Pesanan tidak ditemukan.'], 404);
    }

    if (!$request->hasFile('payment_proof')) {
        return response()->json(['status' => 'error', 'message' => 'File bukti transfer wajib diunggah.'], 422);
    }

    $check = $this->validatePaymentProofFile($request->file('payment_proof'), 5120);
    if (!$check['ok']) {
        return response()->json(['status' => 'error', 'message' => $check['message']], 422);
    }

    try {
        $file = $request->file('payment_proof');
        $safeCode = preg_replace('/[^A-Za-z0-9_-]/', '', $orderCode) ?: 'ORDER';
        $fileName = 'payment_proof_' . $safeCode . '_' . time() . '_' . Str::random(6) . '.' . $check['ext'];
        $newRelativePath = $file->storeAs('payment_proofs', $fileName, 'public');

        if (!is_string($newRelativePath) || $newRelativePath === '') {
            throw new \RuntimeException('File gagal disimpan ke storage publik.');
        }

        $this->syncFileToPublicMirrors($newRelativePath);
        $proofUrl = $this->buildStorageUrl($request, $newRelativePath);

        DB::transaction(function () use ($order, $proofUrl) {
            $current = DB::table('ecommerce_orders')->where('id', $order->id)->lockForUpdate()->first();
            if ($current && !empty($current->payment_proof_url) && $current->payment_proof_url !== $proofUrl) {
                $this->deleteStoredMedia($current->payment_proof_url);
            }

            $updateData = [
                'payment_proof_url' => $proofUrl,
                'payment_status' => 'waiting_verification',
            ];
            if (Schema::hasColumn('ecommerce_orders', 'updated_at')) {
                $updateData['updated_at'] = now();
            }

            DB::table('ecommerce_orders')
                ->where('id', $order->id)
                ->update($updateData);
        });

        $updatedOrder = DB::table('ecommerce_orders')->where('id', $order->id)->first();
        $items = DB::table('ecommerce_order_items')
            ->where('ecommerce_order_id', $order->id)
            ->get()
            ->map(function ($row) {
                return (array) $row;
            })
            ->all();

        return response()->json([
            'status' => 'success',
            'message' => 'Bukti transfer berhasil diunggah.',
            'data' => $updatedOrder,
            'whatsapp_url' => $this->buildWhatsappUrl($updatedOrder, $items),
        ]);
    } catch (\Throwable $e) {
        return response()->json([
            'status' => 'error',
            'message' => 'Gagal mengunggah bukti transfer: ' . $e->getMessage(),
        ], 500);
    }
}

    public function trackOrder($code)
    {
        $orderCode = strtoupper(trim(urldecode((string) $code)));
        if ($orderCode === '') {
            return response()->json([
                'status' => 'error',
                'message' => 'Kode order wajib diisi.',
            ], 422);
        }

        try {
            $order = DB::table('ecommerce_orders')
                ->where('order_code', $orderCode)
                ->first();

            if (!$order) {
                return response()->json([
                    'status' => 'error',
                    'message' => "Pesanan dengan kode {$orderCode} tidak ditemukan.",
                ], 404);
            }

            $desiredCols = [
                'id',
                'product_id',
                'raw_material_id',
                'sku_snapshot',
                'title_snapshot',
                'unit_snapshot',
                'product_type_snapshot',
                'qty',
                'unit_price',
                'subtotal',
            ];
            $existingCols = Schema::hasTable('ecommerce_order_items')
                ? array_values(array_filter($desiredCols, function ($col) {
                    return Schema::hasColumn('ecommerce_order_items', $col);
                }))
                : [];

            $itemsQuery = DB::table('ecommerce_order_items')->where('ecommerce_order_id', $order->id);
            if (!empty($existingCols)) {
                $itemsQuery->select($existingCols);
            }
            $items = $itemsQuery->get();

            $company = Schema::hasTable('company_profiles')
                ? DB::table('company_profiles')->orderBy('id', 'asc')->first()
                : null;

            return response()->json([
                'status' => 'success',
                'data' => [
                    'order' => $order,
                    'items' => $items,
                    'company' => [
                        'company_name' => $company->company_name ?? 'Perusahaan',
                        'whatsapp_number' => $company->whatsapp_number ?? '',
                        'bank_name' => $company->bank_name ?? '',
                        'bank_account_number' => $company->bank_account_number ?? '',
                        'bank_account_holder' => $company->bank_account_holder ?? '',
                    ],
                ],
            ]);
        } catch (Throwable $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Gagal memuat status pesanan: ' . $e->getMessage(),
            ], 500);
        }
    }

    private function buildWhatsappUrl($order, array $items)
    {
        $orderArr = is_object($order) ? (array) $order : (array) $order;
        $company = DB::table('company_profiles')->orderBy('id', 'asc')->first();

        $wa = preg_replace('/[^0-9]/', '', (string) ($company->whatsapp_number ?? ''));
        if ($wa !== '' && strpos($wa, '0') === 0) {
            $wa = '62' . substr($wa, 1);
        }

        $lines = [
            'Halo ' . ($company->company_name ?? 'Admin') . ', saya ingin konfirmasi pesanan:',
            'Kode Order: *' . ($orderArr['order_code'] ?? '-') . '*',
            'Nama: ' . ($orderArr['customer_name'] ?? '-'),
            'No. HP: ' . ($orderArr['customer_phone'] ?? '-'),
            'Alamat: ' . ($orderArr['shipping_address'] ?? '-'),
        ];

        if (!empty($items)) {
            $lines[] = 'Item:';
            foreach ($items as $it) {
                $title = $it['title_snapshot'] ?? ($it['title'] ?? 'Produk');
                $qty = $it['qty'] ?? 1;
                $sub = number_format((float) ($it['subtotal'] ?? 0), 0, ',', '.');
                $lines[] = "- {$title} x{$qty} (Rp {$sub})";
            }
        }

        $shippingFmt = number_format((float) ($orderArr['shipping_cost'] ?? 0), 0, ',', '.');
        $totalFmt = number_format((float) ($orderArr['total_amount'] ?? 0), 0, ',', '.');
        $lines[] = 'Ongkos Kirim: Rp ' . $shippingFmt;
        $lines[] = 'Total Tagihan: *Rp ' . $totalFmt . '*';

        if (!empty($orderArr['payment_proof_url'])) {
            $lines[] = 'Bukti Transfer: ' . $orderArr['payment_proof_url'];
        }

        $text = rawurlencode(implode("\n", $lines));
        return $wa !== '' ? "https://wa.me/{$wa}?text={$text}" : "https://wa.me/?text={$text}";
    }
}