<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CatalogController extends Controller
{
    public function companyProfile()
    {
        $profile = DB::table('company_profiles')->orderBy('id', 'asc')->first();
        return response()->json([
            'status' => 'success',
            'data' => $profile ?: (object)[],
        ]);
    }

    public function categories()
    {
        $categories = DB::table('categories')
            ->select('id', 'name', 'slug', 'image')
            ->orderBy('name', 'asc')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $categories,
        ]);
    }

    public function products(Request $request)
    {
        $search = trim((string) $request->query('search', ''));
        $categoryId = (int) $request->query('category_id', 0);
        $categoryNameParam = trim((string) $request->query('category_name', ''));

        $resolvedCategoryName = $categoryNameParam;
        if ($categoryId > 0 && $resolvedCategoryName === '' && Schema::hasTable('categories')) {
            $catRow = DB::table('categories')->where('id', $categoryId)->first();
            if ($catRow && isset($catRow->name)) {
                $resolvedCategoryName = (string) $catRow->name;
            }
        }

        // 1. Produk jadi (retail / resep)
        $query = DB::table('products as p')
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->select(
                'p.*',
                DB::raw("COALESCE(c.name, 'Umum') as category_name"),
                DB::raw("'product' as source_type")
            )
            ->whereRaw('COALESCE(p.is_published_ecom, 1) = 1');

        if (Schema::hasColumn('products', 'is_sellable')) {
            $query->whereRaw('COALESCE(p.is_sellable, 1) = 1');
        }

        if ($categoryId > 0) {
            $query->where('p.category_id', $categoryId);
        }

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('p.title', 'like', '%' . $search . '%')
                    ->orWhere('p.sku', 'like', '%' . $search . '%')
                    ->orWhere('c.name', 'like', '%' . $search . '%');
                if (Schema::hasColumn('products', 'short_description')) {
                    $q->orWhere('p.short_description', 'like', '%' . $search . '%');
                }
            });
        }

        $items = $query->orderBy('p.id', 'desc')->get();

        $existingSkus = [];
        $existingTitles = [];
        foreach ($items as $it) {
            if (!empty($it->sku)) {
                $existingSkus[strtolower(trim((string) $it->sku))] = true;
            }
            if (!empty($it->title)) {
                $existingTitles[strtolower(trim((string) $it->title))] = true;
            }
        }

        // 2. Bahan baku (raw_materials): tampil jika is_sellable = 1 AND is_published_ecom = 1
        if (
            Schema::hasTable('raw_materials')
            && Schema::hasColumn('raw_materials', 'is_sellable')
            && Schema::hasColumn('raw_materials', 'is_published_ecom')
        ) {
            $hasRmCatIdCol = Schema::hasColumn('raw_materials', 'category_id');
            $hasRmCatLinkCol = Schema::hasColumn('raw_materials', 'raw_material_category_id');
            $hasRmCatNameCol = Schema::hasColumn('raw_materials', 'category_name');
            $hasRmTypeCol = Schema::hasColumn('raw_materials', 'type');
            $hasNameCol = Schema::hasColumn('raw_materials', 'name');
            $hasTitleCol = Schema::hasColumn('raw_materials', 'title');
            $hasSkuCol = Schema::hasColumn('raw_materials', 'sku');
            $hasRmDescCol = Schema::hasColumn('raw_materials', 'short_description')
                ? 'short_description'
                : (Schema::hasColumn('raw_materials', 'description') ? 'description' : null);

            // Hindari bentrok nama kolom `name` dengan memakai alias eksplisit pada join
            $rmSelects = ['rm.*'];
            $rawQuery = DB::table('raw_materials as rm')
                ->where('rm.is_sellable', 1)
                ->where('rm.is_published_ecom', 1);

            if ($hasRmCatLinkCol && Schema::hasTable('raw_material_categories')) {
                $rawQuery->leftJoin('raw_material_categories as rmc', 'rmc.id', '=', 'rm.raw_material_category_id');
                $rmSelects[] = DB::raw('rmc.name as rmc_category_name');
            }
            if ($hasRmCatIdCol && Schema::hasTable('categories')) {
                $rawQuery->leftJoin('categories as c_rm', 'c_rm.id', '=', 'rm.category_id');
                $rmSelects[] = DB::raw('c_rm.name as main_category_name');
            }

            $rawRows = $rawQuery->select($rmSelects)->orderBy('rm.id', 'desc')->get();

            $targetCatNameLower = mb_strtolower(trim($resolvedCategoryName));
            $searchLower = mb_strtolower($search);

            foreach ($rawRows as $rm) {
                $title = $hasNameCol
                    ? ($rm->name ?? '')
                    : ($hasTitleCol ? ($rm->title ?? '') : '');
                $title = trim((string) $title);
                if ($title === '') {
                    continue;
                }

                $itemCatId = $hasRmCatIdCol ? (int) ($rm->category_id ?? 0) : 0;
                $itemRmCatId = $hasRmCatLinkCol ? (int) ($rm->raw_material_category_id ?? 0) : 0;

                $catNameCandidates = [];
                if ($hasRmCatNameCol && !empty(trim((string) ($rm->category_name ?? '')))) {
                    $catNameCandidates[] = trim((string) $rm->category_name);
                }
                if (!empty(trim((string) ($rm->rmc_category_name ?? '')))) {
                    $catNameCandidates[] = trim((string) $rm->rmc_category_name);
                }
                if (!empty(trim((string) ($rm->main_category_name ?? '')))) {
                    $catNameCandidates[] = trim((string) $rm->main_category_name);
                }
                if ($hasRmTypeCol && !empty(trim((string) ($rm->type ?? '')))) {
                    $catNameCandidates[] = trim((string) $rm->type);
                }

                $resolvedRmCategoryName = !empty($catNameCandidates) ? $catNameCandidates[0] : 'Bahan Baku';

                // Filter kategori untuk bahan baku (ID cocok, nama kategori cocok, atau label "Bahan Baku")
                if ($categoryId > 0 || $targetCatNameLower !== '') {
                    $matchId = ($categoryId > 0) && ($itemCatId === $categoryId || $itemRmCatId === $categoryId);
                    $matchName = false;

                    if ($targetCatNameLower !== '') {
                        if (in_array($targetCatNameLower, ['bahan baku', 'raw material', 'raw materials'], true)) {
                            $matchName = true;
                        } else {
                            foreach ($catNameCandidates as $cand) {
                                $candLower = mb_strtolower(trim($cand));
                                if (
                                    $candLower === $targetCatNameLower
                                    || mb_strpos($candLower, $targetCatNameLower) !== false
                                    || mb_strpos($targetCatNameLower, $candLower) !== false
                                ) {
                                    $matchName = true;
                                    break;
                                }
                            }
                        }
                    }

                    if (!$matchId && !$matchName) {
                        continue;
                    }
                }

                $sku = ($hasSkuCol && !empty($rm->sku))
                    ? trim((string) $rm->sku)
                    : ('RM-' . $rm->id);

                $descVal = $hasRmDescCol ? (string) ($rm->{$hasRmDescCol} ?? '') : '';

                // Filter pencarian teks (judul, SKU, kategori, atau deskripsi)
                if ($searchLower !== '') {
                    $haystack = mb_strtolower(implode(' ', array_merge(
                        [$title, $sku, $resolvedRmCategoryName, $descVal],
                        $catNameCandidates
                    )));
                    if (mb_strpos($haystack, $searchLower) === false) {
                        continue;
                    }
                }

                $normSku = strtolower(trim($sku));
                $normTitle = strtolower(trim($title));
                if (isset($existingSkus[$normSku]) || isset($existingTitles[$normTitle])) {
                    continue;
                }

                $price = Schema::hasColumn('raw_materials', 'sell_price')
                    ? (float) ($rm->sell_price ?? 0)
                    : (Schema::hasColumn('raw_materials', 'price')
                        ? (float) ($rm->price ?? 0)
                        : (Schema::hasColumn('raw_materials', 'cost_price') ? (float) ($rm->cost_price ?? 0) : 0));

                $cover = Schema::hasColumn('raw_materials', 'cover')
                    ? ($rm->cover ?? null)
                    : (Schema::hasColumn('raw_materials', 'image') ? ($rm->image ?? null) : null);

                $items->push((object)[
                    'id' => 'rm_' . $rm->id,
                    'raw_material_id' => $rm->id,
                    'title' => $title,
                    'sku' => $sku,
                    'category_id' => $itemCatId > 0 ? $itemCatId : ($itemRmCatId > 0 ? $itemRmCatId : null),
                    'category_name' => $resolvedRmCategoryName,
                    'product_type' => 'raw_material',
                    'source_type' => 'raw_material',
                    'unit' => (Schema::hasColumn('raw_materials', 'unit') && !empty($rm->unit)) ? $rm->unit : 'pcs',
                    'price' => $price,
                    'stock' => Schema::hasColumn('raw_materials', 'stock') ? (float) ($rm->stock ?? 0) : 0,
                    'short_description' => $descVal !== '' ? $descVal : null,
                    'cover' => $cover,
                    'is_sellable' => 1,
                    'is_published_ecom' => 1,
                ]);
            }
        }

        return response()->json([
            'status' => 'success',
            'data' => $items->values(),
        ]);
    }
}