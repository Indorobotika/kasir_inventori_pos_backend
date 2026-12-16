<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Throwable;
use App\Models\Order;
use App\Models\OrderDetail;
use App\Models\Cashflow;
use App\Models\Setting;

class AdminEcommerceController extends Controller
{
    private function generateAdminToken($userId, $ttlSeconds = 86400)
    {
        $payload = [
            'uid' => (int) $userId,
            'exp' => time() + (int) $ttlSeconds,
            'iat' => time(),
        ];

        $payloadB64 = base64_encode(json_encode($payload));
        $secret = config('app.key') ?: 'smartfarming_ecom_secret_key_2026';
        $sig = hash_hmac('sha256', $payloadB64, $secret);

        return $payloadB64 . '.' . $sig;
    }

    private function verifyPassword($plainPassword, $storedPassword)
    {
        $stored = (string) $storedPassword;
        if ($stored === '') {
            return false;
        }

        if (Hash::check($plainPassword, $stored)) {
            return true;
        }

        if (hash_equals($stored, $plainPassword)) {
            return true;
        }

        if (strlen($stored) === 32 && hash_equals(strtolower($stored), md5($plainPassword))) {
            return true;
        }

        if (strlen($stored) === 40 && hash_equals(strtolower($stored), sha1($plainPassword))) {
            return true;
        }

        return false;
    }

