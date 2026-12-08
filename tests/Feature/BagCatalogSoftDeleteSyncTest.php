<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Supplier;
use App\Services\BagCatalogSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BagCatalogSoftDeleteSyncTest extends TestCase
{
    use RefreshDatabase;

    protected string $statePath;
    protected ?string $previousStateBackup = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(\Database\Seeders\CurrencySeeder::class);

        config([
            'services.bolsas_sync.url'   => 'https://bolsas.plasticosmyf.com',
            'services.bolsas_sync.token' => 'test_pos_sync_token',
        ]);

        $this->statePath = storage_path('app/bolsas_sync_state.json');
        if (file_exists($this->statePath)) {
            $this->previousStateBackup = (string) file_get_contents($this->statePath);
        }
    }

    protected function tearDown(): void
    {
        if ($this->previousStateBackup !== null) {
            @file_put_contents($this->statePath, $this->previousStateBackup);
        } elseif (file_exists($this->statePath)) {
            @unlink($this->statePath);
        }

        parent::tearDown();
    }

    protected function seedFactoryTaxonomy(): array
    {
        $factorySupplier = Supplier::forceCreate([
            'id'      => 10,
            'name'    => 'FABRICA BOLSA',
            'address' => 'Zona Ind',
            'phone'   => '111',
        ]);
        $otherSupplier = Supplier::forceCreate([
            'id'      => 99,
            'name'    => 'OTRO PROVEEDOR',
            'address' => 'Caracas',
            'phone'   => '222',
        ]);
        $bagsCategory = Category::forceCreate(['id' => 2, 'name' => 'BOLSAS']);
        $generalCategory = Category::forceCreate(['id' => 1, 'name' => 'GENERAL']);

        return [$factorySupplier, $otherSupplier, $bagsCategory, $generalCategory];
    }

    public function test_push_all_includes_soft_deleted_factory_products_with_is_active_false_and_deleted_true(): void
    {
        [$factorySupplier, $otherSupplier, $bagsCategory, $generalCategory] = $this->seedFactoryTaxonomy();

        $activeBag = Product::create([
            'name'                 => 'BOLSA DE PULPA 20X30 C-15 (3 MILLARES)',
            'sku'                  => 'B042030PULP',
            'cost'                 => 80.10,
            'price'                => 88.11,
            'stock_qty'            => 37,
            'low_stock'            => 0,
            'category_id'          => $bagsCategory->id,
            'supplier_id'          => $factorySupplier->id,
            'is_variable_quantity' => false,
        ]);

        $deletedBag = Product::create([
            'name'                 => 'BOLSA DE PULPA 20X30 C-12 3 MILLARES',
            'sku'                  => 'B04PULP122030',
            'cost'                 => 66.50,
            'price'                => 80.74,
            'stock_qty'            => 0,
            'low_stock'            => 10,
            'category_id'          => $bagsCategory->id,
            'supplier_id'          => $factorySupplier->id,
            'is_variable_quantity' => false,
        ]);
        $deletedBag->delete();

        $deletedNonFactory = Product::create([
            'name'                 => 'REFRESCO DESCONTINUADO',
            'sku'                  => 'BEV-OLD-01',
            'cost'                 => 1.00,
            'price'                => 2.00,
            'stock_qty'            => 0,
            'low_stock'            => 0,
            'category_id'          => $generalCategory->id,
            'supplier_id'          => $otherSupplier->id,
            'is_variable_quantity' => false,
        ]);
        $deletedNonFactory->delete();

        $deletedBobina = Product::create([
            'name'                 => 'BOBINA EXTRUSION INTERNA',
            'sku'                  => 'BOB-001',
            'cost'                 => 10.00,
            'price'                => 15.00,
            'stock_qty'            => 0,
            'low_stock'            => 0,
            'category_id'          => $bagsCategory->id,
            'supplier_id'          => $factorySupplier->id,
            'is_variable_quantity' => true,
        ]);
        $deletedBobina->delete();

        // El filtro por defecto sigue devolviendo solo activos
        $this->assertSame(1, BagCatalogSyncService::getFactoryProductsQuery()->count());
        $this->assertSame(2, BagCatalogSyncService::getFactoryProductsQuery(true)->count());

        Http::preventStrayRequests();
        Http::fake([
            'https://bolsas.plasticosmyf.com/api/sync/pos/products' => Http::response([
                'success'   => true,
                'created'   => 0,
                'updated'   => 2,
                'unchanged' => 0,
                'skipped'   => 0,
            ], 200),
        ]);

        $res = BagCatalogSyncService::pushAll();

        $this->assertTrue($res['success']);
        $this->assertSame(2, $res['count']);

        Http::assertSent(function ($request) use ($activeBag, $deletedBag) {
            if ($request->url() !== 'https://bolsas.plasticosmyf.com/api/sync/pos/products') {
                return false;
            }

            $products = collect($request->data()['products'] ?? [])->keyBy('sku');
            if ($products->count() !== 2) {
                return false;
            }

            $deletedPayload = $products->get('B04PULP122030');
            $activePayload = $products->get('B042030PULP');

            return $deletedPayload !== null
                && (int) $deletedPayload['pos_product_id'] === (int) $deletedBag->id
                && $deletedPayload['is_active'] === false
                && $deletedPayload['deleted'] === true
                && $activePayload !== null
                && (int) $activePayload['pos_product_id'] === (int) $activeBag->id
                && $activePayload['is_active'] === true
                && $activePayload['deleted'] === false
                && !$products->has('BEV-OLD-01')
                && !$products->has('BOB-001');
        });
    }

    public function test_push_all_skips_trashed_product_when_active_product_shares_same_sku(): void
    {
        [$factorySupplier, , $bagsCategory] = $this->seedFactoryTaxonomy();

        $trashedDuplicate = Product::create([
            'name'                 => 'BOLSA PULPA DUPLICADA ELIMINADA',
            'sku'                  => 'B042030PULP',
            'cost'                 => 50.00,
            'price'                => 60.00,
            'stock_qty'            => 0,
            'low_stock'            => 0,
            'category_id'          => $bagsCategory->id,
            'supplier_id'          => $factorySupplier->id,
            'is_variable_quantity' => false,
        ]);
        $trashedDuplicate->delete();

        $activeCurrent = Product::create([
            'name'                 => 'BOLSA DE PULPA 20X30 C-15 ACTIVA',
            'sku'                  => ' b042030pulp ',
            'cost'                 => 80.10,
            'price'                => 88.11,
            'stock_qty'            => 20,
            'low_stock'            => 0,
            'category_id'          => $bagsCategory->id,
            'supplier_id'          => $factorySupplier->id,
            'is_variable_quantity' => false,
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'https://bolsas.plasticosmyf.com/api/sync/pos/products' => Http::response([
                'success'   => true,
                'created'   => 0,
                'updated'   => 1,
                'unchanged' => 0,
                'skipped'   => 0,
            ], 200),
        ]);

        $res = BagCatalogSyncService::pushAll();

        $this->assertTrue($res['success']);
        $this->assertSame(1, $res['count']);

        Http::assertSent(function ($request) use ($activeCurrent) {
            $products = $request->data()['products'] ?? [];
            return count($products) === 1
                && (int) $products[0]['pos_product_id'] === (int) $activeCurrent->id
                && $products[0]['sku'] === 'B042030PULP'
                && $products[0]['is_active'] === true
                && $products[0]['deleted'] === false;
        });
    }

    public function test_push_single_product_sends_deleted_flags_on_delete_and_restore(): void
    {
        [$factorySupplier, , $bagsCategory] = $this->seedFactoryTaxonomy();

        $product = Product::create([
            'name'                 => 'BOLSA DE PULPA 20X30 C-12 3 MILLARES',
            'sku'                  => 'B04PULP122030',
            'cost'                 => 66.50,
            'price'                => 80.74,
            'stock_qty'            => 0,
            'low_stock'            => 0,
            'category_id'          => $bagsCategory->id,
            'supplier_id'          => $factorySupplier->id,
            'is_variable_quantity' => false,
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'https://bolsas.plasticosmyf.com/api/sync/pos/products' => Http::response([
                'success' => true,
                'updated' => 1,
            ], 200),
        ]);

        $product->delete();
        $resDelete = BagCatalogSyncService::pushSingleProduct($product, false);
        $this->assertTrue($resDelete['success']);

        $product->restore();
        $resRestore = BagCatalogSyncService::pushSingleProduct($product, true);
        $this->assertTrue($resRestore['success']);

        $sent = Http::recorded();
        $this->assertCount(2, $sent);

        $firstItem = $sent[0][0]->data()['products'][0];
        $this->assertFalse($firstItem['is_active']);
        $this->assertTrue($firstItem['deleted']);

        $secondItem = $sent[1][0]->data()['products'][0];
        $this->assertTrue($secondItem['is_active']);
        $this->assertFalse($secondItem['deleted']);
    }

    public function test_sync_bidirectional_pushes_soft_deleted_and_never_resurrects_on_pull(): void
    {
        [$factorySupplier, , $bagsCategory] = $this->seedFactoryTaxonomy();

        $deletedBag = Product::create([
            'name'                 => 'BOLSA DE PULPA 20X30 C-12 3 MILLARES',
            'sku'                  => 'B04PULP122030',
            'cost'                 => 66.50,
            'price'                => 80.74,
            'stock_qty'            => 0,
            'low_stock'            => 0,
            'category_id'          => $bagsCategory->id,
            'supplier_id'          => $factorySupplier->id,
            'is_variable_quantity' => false,
        ]);
        $deletedBag->delete();

        Http::preventStrayRequests();
        Http::fake([
            'https://bolsas.plasticosmyf.com/api/sync/pos/products' => function ($request) use ($deletedBag) {
                if ($request->method() === 'POST') {
                    return Http::response([
                        'success'   => true,
                        'created'   => 0,
                        'updated'   => 1,
                        'unchanged' => 0,
                        'skipped'   => 0,
                    ], 200);
                }

                return Http::response([
                    'success'     => true,
                    'server_time' => now()->utc()->toIso8601String(),
                    'products'    => [
                        [
                            'sku'                  => 'B04PULP122030',
                            'pos_product_id'       => $deletedBag->id,
                            'name'                 => 'BOLSA DE PULPA 20X30 C-12 3 MILLARES',
                            'category'             => 'BOLSAS',
                            'is_variable_quantity' => false,
                            'is_active'            => true,
                        ],
                    ],
                ], 200);
            },
            'https://bolsas.plasticosmyf.com/api/sync/pos/products*' => Http::response([
                'success'     => true,
                'server_time' => now()->utc()->toIso8601String(),
                'products'    => [
                    [
                        'sku'                  => 'B04PULP122030',
                        'pos_product_id'       => $deletedBag->id,
                        'name'                 => 'BOLSA DE PULPA 20X30 C-12 3 MILLARES',
                        'category'             => 'BOLSAS',
                        'is_variable_quantity' => false,
                        'is_active'            => true,
                    ],
                ],
            ], 200),
        ]);

        $res = BagCatalogSyncService::syncBidirectional(true);

        $this->assertTrue($res['success']);
        $this->assertSame(1, $res['push']['updated']);
        $this->assertSame(1, $res['pull']['skipped']);
        $this->assertTrue($deletedBag->fresh()->trashed());
    }
}
