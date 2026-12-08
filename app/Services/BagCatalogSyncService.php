<?php

namespace App\Services;

use App\Helpers\NameNormalizer;
use App\Models\Category;
use App\Models\Configuration;
use App\Models\Product;
use App\Models\ProductWarehouse;
use App\Models\Supplier;
use App\Models\Warehouse;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class BagCatalogSyncService
{
    public const LEGACY_SUPPLIER_ID = 10; // FABRICA BOLSA
    public const LEGACY_CATEGORY_ID = 2;  // BOLSAS

    /**
     * Resolve base URL of the JSBolsas Pro hub from config/env.
     */
    public static function baseUrl(): string
    {
        return rtrim((string) (config('services.bolsas_sync.url') ?: env('BOLSAS_SYNC_URL', '')), '/');
    }

    /**
     * Resolve shared authentication token for JSBolsas Pro POS sync API.
     */
    public static function token(): string
    {
        return trim((string) (config('services.bolsas_sync.token') ?: env('BOLSAS_SYNC_TOKEN', '')));
    }

    /**
     * Whether bidirectional JSBolsas Pro sync is enabled for this POS installation.
     */
    public static function isEnabled(): bool
    {
        return self::baseUrl() !== '' && self::token() !== '';
    }

    /**
     * Alias for backwards compatibility / parity with VpsSyncService.
     */
    public static function isConfigured(): bool
    {
        return self::isEnabled();
    }

    /**
     * Resolve the POS category ID representing BOLSAS.
     */
    public static function resolveFactoryCategoryId(): ?int
    {
        $id = Category::whereRaw('UPPER(TRIM(name)) = ?', ['BOLSAS'])->value('id');
        if ($id) {
            return (int) $id;
        }

        if (Category::where('id', self::LEGACY_CATEGORY_ID)->exists()) {
            return self::LEGACY_CATEGORY_ID;
        }

        $likeId = Category::whereRaw('UPPER(name) LIKE ?', ['%BOLSA%'])->value('id');
        if ($likeId) {
            return (int) $likeId;
        }

        $firstId = Category::orderBy('id')->value('id');
        return $firstId ? (int) $firstId : null;
    }

    /**
     * Resolve the POS supplier ID representing FABRICA BOLSA.
     */
    public static function resolveFactorySupplierId(): ?int
    {
        $id = Supplier::whereRaw('UPPER(TRIM(name)) = ?', ['FABRICA BOLSA'])->value('id');
        if ($id) {
            return (int) $id;
        }

        if (Supplier::where('id', self::LEGACY_SUPPLIER_ID)->exists()) {
            return self::LEGACY_SUPPLIER_ID;
        }

        $likeId = Supplier::whereRaw('UPPER(name) LIKE ?', ['%FABRICA BOLSA%'])->value('id')
            ?: Supplier::whereRaw('UPPER(name) LIKE ?', ['%BOLSA%'])->value('id');
        if ($likeId) {
            return (int) $likeId;
        }

        $firstId = Supplier::orderBy('id')->value('id');
        return $firstId ? (int) $firstId : null;
    }

    /**
     * Build the base query for factory bag products eligible for JSBolsas Pro sync.
     */
    public static function getFactoryProductsQuery(bool $includeTrashed = false)
    {
        $supplierIds = array_values(array_unique(array_filter([
            self::LEGACY_SUPPLIER_ID,
            self::resolveFactorySupplierId(),
        ])));

        $categoryIds = array_values(array_unique(array_filter([
            self::LEGACY_CATEGORY_ID,
            self::resolveFactoryCategoryId(),
        ])));

        $query = $includeTrashed ? Product::withTrashed() : Product::query();

        return $query
            ->where(function ($q) use ($supplierIds, $categoryIds) {
                $q->whereIn('supplier_id', $supplierIds)
                    ->orWhereIn('category_id', $categoryIds)
                    ->orWhereHas('tags', function ($sub) {
                        $sub->whereRaw('UPPER(name) = ?', ['M&F']);
                    });
            })
            ->where(function ($q) {
                $q->whereNull('sku')
                    ->orWhereRaw('UPPER(TRIM(sku)) NOT LIKE ?', ['BOB-%']);
            });
    }

    /**
     * Determine whether a single POS product belongs to the JSBolsas factory catalog.
     */
    public static function isFactoryProduct(Product $product): bool
    {
        $rawSku = strtoupper(trim((string) ($product->sku ?? '')));
        if ($rawSku !== '' && str_starts_with($rawSku, 'BOB-')) {
            return false;
        }

        $catName = strtoupper(trim((string) ($product->category?->name ?? '')));
        if ($catName !== '' && str_contains($catName, 'BOBINA EXTRUSI')) {
            return false;
        }

        $supplierIds = array_values(array_unique(array_filter([
            self::LEGACY_SUPPLIER_ID,
            self::resolveFactorySupplierId(),
        ])));
        if (in_array((int) $product->supplier_id, $supplierIds, true)) {
            return true;
        }

        $categoryIds = array_values(array_unique(array_filter([
            self::LEGACY_CATEGORY_ID,
            self::resolveFactoryCategoryId(),
        ])));
        if (in_array((int) $product->category_id, $categoryIds, true)) {
            return true;
        }

        return $product->tags()->whereRaw('UPPER(name) = ?', ['M&F'])->exists();
    }

    /**
     * Format product identity and labeling payload for JSBolsas Pro.
     * Prices/costs of jspos-sales never overwrite factory formula costs/prices
     * (price is sent only as informational pos_reference_price).
     */
    public static function formatProductPayload(Product $product, ?bool $isActiveOverride = null): array
    {
        $product->loadMissing('category');

        $sku = strtoupper(trim((string) ($product->sku ?? '')));
        if ($sku === '') {
            $sku = 'POS-' . $product->id;
        }

        $isActive = $isActiveOverride !== null
            ? $isActiveOverride
            : !$product->trashed();

        return [
            'id' => (int) $product->id,
            'pos_product_id' => (int) $product->id,
            'sku' => $sku,
            'name' => NameNormalizer::uppercase((string) $product->name),
            'category' => $product->category ? $product->category->name : 'BOLSAS',
            'pos_reference_price' => (float) ($product->price ?? 0),
            'is_variable_quantity' => (bool) ($product->is_variable_quantity ?? false),
            'is_active' => $isActive,
            'deleted' => !$isActive,
        ];
    }

    /**
     * Instantly push a single factory product (create/update/delete/restore) to JSBolsas Pro Hub.
     * Uses short timeouts and never throws so POS UI operations never block.
     */
    public static function pushSingleProduct(Product $product, ?bool $isActiveOverride = null): array
    {
        if (!self::isEnabled()) {
            return ['success' => false, 'skipped' => true, 'message' => 'Sincronización con JSBolsas Pro no configurada.'];
        }

        $product->loadMissing('category');
        if (!self::isFactoryProduct($product)) {
            return ['success' => true, 'skipped' => true, 'count' => 0, 'message' => 'Producto no pertenece al catálogo de fábrica.'];
        }

        try {
            $response = Http::withHeaders([
                'X-Sync-Token' => self::token(),
                'Accept' => 'application/json',
            ])
                ->connectTimeout(3)
                ->timeout(5)
                ->post(self::baseUrl() . '/api/sync/pos/products', [
                    'products' => [self::formatProductPayload($product, $isActiveOverride)],
                ]);

            if ($response->successful()) {
                Log::info("[BagCatalogSyncService] Push instantáneo exitoso para producto #{$product->id} ({$product->sku}).");
                return [
                    'success' => true,
                    'count' => 1,
                    'data' => $response->json(),
                    'message' => "Producto '{$product->name}' sincronizado con JSBolsas Pro.",
                ];
            }

            Log::warning("[BagCatalogSyncService] Push instantáneo HTTP {$response->status()} para producto #{$product->id}: " . $response->body());
            return [
                'success' => false,
                'count' => 0,
                'message' => 'JSBolsas Pro respondió HTTP ' . $response->status(),
            ];
        } catch (\Throwable $e) {
            Log::warning("[BagCatalogSyncService] Excepción en push instantáneo producto #{$product->id}: " . $e->getMessage());
            return [
                'success' => false,
                'count' => 0,
                'message' => $e->getMessage(),
            ];
        }
    }

    /**
     * Push a collection of POS factory products in chunks to JSBolsas Pro Hub.
     */
    public static function pushProductsCollection(Collection $products): array
    {
        if (!self::isEnabled()) {
            return ['success' => false, 'count' => 0, 'message' => 'Sincronización con JSBolsas Pro no configurada.'];
        }

        $eligible = $products->filter(fn (Product $p) => self::isFactoryProduct($p))->values();

        // Si existen un producto eliminado y otro activo con el mismo SKU normalizado, no enviar la baja para evitar desactivar el activo
        $activeSkus = [];
        foreach ($eligible as $p) {
            if (!$p->trashed()) {
                $normSku = strtoupper(trim((string) ($p->sku ?? '')));
                if ($normSku !== '') {
                    $activeSkus[$normSku] = true;
                }
            }
        }

        $eligible = $eligible->reject(function (Product $p) use ($activeSkus) {
            if (!$p->trashed()) {
                return false;
            }
            $normSku = strtoupper(trim((string) ($p->sku ?? '')));
            return $normSku !== '' && isset($activeSkus[$normSku]);
        })->sortBy(function (Product $p) {
            return sprintf('%d-%010d', $p->trashed() ? 0 : 1, (int) $p->id);
        })->values();

        $totalCount = $eligible->count();

        if ($totalCount === 0) {
            return [
                'success' => true,
                'count' => 0,
                'created' => 0,
                'updated' => 0,
                'unchanged' => 0,
                'skipped' => 0,
                'message' => 'No hay productos de fábrica para enviar a JSBolsas Pro.',
            ];
        }

        $totalCreated = 0;
        $totalUpdated = 0;
        $totalUnchanged = 0;
        $totalSkipped = 0;

        try {
            foreach ($eligible->chunk(150) as $chunk) {
                $payload = $chunk->map(fn (Product $p) => self::formatProductPayload($p))->values()->all();

                $response = Http::withHeaders([
                    'X-Sync-Token' => self::token(),
                    'Accept' => 'application/json',
                ])
                    ->connectTimeout(5)
                    ->timeout(25)
                    ->post(self::baseUrl() . '/api/sync/pos/products', [
                        'products' => $payload,
                    ]);

                if (!$response->successful()) {
                    Log::error("[BagCatalogSyncService] Error HTTP {$response->status()} en push masivo: " . $response->body());
                    return [
                        'success' => false,
                        'count' => $totalCount,
                        'message' => 'Error devuelto por JSBolsas Pro (HTTP ' . $response->status() . ').',
                    ];
                }

                $data = $response->json() ?? [];
                $totalCreated += (int) ($data['created'] ?? 0);
                $totalUpdated += (int) ($data['updated'] ?? 0);
                $totalUnchanged += (int) ($data['unchanged'] ?? 0);
                $totalSkipped += (int) ($data['skipped'] ?? 0);
            }

            Log::info("[BagCatalogSyncService] Push completado: {$totalCount} evaluados (creados={$totalCreated}, actualizados={$totalUpdated}, sin_cambios={$totalUnchanged}, omitidos={$totalSkipped}).");

            return [
                'success' => true,
                'count' => $totalCount,
                'created' => $totalCreated,
                'updated' => $totalUpdated,
                'unchanged' => $totalUnchanged,
                'skipped' => $totalSkipped,
                'message' => "Enviados {$totalCount} productos a JSBolsas Pro (creados: {$totalCreated}, actualizados: {$totalUpdated}).",
            ];
        } catch (\Throwable $e) {
            Log::error("[BagCatalogSyncService] Excepción de conexión en push masivo: " . $e->getMessage());
            return [
                'success' => false,
                'count' => $totalCount,
                'message' => 'No se pudo conectar con JSBolsas Pro: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Push all factory products from POS to JSBolsas Pro Hub.
     */
    public static function pushAll(): array
    {
        if (!self::isEnabled()) {
            return ['success' => false, 'count' => 0, 'message' => 'Sincronización con JSBolsas Pro no configurada.'];
        }

        $products = self::getFactoryProductsQuery(true)
            ->with(['category', 'tags'])
            ->orderByRaw('CASE WHEN deleted_at IS NOT NULL THEN 0 ELSE 1 END ASC')
            ->orderBy('id')
            ->get();

        return self::pushProductsCollection($products);
    }

    /**
     * Pull new or updated commercial bag products from JSBolsas Pro Hub.
     * Option A behavior:
     * - Existing products: update ONLY name and is_variable_quantity when changed (never overwrite price/cost/stock/visibility).
     * - Brand-new active products: create in BOLSAS / FABRICA BOLSA with price=0, cost=0, stock=0, show_in_sales=false,
     *   then immediately push back their pos_product_id so both hubs stay linked.
     */
    public static function pullProducts(bool $full = false): array
    {
        if (!self::isEnabled()) {
            return ['success' => false, 'count' => 0, 'message' => 'Sincronización con JSBolsas Pro no configurada.'];
        }

        $state = self::readState();
        $query = [];
        if (!$full && !empty($state['last_pull_server_time'])) {
            try {
                $since = Carbon::parse($state['last_pull_server_time'])
                    ->subSeconds(60)
                    ->utc()
                    ->toIso8601String();
                $query['since'] = $since;
            } catch (\Throwable $e) {
                // Ignore corrupted cursor and fall back to full pull
            }
        }

        try {
            $response = Http::withHeaders([
                'X-Sync-Token' => self::token(),
                'Accept' => 'application/json',
            ])
                ->connectTimeout(5)
                ->timeout(25)
                ->get(self::baseUrl() . '/api/sync/pos/products', $query);

            if (!$response->successful()) {
                Log::error("[BagCatalogSyncService] Error HTTP {$response->status()} en pullProducts: " . $response->body());
                return [
                    'success' => false,
                    'count' => 0,
                    'message' => 'Error consultando JSBolsas Pro (HTTP ' . $response->status() . ').',
                ];
            }

            $data = $response->json() ?? [];
            $items = is_array($data['products'] ?? null) ? $data['products'] : [];
            $serverTime = !empty($data['server_time'])
                ? (string) $data['server_time']
                : now()->utc()->toIso8601String();

            $factoryCategoryId = self::resolveFactoryCategoryId();
            $factorySupplierId = self::resolveFactorySupplierId();
            $defaultWarehouseId = Configuration::first()?->default_warehouse_id
                ?? Warehouse::orderBy('id')->value('id');

            $created = 0;
            $updated = 0;
            $unchanged = 0;
            $skipped = 0;
            $createdProducts = [];
            $updatedIds = [];

            DB::transaction(function () use (
                $items,
                $factoryCategoryId,
                $factorySupplierId,
                $defaultWarehouseId,
                &$created,
                &$updated,
                &$unchanged,
                &$skipped,
                &$createdProducts,
                &$updatedIds
            ) {
                foreach ($items as $item) {
                    $rawSku = strtoupper(trim((string) ($item['sku'] ?? '')));
                    $sku = mb_substr($rawSku, 0, 25, 'UTF-8');
                    $incomingCategory = (string) ($item['category'] ?? '');

                    if ($sku === '' || str_starts_with($rawSku, 'BOB-') || stripos($incomingCategory, 'bobina extrusi') !== false) {
                        $skipped++;
                        continue;
                    }

                    $normalizedName = NameNormalizer::uppercase((string) ($item['name'] ?? ''));
                    $truncatedName = mb_substr((string) $normalizedName, 0, 60, 'UTF-8');
                    if ($truncatedName === '') {
                        $skipped++;
                        continue;
                    }

                    $incomingIsVariable = (bool) ($item['is_variable_quantity'] ?? false);
                    $incomingIsActive = !array_key_exists('is_active', $item) || (bool) $item['is_active'];
                    $posId = (isset($item['pos_product_id']) && is_numeric($item['pos_product_id']) && (int) $item['pos_product_id'] > 0)
                        ? (int) $item['pos_product_id']
                        : 0;

                    $existing = null;
                    if ($posId > 0) {
                        $existing = Product::withTrashed()->find($posId);
                    }
                    if (!$existing) {
                        $existing = Product::withTrashed()
                            ->whereRaw('UPPER(TRIM(sku)) = ?', [$sku])
                            ->first();
                    }
                    if (!$existing && $rawSku !== $sku) {
                        $existing = Product::withTrashed()
                            ->whereRaw('UPPER(TRIM(sku)) = ?', [$rawSku])
                            ->first();
                    }

                    if ($existing) {
                        if ($existing->trashed()) {
                            $skipped++;
                            continue;
                        }

                        $currentUpperName = mb_substr(NameNormalizer::uppercase((string) $existing->name), 0, 60, 'UTF-8');
                        $nameChanged = ($currentUpperName !== $truncatedName);
                        $variableChanged = ((bool) $existing->is_variable_quantity !== $incomingIsVariable);

                        if (!$nameChanged && !$variableChanged) {
                            $unchanged++;
                            continue;
                        }

                        $existing->auditEventContext = 'SINCRONIZACIÓN JSBOLSAS';

                        if ($nameChanged) {
                            $nameTaken = Product::withTrashed()
                                ->where('id', '!=', $existing->id)
                                ->whereRaw('UPPER(TRIM(name)) = ?', [$truncatedName])
                                ->exists();

                            if (!$nameTaken) {
                                $existing->name = $truncatedName;
                            }
                        }

                        if ($variableChanged) {
                            $existing->is_variable_quantity = $incomingIsVariable;
                        }

                        if ($existing->isDirty(['name', 'is_variable_quantity'])) {
                            $existing->save();
                            $updatedIds[] = $existing->id;
                            $updated++;
                        } else {
                            $unchanged++;
                        }

                        continue;
                    }

                    // Option A: do not create brand-new rows from already-inactive JSBolsas items
                    if (!$incomingIsActive || !$factoryCategoryId || !$factorySupplierId) {
                        $skipped++;
                        continue;
                    }

                    $candidateName = self::buildUniquePosProductName($truncatedName, $sku);

                    $product = new Product();
                    $product->auditEventContext = 'SINCRONIZACIÓN JSBOLSAS';
                    $product->fill([
                        'sku' => $sku,
                        'name' => $candidateName,
                        'type' => 'physical',
                        'status' => 'available',
                        'cost' => 0,
                        'price' => 0,
                        'manage_stock' => 1,
                        'stock_qty' => 0,
                        'low_stock' => 0,
                        'supplier_id' => $factorySupplierId,
                        'category_id' => $factoryCategoryId,
                        'is_variable_quantity' => $incomingIsVariable,
                        'show_in_sales' => false,
                    ]);
                    $product->save();

                    if ($defaultWarehouseId) {
                        $pw = ProductWarehouse::firstOrNew([
                            'product_id' => $product->id,
                            'warehouse_id' => $defaultWarehouseId,
                        ]);
                        $pw->auditEventContext = 'SINCRONIZACIÓN JSBOLSAS';
                        if (!$pw->exists) {
                            $pw->stock_qty = 0;
                            $pw->save();
                        }
                    }

                    $createdProducts[] = $product;
                    $created++;
                }
            });

            $state['last_pull_server_time'] = $serverTime;
            $state['last_pull_at'] = now()->utc()->toIso8601String();
            self::writeState($state);

            // Link newly created POS IDs back in JSBolsas Pro immediately
            if (!empty($createdProducts)) {
                try {
                    $newCollection = collect($createdProducts)->each(fn (Product $p) => $p->load(['category', 'tags']));
                    self::pushProductsCollection($newCollection);
                } catch (\Throwable $e) {
                    Log::warning('[BagCatalogSyncService] Error devolviendo pos_product_id a JSBolsas: ' . $e->getMessage());
                }
            }

            // Propagate renamed/new products to jspedidos web portal if enabled
            $affectedForVps = array_values(array_unique(array_merge(
                $updatedIds,
                array_map(fn (Product $p) => (int) $p->id, $createdProducts)
            )));

            if (!empty($affectedForVps) && VpsSyncService::isEnabled()) {
                try {
                    app(VpsSyncService::class)->pushProductsByIds($affectedForVps);
                } catch (\Throwable $e) {
                    Log::warning('[BagCatalogSyncService] Error propagando cambios hacia jspedidos VPS: ' . $e->getMessage());
                }
            }

            Log::info("[BagCatalogSyncService] Pull completado: recibidos=" . count($items) . " (creados={$created}, actualizados={$updated}, sin_cambios={$unchanged}, omitidos={$skipped}).");

            return [
                'success' => true,
                'count' => count($items),
                'created' => $created,
                'updated' => $updated,
                'unchanged' => $unchanged,
                'skipped' => $skipped,
                'message' => "Descargados " . count($items) . " productos desde JSBolsas Pro (nuevos: {$created}, actualizados: {$updated}).",
            ];
        } catch (\Throwable $e) {
            Log::error("[BagCatalogSyncService] Excepción en pullProducts: " . $e->getMessage());
            return [
                'success' => false,
                'count' => 0,
                'message' => 'No se pudo conectar con JSBolsas Pro: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Execute full bidirectional synchronization (Push POS -> JSBolsas + Pull JSBolsas -> POS).
     */
    public static function syncBidirectional(bool $fullPull = false): array
    {
        if (!self::isEnabled()) {
            return ['success' => false, 'message' => 'Sincronización con JSBolsas Pro no configurada (BOLSAS_SYNC_URL / BOLSAS_SYNC_TOKEN).'];
        }

        $pushRes = self::pushAll();
        $pullRes = self::pullProducts($fullPull);

        $success = ($pushRes['success'] ?? false) && ($pullRes['success'] ?? false);
        $message = ($pushRes['message'] ?? '') . ' | ' . ($pullRes['message'] ?? '');

        return [
            'success' => $success,
            'push' => $pushRes,
            'pull' => $pullRes,
            'message' => trim($message, ' |'),
        ];
    }

    /**
     * Backwards-compatible manual sync entry point.
     */
    public static function syncAll(): array
    {
        return self::pushAll();
    }

    protected static function buildUniquePosProductName(string $baseName, string $sku): string
    {
        $exists = Product::withTrashed()
            ->whereRaw('UPPER(TRIM(name)) = ?', [$baseName])
            ->exists();

        if (!$exists) {
            return $baseName;
        }

        $suffix = ' [' . mb_substr($sku, 0, 15, 'UTF-8') . ']';
        $maxBaseLen = max(1, 60 - mb_strlen($suffix, 'UTF-8'));
        $candidate = rtrim(mb_substr($baseName, 0, $maxBaseLen, 'UTF-8')) . $suffix;

        return mb_substr($candidate, 0, 60, 'UTF-8');
    }

    protected static function stateFilePath(): string
    {
        return storage_path('app/bolsas_sync_state.json');
    }

    protected static function readState(): array
    {
        $path = self::stateFilePath();
        if (!file_exists($path)) {
            return [];
        }

        $decoded = json_decode((string) @file_get_contents($path), true);
        return is_array($decoded) ? $decoded : [];
    }

    protected static function writeState(array $state): void
    {
        $path = self::stateFilePath();
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        @file_put_contents($path, json_encode($state, JSON_PRETTY_PRINT));
    }
}