    /**
     * Validasi file upload secara ketat (ukuran, MIME aktual, dan pemetaan ekstensi aman)
     * Kompatibel dengan PHP 7.3.
     *
     * @param \Illuminate\Http\UploadedFile $file
     * @param bool $allowPdf
     * @param int $maxKb
     * @return array ['ok' => bool, 'ext' => string|null, 'message' => string|null]
     */
    private function validateUploadedMedia($file, $allowPdf = false, $maxKb = 5120)
    {
        $allowedMimes = [
            'image/jpeg' => 'jpg',
            'image/jpg' => 'jpg',
            'image/pjpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
        ];

        if ($allowPdf) {
            $allowedMimes['application/pdf'] = 'pdf';
        }

        $mimeRule = $allowPdf
            ? 'mimetypes:image/jpeg,image/pjpeg,image/png,image/webp,application/pdf'
            : 'mimetypes:image/jpeg,image/pjpeg,image/png,image/webp';

        $validator = Validator::make(
            ['file' => $file],
            ['file' => ['required', 'file', 'max:' . (int) $maxKb, $mimeRule]]
        );

        if ($validator->fails()) {
            $desc = $allowPdf ? 'JPG, PNG, WEBP, atau PDF' : 'JPG, PNG, atau WEBP';
            $maxMb = round(((int) $maxKb) / 1024, 1);
            return [
                'ok' => false,
                'ext' => null,
                'message' => 'File tidak valid. Gunakan format ' . $desc . ' maksimal ' . $maxMb . ' MB.',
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
                'message' => 'Tipe konten file (' . ($detectedMime ?: 'unknown') . ') tidak diizinkan.',
            ];
        }

        return [
            'ok' => true,
            'ext' => $allowedMimes[$detectedMime],
            'message' => null,
        ];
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

        // Ambil base path dari request saat ini, misal:
        // /api-kasir-backend/public/api/ecommerce-admin/... -> /api-kasir-backend/public
        // /api-kasir-backend/api/ecommerce-admin/...        -> /api-kasir-backend
        $reqPath = str_replace('\\', '/', (string) $request->getPathInfo());
        $scriptName = str_replace('\\', '/', (string) $request->server('SCRIPT_NAME', ''));
        $requestUri = str_replace('\\', '/', (string) $request->server('REQUEST_URI', ''));

        $basePath = '';
        if ($scriptName !== '' && preg_match('#^(.*?)/index\.php$#i', $scriptName, $m)) {
            $basePath = rtrim($m[1], '/');
        } elseif ($requestUri !== '') {
            $uriPath = (string) parse_url($requestUri, PHP_URL_PATH);
            if ($uriPath !== '' && preg_match('#^(.+?)/api(?:/|$)#i', $uriPath, $m)) {
                $basePath = rtrim($m[1], '/');
            }
        }

        if ($basePath === '' && $appUrlPath !== '') {
            $basePath = $appUrlPath;
        }

        // Jika basePath mengarah ke /api-kasir-backend dan folder /public/storage ada,
        // gunakan /api-kasir-backend/public agar sesuai dengan struktur Apache/XAMPP
        if ($basePath !== '' && substr($basePath, -7) !== '/public') {
            $publicCandidate = public_path();
            if (is_string($publicCandidate) && basename($publicCandidate) === 'public') {
                $basePath = $basePath . '/public';
            }
        }

        $hostBase = '';
        if ($appUrl !== '' && stripos($appUrl, 'http://localhost') !== 0 && stripos($appUrl, 'http://127.0.0.1') !== 0) {
            $schemeHost = parse_url($appUrl, PHP_URL_SCHEME) . '://' . parse_url($appUrl, PHP_URL_HOST);
            $port = parse_url($appUrl, PHP_URL_PORT);
            if ($port) {
                $schemeHost .= ':' . $port;
            }
            $hostBase = rtrim($schemeHost, '/');
        } else {
            $hostBase = rtrim((string) $request->getSchemeAndHttpHost(), '/');
        }

        return $hostBase . $basePath;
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
     * Mengembalikan daftar direktori root publik yang valid dan aman.
     *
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
     * Memastikan target path berada di dalam root direktori yang diizinkan (mencegah path traversal).
     *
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
                Log::warning('Gagal menghapus file dari disk public: ' . $relativePath);
            }
        }

        $roots = $this->getAllowedPublicStorageRoots();
        foreach ($roots as $rootReal) {
            $candidate = $rootReal . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
            $safeFile = $this->resolveSafeTargetPath($rootReal, $candidate);
            if ($safeFile !== null && is_file($safeFile)) {
                if (!@unlink($safeFile)) {
                    Log::warning('Gagal menghapus file mirror: ' . $safeFile);
                }
            }
        }
    }

    public function login(Request $request)
    {
        $email = trim((string) $request->input('email', ''));
        $password = (string) $request->input('password', '');

        if ($email === '' || $password === '') {
            return response()->json([
                'status' => 'error',
                'message' => 'Email dan password wajib diisi.',
            ], 422);
        }

        $admin = DB::table('admin_users')
            ->whereRaw('LOWER(email) = ?', [strtolower($email)])
            ->first();

        if (!$admin) {
            return response()->json([
                'status' => 'error',
                'message' => 'Akun admin tidak ditemukan.',
            ], 401);
        }

        if (Schema::hasColumn('admin_users', 'is_active') && (int) $admin->is_active !== 1) {
            return response()->json([
                'status' => 'error',
                'message' => 'Akun admin sedang nonaktif.',
            ], 403);
        }

        $storedPassword = $admin->password ?? ($admin->password_hash ?? '');
        if (!$this->verifyPassword($password, $storedPassword)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Email atau password tidak valid.',
            ], 401);
        }

        $token = $this->generateAdminToken($admin->id, 86400);

        $safeAdmin = [
            'id' => $admin->id,
            'name' => $admin->name ?? 'Admin',
            'email' => $admin->email,
            'role' => $admin->role ?? 'admin',
        ];

        return response()->json([
            'status' => 'success',
            'message' => 'Login admin berhasil.',
            'token' => $token,
            'access_token' => $token,
            'admin' => $safeAdmin,
            'data' => [
                'token' => $token,
                'admin' => $safeAdmin,
            ],
        ]);
    }

    public function products()
    {
        $productQuery = DB::table('products as p')
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->select(
                'p.*',
                'c.name as category_name',
                DB::raw("'product' as source_type")
            );

        if (Schema::hasColumn('products', 'is_sellable')) {
            $productQuery->whereRaw('COALESCE(p.is_sellable, 1) = 1');
        }

        $rows = $productQuery->orderBy('p.id', 'desc')->get();

        $existingSkus = [];
        $existingTitles = [];
        foreach ($rows as $row) {
            if (!empty($row->sku)) {
                $existingSkus[strtolower(trim((string) $row->sku))] = true;
            }
            if (!empty($row->title)) {
                $existingTitles[strtolower(trim((string) $row->title))] = true;
            }
        }

        // Di layar admin e-commerce, bahan baku tampil jika is_sellable = 1
        if (Schema::hasTable('raw_materials') && Schema::hasColumn('raw_materials', 'is_sellable')) {
            $hasSku = Schema::hasColumn('raw_materials', 'sku');
            $hasName = Schema::hasColumn('raw_materials', 'name');
            $hasTitle = Schema::hasColumn('raw_materials', 'title');
            $hasUnit = Schema::hasColumn('raw_materials', 'unit');
            $hasCostPrice = Schema::hasColumn('raw_materials', 'cost_price');
            $hasSellPrice = Schema::hasColumn('raw_materials', 'sell_price');
            $hasPrice = Schema::hasColumn('raw_materials', 'price');
            $hasStock = Schema::hasColumn('raw_materials', 'stock');
            $hasCategoryId = Schema::hasColumn('raw_materials', 'category_id');
            $hasPublishedEcom = Schema::hasColumn('raw_materials', 'is_published_ecom');
            $hasCover = Schema::hasColumn('raw_materials', 'cover');
            $hasImage = Schema::hasColumn('raw_materials', 'image');
            $hasShortDesc = Schema::hasColumn('raw_materials', 'short_description');
            $hasDesc = Schema::hasColumn('raw_materials', 'description');

            $rawMaterials = DB::table('raw_materials')
                ->where('is_sellable', 1)
                ->orderBy('id', 'desc')
                ->get();

            foreach ($rawMaterials as $rm) {
                $title = $hasName ? ($rm->name ?? '') : ($hasTitle ? ($rm->title ?? '') : '');
                if ($title === '') {
                    continue;
                }

                $sku = ($hasSku && !empty($rm->sku)) ? (string) $rm->sku : ('RM-' . $rm->id);
                $normSku = strtolower(trim($sku));
                $normTitle = strtolower(trim($title));

                if (isset($existingSkus[$normSku]) || isset($existingTitles[$normTitle])) {
                    continue;
                }

                $unitPrice = $hasSellPrice
                    ? (float) ($rm->sell_price ?? 0)
                    : ($hasPrice ? (float) ($rm->price ?? 0) : ($hasCostPrice ? (float) ($rm->cost_price ?? 0) : 0));

                $costPrice = $hasCostPrice ? (float) ($rm->cost_price ?? $unitPrice) : $unitPrice;
                $stockVal = $hasStock ? (float) ($rm->stock ?? 0) : 0;
                $coverVal = $hasCover ? ($rm->cover ?? null) : ($hasImage ? ($rm->image ?? null) : null);
                $descVal = $hasShortDesc ? ($rm->short_description ?? null) : ($hasDesc ? ($rm->description ?? null) : null);
                $pubVal = $hasPublishedEcom ? ((int) ($rm->is_published_ecom ?? 0) === 1 ? 1 : 0) : 0;

                $rows->push((object) [
                    'id' => $rm->id,
                    'raw_material_id' => $rm->id,
                    'title' => $title,
                    'sku' => $sku,
                    'category_id' => $hasCategoryId ? ($rm->category_id ?? null) : null,
                    'category_name' => 'Bahan Baku',
                    'product_type' => 'raw_material',
                    'source_type' => 'raw_material',
                    'unit' => ($hasUnit && !empty($rm->unit)) ? $rm->unit : 'pcs',
                    'cost_price' => $costPrice,
                    'price' => $unitPrice,
                    'stock' => $stockVal,
                    'short_description' => $descVal,
                    'cover' => $coverVal,
                    'is_sellable' => 1,
                    'is_published_ecom' => $pubVal,
                ]);
            }
        }

        return response()->json([
            'status' => 'success',
            'data' => $rows->values(),
        ]);
    }

    public function storeProduct(Request $request)
    {
        $title = trim((string) $request->input('title', ''));
        $categoryId = (int) $request->input('category_id', 0);
        $price = (float) $request->input('price', 0);

        if ($title === '' || $categoryId <= 0) {
            return response()->json([
                'status' => 'error',
                'message' => 'Nama produk dan kategori wajib diisi.',
            ], 422);
        }

        $productType = in_array($request->input('product_type'), ['retail', 'resep'], true)
            ? $request->input('product_type')
            : 'retail';

        $sku = trim((string) $request->input('sku', ''));
        if ($sku === '') {
            $sku = 'SKU-' . strtoupper(Str::random(6));
        }

        $isPublished = $request->boolean('is_published_ecom', true) ? 1 : 0;

        $coverUrl = trim((string) $request->input('cover', '')) ?: null;
        if ($request->hasFile('cover')) {
            $check = $this->validateUploadedMedia($request->file('cover'), false, 5120);
            if (!$check['ok']) {
                return response()->json([
                    'status' => 'error',
                    'message' => $check['message'],
                ], 422);
            }
            $file = $request->file('cover');
            $filename = 'product_' . time() . '_' . Str::random(6) . '.' . $check['ext'];
            $newRelativePath = $file->storeAs('products', $filename, 'public');
            $this->syncFileToPublicMirrors($newRelativePath);
            $coverUrl = $this->buildStorageUrl($request, $newRelativePath);
        }

        $data = [
            'title' => $title,
            'sku' => $sku,
            'category_id' => $categoryId,
            'product_type' => $productType,
            'unit' => trim((string) $request->input('unit', 'pcs')) ?: 'pcs',
            'cost_price' => max(0, (float) $request->input('cost_price', 0)),
            'price' => max(0, $price),
            'stock' => $productType === 'retail' ? max(0, (int) $request->input('stock', 0)) : 0,
            'short_description' => trim((string) $request->input('short_description', '')) ?: null,
            'cover' => $coverUrl,
            'is_published_ecom' => $isPublished,
        ];

        if (Schema::hasColumn('products', 'is_sellable')) {
            $data['is_sellable'] = $request->has('is_sellable')
                ? ($request->boolean('is_sellable') ? 1 : 0)
                : 1;
        }

        $id = DB::table('products')->insertGetId($data);
        $created = DB::table('products as p')
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->select('p.*', 'c.name as category_name', DB::raw("'product' as source_type"))
            ->where('p.id', $id)
            ->first();

        return response()->json([
            'status' => 'success',
            'message' => 'Produk berhasil ditambahkan.',
            'data' => $created,
        ], 201);
    }

    public function updateProduct(Request $request, $id)
    {
        $rawIdStr = (string) $id;
        $hasRmPrefix = strpos($rawIdStr, 'rm_') === 0;
        $cleanId = $hasRmPrefix ? (int) str_replace('rm_', '', $rawIdStr) : (int) $id;
        $targetId = (int) ($request->input('raw_material_id') ?: $cleanId);

        $sourceType = strtolower(trim((string) (
            $request->input('source_type')
            ?? ($request->input('product_type') === 'raw_material' ? 'raw_material' : '')
        )));

        $isRawMaterial = $hasRmPrefix || in_array($sourceType, ['raw_material', 'bahan_baku'], true);

        $product = null;
        if (!$isRawMaterial) {
            $product = DB::table('products')->where('id', $cleanId)->first();
            if (!$product && $sourceType === '' && Schema::hasTable('raw_materials')) {
                $rmCheck = DB::table('raw_materials')->where('id', $targetId)->first();
                if ($rmCheck) {
                    $isRawMaterial = true;
                }
            }
            if (!$product && !$isRawMaterial) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Produk tidak ditemukan.',
                ], 404);
            }
        }

        if ($isRawMaterial) {
            if (!Schema::hasTable('raw_materials')) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Tabel bahan baku tidak ditemukan.',
                ], 404);
            }

            $rm = DB::table('raw_materials')->where('id', $targetId)->first();
            if (!$rm) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Bahan baku tidak ditemukan.',
                ], 404);
            }

            $rmUpdate = [];
            $responsePublished = null;
            $responseSellable = null;
            $responseDesc = null;
            $responseCover = null;

            $existingCover = Schema::hasColumn('raw_materials', 'cover')
                ? ($rm->cover ?? null)
                : (Schema::hasColumn('raw_materials', 'image') ? ($rm->image ?? null) : null);

            if ($request->has('short_description')) {
                $desc = trim((string) $request->input('short_description', ''));
                $responseDesc = $desc !== '' ? $desc : null;
                if (Schema::hasColumn('raw_materials', 'short_description')) {
                    $rmUpdate['short_description'] = $responseDesc;
                } elseif (Schema::hasColumn('raw_materials', 'description')) {
                    $rmUpdate['description'] = $responseDesc;
                }
            }

            if ($request->hasFile('cover')) {
                $check = $this->validateUploadedMedia($request->file('cover'), false, 5120);
                if (!$check['ok']) {
                    return response()->json([
                        'status' => 'error',
                        'message' => $check['message'],
                    ], 422);
                }
                $file = $request->file('cover');
                $filename = 'raw_material_' . time() . '_' . Str::random(6) . '.' . $check['ext'];
                $newRelativePath = $file->storeAs('raw_materials', $filename, 'public');
                $this->syncFileToPublicMirrors($newRelativePath);
                $responseCover = $this->buildStorageUrl($request, $newRelativePath);

                if ($existingCover && $existingCover !== $responseCover) {
                    $this->deleteStoredMedia($existingCover);
                }

                if (Schema::hasColumn('raw_materials', 'cover')) {
                    $rmUpdate['cover'] = $responseCover;
                } elseif (Schema::hasColumn('raw_materials', 'image')) {
                    $rmUpdate['image'] = $responseCover;
                }
            } elseif ($request->boolean('remove_cover')) {
                $responseCover = null;
                if ($existingCover) {
                    $this->deleteStoredMedia($existingCover);
                }
                if (Schema::hasColumn('raw_materials', 'cover')) {
                    $rmUpdate['cover'] = null;
                } elseif (Schema::hasColumn('raw_materials', 'image')) {
                    $rmUpdate['image'] = null;
                }
            } elseif ($request->has('cover')) {
                $cover = trim((string) $request->input('cover', ''));
                $responseCover = $cover !== '' ? $cover : null;
                if ($existingCover && $existingCover !== $responseCover) {
                    $this->deleteStoredMedia($existingCover);
                }
                if (Schema::hasColumn('raw_materials', 'cover')) {
                    $rmUpdate['cover'] = $responseCover;
                } elseif (Schema::hasColumn('raw_materials', 'image')) {
                    $rmUpdate['image'] = $responseCover;
                }
            }

            if ($request->has('is_published_ecom')) {
                $pubInt = $request->boolean('is_published_ecom') ? 1 : 0;
                $responsePublished = $pubInt;
                if (Schema::hasColumn('raw_materials', 'is_published_ecom')) {
                    $rmUpdate['is_published_ecom'] = $pubInt;
                }
                if ($pubInt === 1 && !$request->has('is_sellable') && Schema::hasColumn('raw_materials', 'is_sellable')) {
                    $rmUpdate['is_sellable'] = 1;
                    $responseSellable = 1;
                }
            }

            if ($request->has('is_sellable')) {
                $sellInt = $request->boolean('is_sellable') ? 1 : 0;
                $responseSellable = $sellInt;
                if (Schema::hasColumn('raw_materials', 'is_sellable')) {
                    $rmUpdate['is_sellable'] = $sellInt;
                }
            }

            if (
                empty($rmUpdate)
                && $responsePublished === null
                && $responseSellable === null
                && $responseDesc === null
                && $responseCover === null
                && !$request->has('cover')
            ) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Tidak ada perubahan data e-commerce yang dikirim.',
                ], 422);
            }

            if (!empty($rmUpdate)) {
                if (Schema::hasColumn('raw_materials', 'updated_at')) {
                    $rmUpdate['updated_at'] = now();
                }
                DB::table('raw_materials')->where('id', $targetId)->update($rmUpdate);
            }

            $updatedRm = DB::table('raw_materials')->where('id', $targetId)->first();
            $title = Schema::hasColumn('raw_materials', 'name')
                ? ($updatedRm->name ?? '')
                : (Schema::hasColumn('raw_materials', 'title') ? ($updatedRm->title ?? '') : 'Bahan Baku #' . $updatedRm->id);
            $price = Schema::hasColumn('raw_materials', 'sell_price')
                ? (float) ($updatedRm->sell_price ?? 0)
                : (Schema::hasColumn('raw_materials', 'price') ? (float) ($updatedRm->price ?? 0) : (float) ($updatedRm->cost_price ?? 0));

            $finalSellable = $responseSellable !== null
                ? $responseSellable
                : (Schema::hasColumn('raw_materials', 'is_sellable') ? ((int) ($updatedRm->is_sellable ?? 0) === 1 ? 1 : 0) : 0);

            $finalPub = $responsePublished !== null
                ? $responsePublished
                : (Schema::hasColumn('raw_materials', 'is_published_ecom') ? ((int) ($updatedRm->is_published_ecom ?? 0) === 1 ? 1 : 0) : 0);

            $finalCover = Schema::hasColumn('raw_materials', 'cover')
                ? ($updatedRm->cover ?? null)
                : (Schema::hasColumn('raw_materials', 'image') ? ($updatedRm->image ?? null) : $responseCover);

            return response()->json([
                'status' => 'success',
                'message' => 'Pengaturan e-commerce bahan baku berhasil disimpan.',
                'data' => (object) [
                    'id' => $updatedRm->id,
                    'raw_material_id' => $updatedRm->id,
                    'title' => $title,
                    'sku' => Schema::hasColumn('raw_materials', 'sku') && !empty($updatedRm->sku) ? $updatedRm->sku : ('RM-' . $updatedRm->id),
                    'category_id' => Schema::hasColumn('raw_materials', 'category_id') ? ($updatedRm->category_id ?? null) : null,
                    'category_name' => 'Bahan Baku',
                    'product_type' => 'raw_material',
                    'source_type' => 'raw_material',
                    'unit' => Schema::hasColumn('raw_materials', 'unit') && !empty($updatedRm->unit) ? $updatedRm->unit : 'pcs',
                    'cost_price' => Schema::hasColumn('raw_materials', 'cost_price') ? (float) ($updatedRm->cost_price ?? $price) : $price,
                    'price' => $price,
                    'stock' => Schema::hasColumn('raw_materials', 'stock') ? (float) ($updatedRm->stock ?? 0) : 0,
                    'short_description' => $responseDesc ?? (Schema::hasColumn('raw_materials', 'short_description') ? ($updatedRm->short_description ?? null) : (Schema::hasColumn('raw_materials', 'description') ? ($updatedRm->description ?? null) : null)),
                    'cover' => $finalCover,
                    'is_sellable' => $finalSellable,
                    'is_published_ecom' => $finalPub,
                ],
            ]);
        }

        $data = [];

        if ($request->has('short_description')) {
            $desc = trim((string) $request->input('short_description', ''));
            $data['short_description'] = $desc !== '' ? $desc : null;
        }

        if ($request->hasFile('cover')) {
            $check = $this->validateUploadedMedia($request->file('cover'), false, 5120);
            if (!$check['ok']) {
                return response()->json([
                    'status' => 'error',
                    'message' => $check['message'],
                ], 422);
            }
            $file = $request->file('cover');
            $filename = 'product_' . time() . '_' . Str::random(6) . '.' . $check['ext'];
            $newRelativePath = $file->storeAs('products', $filename, 'public');
            $this->syncFileToPublicMirrors($newRelativePath);
            $coverUrl = $this->buildStorageUrl($request, $newRelativePath);

            if (!empty($product->cover) && $product->cover !== $coverUrl) {
                $this->deleteStoredMedia($product->cover);
            }
            $data['cover'] = $coverUrl;
        } elseif ($request->boolean('remove_cover')) {
            if (!empty($product->cover)) {
                $this->deleteStoredMedia($product->cover);
            }
            $data['cover'] = null;
        } elseif ($request->has('cover')) {
            $cover = trim((string) $request->input('cover', ''));
            $nextCover = $cover !== '' ? $cover : null;
            if (!empty($product->cover) && $product->cover !== $nextCover) {
                $this->deleteStoredMedia($product->cover);
            }
            $data['cover'] = $nextCover;
        }

        if ($request->has('is_published_ecom')) {
            $data['is_published_ecom'] = $request->boolean('is_published_ecom') ? 1 : 0;
        }

        if ($request->has('is_sellable') && Schema::hasColumn('products', 'is_sellable')) {
            $data['is_sellable'] = $request->boolean('is_sellable') ? 1 : 0;
        }

        if (empty($data)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Tidak ada perubahan data e-commerce yang dikirim.',
            ], 422);
        }

        if (Schema::hasColumn('products', 'updated_at')) {
            $data['updated_at'] = now();
        }
        DB::table('products')->where('id', $cleanId)->update($data);

        $updated = DB::table('products as p')
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->select('p.*', 'c.name as category_name', DB::raw("'product' as source_type"))
            ->where('p.id', $cleanId)
            ->first();

        return response()->json([
            'status' => 'success',
            'message' => 'Pengaturan e-commerce produk berhasil disimpan.',
            'data' => $updated,
        ]);
    }
    public function destroyProduct($id)
    {
        $product = DB::table('products')->where('id', (int) $id)->first();
        if (!$product) {
            return response()->json([
                'status' => 'error',
                'message' => 'Produk tidak ditemukan.',
            ], 404);
        }

        if (!empty($product->cover)) {
            $this->deleteStoredMedia($product->cover);
        }

        DB::table('products')->where('id', (int) $id)->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Produk berhasil dihapus.',
        ]);
    }

    public function orders()
    {
        $orders = DB::table('ecommerce_orders')
            ->orderBy('id', 'desc')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $orders,
        ]);
    }

    
public function updateOrderStatus(Request $request, $id)
{
    $allowedPayment = ['pending_upload', 'waiting_verification', 'paid', 'rejected'];
    $allowedOrder = ['new', 'confirmed_wa', 'processing', 'shipped', 'completed', 'cancelled'];

    $paymentStatus = $request->input('payment_status');
    $orderStatus = $request->input('order_status');

    if ($paymentStatus !== null && !in_array($paymentStatus, $allowedPayment, true)) {
        return response()->json([
            'status' => 'error',
            'message' => 'Status pembayaran tidak valid.',
        ], 422);
    }

    if ($orderStatus !== null && !in_array($orderStatus, $allowedOrder, true)) {
        return response()->json([
            'status' => 'error',
            'message' => 'Status pesanan tidak valid.',
        ], 422);
    }

    try {
        $existingOrder = DB::table('ecommerce_orders')->where('id', (int) $id)->first();
        if (!$existingOrder) {
            return response()->json([
                'status' => 'error',
                'message' => 'Pesanan tidak ditemukan.',
            ], 404);
        }

        $uploadedReceiptUrl = null;
        $shouldDeleteOldReceipt = false;
        $removeReceipt = filter_var($request->input('remove_tracking_receipt', false), FILTER_VALIDATE_BOOLEAN);

        if ($request->hasFile('tracking_receipt')) {
            $checkReceipt = $this->validateUploadedMedia($request->file('tracking_receipt'), true, 5120);
            if (!$checkReceipt['ok']) {
                return response()->json([
                    'status' => 'error',
                    'message' => $checkReceipt['message'],
                ], 422);
            }

            $file = $request->file('tracking_receipt');
            $filename = 'shipping_receipt_' . time() . '_' . Str::random(6) . '.' . $checkReceipt['ext'];
            $newRelativePath = $file->storeAs('shipping_receipts', $filename, 'public');
            $this->syncFileToPublicMirrors($newRelativePath);
            $uploadedReceiptUrl = $this->buildStorageUrl($request, $newRelativePath);
            $shouldDeleteOldReceipt = true;
        } elseif ($removeReceipt) {
            $uploadedReceiptUrl = null;
            $shouldDeleteOldReceipt = true;
        }

        $uploadedProofUrl = null;
        $shouldDeleteOldProof = false;
        $removeProof = filter_var($request->input('remove_payment_proof', false), FILTER_VALIDATE_BOOLEAN);

        if ($request->hasFile('payment_proof')) {
            $checkProof = $this->validateUploadedMedia($request->file('payment_proof'), true, 5120);
            if (!$checkProof['ok']) {
                return response()->json([
                    'status' => 'error',
                    'message' => $checkProof['message'],
                ], 422);
            }

            $proofFile = $request->file('payment_proof');
            $proofFilename = 'payment_proof_' . time() . '_' . Str::random(6) . '.' . $checkProof['ext'];
            $newProofRelativePath = $proofFile->storeAs('payment_proofs', $proofFilename, 'public');
            $this->syncFileToPublicMirrors($newProofRelativePath);
            $uploadedProofUrl = $this->buildStorageUrl($request, $newProofRelativePath);
            $shouldDeleteOldProof = true;
        } elseif ($removeProof) {
            $uploadedProofUrl = null;
            $shouldDeleteOldProof = true;
        }

        $stockRestored = false;

        $updatedOrder = DB::transaction(function () use (
            $request,
            $id,
            $paymentStatus,
            $orderStatus,
            $uploadedReceiptUrl,
            $shouldDeleteOldReceipt,
            $uploadedProofUrl,
            $shouldDeleteOldProof,
            &$stockRestored
        ) {
            $order = DB::table('ecommerce_orders')->where('id', (int) $id)->lockForUpdate()->first();
            if (!$order) {
                return null;
            }

            $prevOrderStatus = strtolower(trim((string) $order->order_status));
            $prevPaymentStatus = strtolower(trim((string) $order->payment_status));

            $nextPaymentStatus = $paymentStatus !== null ? $paymentStatus : $prevPaymentStatus;
            $nextOrderStatus = $orderStatus !== null ? $orderStatus : $prevOrderStatus;

            $isCancellingNow = ($nextOrderStatus === 'cancelled' && $prevOrderStatus !== 'cancelled');

            if ($isCancellingNow) {
                // Jika status sebelumnya sudah 'completed', wajib dibatalkan di layar kasir terlebih dahulu
                if ($prevOrderStatus === 'completed' && !$this->canCancelEcommerceOrder($order)) {
                    throw new \RuntimeException('Pembatalan bisa dilakukan setelah dibatalkan di layar kasir pesanan.');
                }

                // Jika status sebelumnya bukan 'completed', kembalikan stok sesuai logika kasir
                if ($prevOrderStatus !== 'completed') {
                    $this->restoreEcommerceOrderStock($order);
                    $stockRestored = true;
                }
            }

            $updatePayload = [
                'payment_status' => $nextPaymentStatus,
                'order_status' => $nextOrderStatus,
            ];

            if (Schema::hasColumn('ecommerce_orders', 'courier_name') && $request->has('courier_name')) {
                $courier = trim((string) $request->input('courier_name', ''));
                $updatePayload['courier_name'] = $courier !== '' ? $courier : null;
            }

            if (Schema::hasColumn('ecommerce_orders', 'tracking_number') && $request->has('tracking_number')) {
                $resi = strtoupper(trim((string) $request->input('tracking_number', '')));
                $updatePayload['tracking_number'] = $resi !== '' ? $resi : null;
            }

            if (Schema::hasColumn('ecommerce_orders', 'tracking_receipt_url')) {
                if ($uploadedReceiptUrl !== null) {
                    if ($shouldDeleteOldReceipt && !empty($order->tracking_receipt_url) && $order->tracking_receipt_url !== $uploadedReceiptUrl) {
                        $this->deleteStoredMedia($order->tracking_receipt_url);
                    }
                    $updatePayload['tracking_receipt_url'] = $uploadedReceiptUrl;
                } elseif ($shouldDeleteOldReceipt) {
                    if (!empty($order->tracking_receipt_url)) {
                        $this->deleteStoredMedia($order->tracking_receipt_url);
                    }
                    $updatePayload['tracking_receipt_url'] = null;
                }
            }

            if (Schema::hasColumn('ecommerce_orders', 'payment_proof_url')) {
                if ($uploadedProofUrl !== null) {
                    if ($shouldDeleteOldProof && !empty($order->payment_proof_url) && $order->payment_proof_url !== $uploadedProofUrl) {
                        $this->deleteStoredMedia($order->payment_proof_url);
                    }
                    $updatePayload['payment_proof_url'] = $uploadedProofUrl;
                } elseif ($shouldDeleteOldProof) {
                    if (!empty($order->payment_proof_url)) {
                        $this->deleteStoredMedia($order->payment_proof_url);
                    }
                    $updatePayload['payment_proof_url'] = null;
                }
            }

            if (Schema::hasColumn('ecommerce_orders', 'updated_at')) {
                $updatePayload['updated_at'] = now();
            }

            DB::table('ecommerce_orders')
                ->where('id', $order->id)
                ->update($updatePayload);

            $freshOrder = DB::table('ecommerce_orders')->where('id', $order->id)->first();

            if ($freshOrder && $nextOrderStatus === 'completed') {
                $this->syncCompletedOrderToKasirAndCashflow($freshOrder, $nextPaymentStatus);
            }

            return $freshOrder;
        });

        if (!$updatedOrder) {
            return response()->json([
                'status' => 'error',
                'message' => 'Pesanan tidak ditemukan.',
            ], 404);
        }

        if ($stockRestored && method_exists($this, 'clearInventoryCache')) {
            $this->clearInventoryCache();
        }

        return response()->json([
            'status' => 'success',
            'message' => $stockRestored
                ? 'Status pesanan diperbarui ke dibatalkan dan stok berhasil dikembalikan.'
                : 'Status pesanan berhasil diperbarui.',
            'data' => $updatedOrder,
        ]);
    } catch (\RuntimeException $e) {
        return response()->json([
            'status' => 'error',
            'code' => 'KASIR_CANCEL_REQUIRED',
            'message' => $e->getMessage(),
        ], 422);
    } catch (\Throwable $e) {
        return response()->json([
            'status' => 'error',
            'message' => 'Gagal memperbarui status pesanan: ' . $e->getMessage(),
        ], 500);
    }
}

private function restoreEcommerceOrderStock($order)
{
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
}
    

    protected function normalizeKasirPaymentMethod($rawMethod): string
    {
        $method = strtoupper(trim((string) $rawMethod));
        if (in_array($method, ['CASH', 'CARD', 'QRIS'], true)) {
            return $method;
        }
        if (strpos($method, 'CASH') !== false || strpos($method, 'COD') !== false || strpos($method, 'TUNAI') !== false) {
            return 'CASH';
        }
        if (strpos($method, 'CARD') !== false || strpos($method, 'DEBIT') !== false || strpos($method, 'CREDIT') !== false || strpos($method, 'KARTU') !== false) {
            return 'CARD';
        }
        return 'QRIS';
    }

    protected function canCancelEcommerceOrder($ecomOrder): bool
    {
        if (!$ecomOrder) {
            return true;
        }

        $orderCode = trim((string) ($ecomOrder->order_code ?? ''));
        if ($orderCode === '') {
            return true;
        }

        // Jika order sudah masuk ke tabel kasir (`orders`), wajib dibatalkan lewat layar kasir pesanan terlebih dahulu
        if (Schema::hasTable('orders')) {
            $stillInKasir = DB::table('orders')
                ->where('invoice_number', $orderCode)
                ->exists();

            if ($stillInKasir) {
                return false;
            }
        }

        return true;
    }

    protected function syncCompletedOrderToKasirAndCashflow($ecomOrder, string $paymentStatus): void
    {
        if (!$ecomOrder) {
            return;
        }

        $orderCode = trim((string) ($ecomOrder->order_code ?? ''));
        $refCode = $orderCode !== '' ? $orderCode : ('ECOM-' . $ecomOrder->id);
        $customerName = trim((string) ($ecomOrder->customer_name ?? 'Pelanggan E-Commerce'));
        $subtotal = (float) ($ecomOrder->subtotal ?? ($ecomOrder->total_bill ?? ($ecomOrder->total_amount ?? ($ecomOrder->total ?? 0))));
        $discountAmount = (float) ($ecomOrder->discount_amount ?? 0);
        $taxAmount = (float) ($ecomOrder->tax ?? 0);
        $supplierSalesTax = (float) ($ecomOrder->supplier_sales_tax ?? 0);
        $totalBill = (float) ($ecomOrder->total_bill ?? ($ecomOrder->grand_total ?? ($ecomOrder->total_amount ?? ($ecomOrder->total ?? 0))));
        $normalizedPaymentMethod = $this->normalizeKasirPaymentMethod($ecomOrder->payment_method ?? '');

        // Hitung HPP dari item pesanan e-commerce jika tersedia
        $totalCost = 0;
        $ecomItems = Schema::hasTable('ecommerce_order_items')
            ? DB::table('ecommerce_order_items')->where('ecommerce_order_id', $ecomOrder->id)->get()
            : collect();

        foreach ($ecomItems as $item) {
            $qty = (float) ($item->qty ?? 0);
            if ($qty <= 0) {
                continue;
            }
            $productId = (int) ($item->product_id ?? 0);
            $type = (string) ($item->product_type_snapshot ?? 'retail');

            if ($type === 'resep' && $productId > 0 && Schema::hasTable('product_recipes') && Schema::hasTable('raw_materials')) {
                $recipes = DB::table('product_recipes')
                    ->join('raw_materials', 'raw_materials.id', '=', 'product_recipes.raw_material_id')
                    ->where('product_recipes.product_id', $productId)
                    ->select('product_recipes.qty_needed', 'raw_materials.cost_price')
                    ->get();

                $unitRecipeCost = 0;
                foreach ($recipes as $rec) {
                    $unitRecipeCost += ((float) ($rec->cost_price ?? 0)) * ((float) ($rec->qty_needed ?? 0));
                }
                $totalCost += ($unitRecipeCost * $qty);
            } elseif ($type === 'raw_material' && Schema::hasTable('raw_materials')) {
                $rm = null;
                if (!empty($item->sku_snapshot) && Schema::hasColumn('raw_materials', 'sku')) {
                    $rm = DB::table('raw_materials')->where('sku', trim((string) $item->sku_snapshot))->first();
                } elseif ($productId > 0) {
                    $rm = DB::table('raw_materials')->where('id', $productId)->first();
                }
                $totalCost += ((float) ($rm->cost_price ?? 0)) * $qty;
            } elseif ($productId > 0 && Schema::hasTable('products')) {
                $prod = DB::table('products')->where('id', $productId)->first();
                $totalCost += ((float) ($prod->cost_price ?? 0)) * $qty;
            }
        }

        // Hitung CSR sesuai logic PosController
        $cleanAmount = max(0, round($totalBill - $taxAmount, 2));
        $csrPercentage = 0;
        $csrAmount = 0;
        if (class_exists(\App\Models\Setting::class)) {
            $setting = \App\Models\Setting::first();
            $csrPercentage = $setting ? max(0, min(100, (float) ($setting->csr_percentage ?? 0))) : 0;
            if ($csrPercentage > 0) {
                $netProfit = max(0, round($cleanAmount - $totalCost, 2));
                $csrAmount = round($netProfit * ($csrPercentage / 100), 2);
            }
        }

        // 1. Buat / perbarui order di tabel kasir (`orders`) dengan kode order e-commerce
        if (class_exists(\App\Models\Order::class) && Schema::hasTable('orders')) {
            $userId = $ecomOrder->user_id
                ?? (auth()->id() ?? (DB::table('users')->orderBy('id', 'asc')->value('id') ?? 1));

            $orderData = [
                'user_id'            => $userId,
                'customer_name'      => $customerName,
                'platform'           => $ecomOrder->platform ?? 'E-Commerce',
                'payment_method'     => $normalizedPaymentMethod,
                'subtotal'           => $subtotal > 0 ? $subtotal : $totalBill,
                'discount_amount'    => $discountAmount,
                'tax'                => $taxAmount,
                'supplier_sales_tax' => $supplierSalesTax,
                'total_cost'         => $totalCost,
                'csr_percentage'     => $csrPercentage,
                'csr_amount'         => $csrAmount,
                'total_bill'         => $totalBill,
                'cash_received'      => $totalBill,
                'cash_change'        => 0,
                'status'             => 'success',
            ];

            if (Schema::hasColumn('orders', 'payment_status')) {
                $orderData['payment_status'] = $paymentStatus === 'rejected' ? 'rejected' : 'paid';
            }

            $posOrder = \App\Models\Order::where('invoice_number', $refCode)->first();
            if ($posOrder) {
                $posOrder->update($orderData);
            } else {
                $posOrder = \App\Models\Order::create(array_merge([
                    'invoice_number' => $refCode,
                ], $orderData));
            }

            if (class_exists(\App\Models\OrderDetail::class) && Schema::hasTable('order_details') && $ecomItems->count() > 0) {
                \App\Models\OrderDetail::where('order_id', $posOrder->id)->delete();
                foreach ($ecomItems as $item) {
                    $qty = (float) ($item->qty ?? 0);
                    $unitPrice = (float) ($item->price_snapshot ?? ($item->price ?? 0));
                    $itemType = (string) ($item->product_type_snapshot ?? 'retail');
                    $prodId = (int) ($item->product_id ?? 0);

                    \App\Models\OrderDetail::create([
                        'order_id'        => $posOrder->id,
                        'product_id'      => $itemType === 'raw_material' ? null : ($prodId > 0 ? $prodId : null),
                        'raw_material_id' => $itemType === 'raw_material' && $prodId > 0 ? $prodId : null,
                        'item_name'       => (string) ($item->title_snapshot ?? ($item->title ?? 'Item E-Commerce')),
                        'quantity'        => $qty,
                        'cost_product'    => 0,
                        'price_product'   => $unitPrice,
                        'subtotal'        => $qty * $unitPrice,
                    ]);
                }
            }
        }

        // 2. Catat / perbarui cashflow bersih (type = 'IN', bebas PPN) dengan referensi kode order
        if (class_exists(\App\Models\Cashflow::class) && Schema::hasTable('cashflows')) {
            $userId = $ecomOrder->user_id
                ?? (auth()->id() ?? (DB::table('users')->orderBy('id', 'asc')->value('id') ?? 1));
            $description = "Pendapatan Bersih E-Commerce #{$refCode} - {$customerName}";

            $existingCf = \App\Models\Cashflow::where('description', 'like', '%' . $refCode . '%')->first();
            $cfPayload = [
                'user_id'          => $userId,
                'type'             => 'IN',
                'category'         => 'E-Commerce',
                'amount'           => $cleanAmount,
                'description'      => $description,
                'transaction_date' => now()->toDateString(),
            ];

            if ($existingCf) {
                $existingCf->update($cfPayload);
            } else {
                \App\Models\Cashflow::create($cfPayload);
            }
        }
    }


    public function updateCompanyProfile(Request $request)
{
    $companyName = trim((string) $request->input('company_name', ''));
    $whatsappNumber = trim((string) $request->input('whatsapp_number', ''));

    if ($companyName === '' || $whatsappNumber === '') {
        return response()->json([
            'status' => 'error',
            'message' => 'Nama perusahaan dan nomor WhatsApp wajib diisi.',
        ], 422);
    }

    $company = DB::table('company_profiles')->orderBy('id', 'asc')->first();
    $hasLogoUrlCol = Schema::hasColumn('company_profiles', 'logo_url');
    $existingLogoUrl = ($company && $hasLogoUrlCol) ? ($company->logo_url ?? null) : null;

    $logoUrl = $existingLogoUrl;
    if ($request->has('logo_url')) {
        $manualLogo = trim((string) $request->input('logo_url', ''));
        $logoUrl = $manualLogo !== '' ? $manualLogo : null;
    }

    if ($request->hasFile('logo')) {
        $check = $this->validateUploadedMedia($request->file('logo'), false, 5120);
        if (!$check['ok']) {
            return response()->json([
                'status' => 'error',
                'message' => $check['message'],
            ], 422);
        }

        $file = $request->file('logo');
        $filename = 'company_logo_' . time() . '_' . Str::random(6) . '.' . $check['ext'];
        $newRelativePath = $file->storeAs('company', $filename, 'public');
        $this->syncFileToPublicMirrors($newRelativePath);

        // Pastikan file fisik juga tersedia di public/storage/...
        $sourcePath = storage_path('app/public/' . ltrim($newRelativePath, '/'));
        $targetPath = public_path('storage/' . ltrim($newRelativePath, '/'));
        if (!is_dir(dirname($targetPath))) {
            mkdir(dirname($targetPath), 0755, true);
        }
        if (file_exists($sourcePath)) {
            copy($sourcePath, $targetPath);
        }

        // Bentuk URL agar selalu menyertakan /public/storage/...
        $baseUrl = rtrim($request->getSchemeAndHttpHost(), '/');
        $logoUrl = $baseUrl . '/public/storage/' . ltrim($newRelativePath, '/');

        if ($existingLogoUrl && $existingLogoUrl !== $logoUrl) {
            $this->deleteStoredMedia($existingLogoUrl);
        }
    } elseif ($request->boolean('remove_logo')) {
        if ($existingLogoUrl) {
            $this->deleteStoredMedia($existingLogoUrl);
        }
        $logoUrl = null;
    } elseif ($request->has('logo_url') && $existingLogoUrl && $existingLogoUrl !== $logoUrl) {
        $this->deleteStoredMedia($existingLogoUrl);
    }

    $candidates = [
        'company_name' => $companyName,
        'whatsapp_number' => $whatsappNumber,
        'phone' => $request->has('phone')
            ? trim((string) $request->input('phone', ''))
            : ($company ? ($company->phone ?? '') : ''),
        'tagline' => trim((string) $request->input('tagline', '')),
        'about_title' => trim((string) $request->input('about_title', '')),
        'about_description' => trim((string) $request->input('about_description', '')),
        'vision' => trim((string) $request->input('vision', '')),
        'mission' => trim((string) $request->input('mission', '')),
        'bank_name' => trim((string) $request->input('bank_name', '')),
        'bank_account_number' => trim((string) $request->input('bank_account_number', '')),
        'bank_account_holder' => trim((string) $request->input('bank_account_holder', '')),
        'address' => trim((string) $request->input('address', '')),
        'operational_hours' => trim((string) $request->input('operational_hours', '')),
        'email' => trim((string) $request->input('email', '')),
        'logo_url' => $logoUrl,
        'default_shipping_cost' => $request->has('default_shipping_cost')
            ? max(0, (float) $request->input('default_shipping_cost', 0))
            : ($company ? (float) ($company->default_shipping_cost ?? 0) : 0.0),
    ];

    $payload = [];
    foreach ($candidates as $col => $val) {
        if (Schema::hasColumn('company_profiles', $col)) {
            $payload[$col] = $val;
        }
    }

    if ($company) {
        if (Schema::hasColumn('company_profiles', 'updated_at')) {
            $payload['updated_at'] = now();
        }
        DB::table('company_profiles')->where('id', $company->id)->update($payload);
        $saved = DB::table('company_profiles')->where('id', $company->id)->first();
    } else {
        if (Schema::hasColumn('company_profiles', 'created_at')) {
            $payload['created_at'] = now();
        }
        if (Schema::hasColumn('company_profiles', 'updated_at')) {
            $payload['updated_at'] = now();
        }
        $id = DB::table('company_profiles')->insertGetId($payload);
        $saved = DB::table('company_profiles')->where('id', $id)->first();
    }

    return response()->json([
        'status' => 'success',
        'message' => 'Profil perusahaan berhasil disimpan.',
        'data' => $saved,
    ]);
}
}