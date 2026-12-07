<?php

namespace App\Livewire;

use App\Models\Product;
use Livewire\Component;
use App\Models\Category;
use App\Models\Supplier;
use App\Models\PriceGroup;
use Illuminate\Support\Str;
use Livewire\Attributes\On;
use Livewire\WithPagination;
use App\Livewire\Forms\PostProduct;
use Livewire\Features\SupportFileUploads\WithFileUploads;

class Products extends Component
{
    use WithFileUploads;
    use WithPagination;

    protected $paginationTheme = 'bootstrap';

    // form validation
    public PostProduct $form;

    //operational properties
    public $search, $editing, $tab = 1, $categories, $suppliers, $btnCreateCategory = false, $btnCreateSupplier = false, $catalogueName, $pagination = 6, $showDeleted = false;
    public $search_component = '', $component_search_results = [], $stats = [];
    public $search_target = '', $target_search_results = [];




    public function mount()
    {

        $this->editing = false;

        session(['map' => '', 'child' => '', 'rest' => '', 'pos' => 'Productos']);

        $this->categories = Category::orderBy('name')->get();

        $this->suppliers = Supplier::orderBy('name')->get();
    }


    public function render()
    {
        $this->form->values = session('values', []);

        // Always reload pricing tiers from DB when editing, to survive Livewire re-hydration
        if ($this->form->product_id > 0) {
            $this->form->pricing_tiers = \App\Models\ProductPriceTier::where('product_id', $this->form->product_id)
                ->orderBy('min_qty')
                ->get()
                ->map(fn($t) => ['min_qty' => (float) $t->min_qty, 'price' => (float) $t->price])
                ->toArray();
        }

        $lockedWarehouseId = app(\App\Services\WarehouseContextService::class)->lockedWarehouseId();
        $branchWarehouse = $lockedWarehouseId ? \App\Models\Warehouse::find($lockedWarehouseId) : null;

        return view('livewire.products.products', [
            'products'        => $this->getProducts($lockedWarehouseId),
            'priceGroups'     => \App\Models\PriceGroup::orderBy('name')->get(),
            'branchWarehouse' => $branchWarehouse,
        ]);
    }


    public function updatedSearch()
    {
        $this->resetPage();
    }

    function getProducts(?int $lockedWarehouseId = null)
    {
        //php artisan config:cache

        try {
            $query = Product::query();
            
            if ($this->showDeleted) {
                $query->onlyTrashed();
            }

            if ($lockedWarehouseId) {
                $query->with(['warehouses' => fn($q) => $q->where('warehouses.id', $lockedWarehouseId)]);
            }

            if (!empty($this->search)) {
                return $query->search(trim($this->search))->orderBy('id')->paginate($this->pagination);
            } else {
                return $query->with(['category', 'supplier', 'priceList', 'images'])->orderBy('id')->paginate($this->pagination);
            }
        } catch (\Exception $th) {
            $this->dispatch('noty', msg: "Error al buscar el producto: {$th->getMessage()}");
        }
    }


    function addNew()
    {
        $this->form->cancel();
        $this->editing = true;
        $this->dispatch('update-quill-content', content: '');
    }



    function Edit(Product $product)
    {
        $this->form->cancel();
        $this->editing = true;
        $this->form->product_id = $product->id;
        $this->form->name = $product->name;
        $this->form->sku = $product->sku;
        $this->form->description = $product->description;
        $this->form->type = $product->type;
        $this->form->cost = $product->cost;
        $this->form->price = $product->price;
        $this->form->manage_stock = $product->manage_stock;
        if ($product->is_variable_quantity) {
            $this->form->stock_qty = \App\Models\ProductItem::where('product_id', $product->id)
                ->where('status', 'available')
                ->sum('quantity');
        } else {
            $this->form->stock_qty = $product->stock_qty;
        }
        $this->form->low_stock = $product->low_stock;
        $this->form->max_stock = $product->max_stock;
        $this->form->brand = $product->brand;
        $this->form->presentation = $product->presentation;
        $this->form->category_id = $product->category_id;
        $this->form->supplier_id = $product->supplier_id;
        $this->form->production_target_id = $product->production_target_id;
        $this->search_target = $product->productionTarget->name ?? '';
        $this->form->is_pre_assembled = (bool) $product->is_pre_assembled;
        $this->form->additional_cost = $product->additional_cost;
        $this->form->is_variable_quantity = (bool) $product->is_variable_quantity;
        $this->form->allow_decimal = (bool) $product->allow_decimal;
        $this->form->show_in_sales = (bool) $product->show_in_sales;
        $this->form->is_raw_material = (bool) $product->is_raw_material;
        $this->form->is_variable_price = (bool) $product->is_variable_price;
        $this->form->tags = $product->tags->pluck('name')->implode(',');
        $this->form->values = $product->priceList->toArray();
        
        // Load Freight & Tiers
        $this->form->freight_type = $product->freight_type;
        $this->form->freight_value = $product->freight_value;
        $this->form->pricing_tiers = $product->priceTiers()->orderBy('min_qty')->get()->map(function($tier) {
            return [
                'min_qty' => $tier->min_qty,
                'price' => $tier->price
            ];
        })->toArray();
        $this->form->price_group_id = $product->price_group_id;
        $this->form->saved_images = $product->images->toArray();
        $this->form->gallery = [];

        // Load suppliers
        $this->form->product_suppliers = $product->productSuppliers->map(function($ps) {
            return [
                'supplier_id' => $ps->supplier_id,
                'name' => $ps->supplier->name,
                'cost' => $ps->cost
            ];
        })->toArray();
        
        // Load components
        $this->form->product_components = $product->components->map(function($child) {
            return [
                'child_product_id' => $child->id,
                'name' => $child->name,
                'quantity' => $child->pivot->quantity
            ];
        })->toArray();

        // Load Stock Details
        $warehouses = \App\Models\Warehouse::all();
        $this->form->stock_details = $warehouses->map(function($warehouse) use ($product) {
            if ($product->is_variable_quantity) {
                $stock = \App\Models\ProductItem::where('product_id', $product->id)
                    ->where('warehouse_id', $warehouse->id)
                    ->where('status', 'available')
                    ->sum('quantity');
            } else {
                $stock = $product->warehouses()->where('warehouse_id', $warehouse->id)->first()->pivot->stock_qty ?? 0;
            }
            return [
                'warehouse_id' => $warehouse->id,
                'warehouse_name' => $warehouse->name,
                'stock' => $stock
            ];
        })->toArray();

        // Load Statistics
        $statsService = new \App\Services\ProductStatisticsService();
        $this->stats = [
            'velocity' => $statsService->calculateVelocity($product),
            'last_sale' => $statsService->getLastSale($product),
            'frequency' => $statsService->getSalesFrequency($product),
            'trend' => $statsService->getSalesTrend($product),
            'top_customers' => $statsService->getTopCustomers($product),
            'suggestion' => $statsService->getPurchaseSuggestion($product)
        ];

        $this->editing = true;
        // $this->dispatch('modalCatalogue');

        session(['values' => $product->priceList->toArray()]);
        $this->dispatch('update-quill-content', content: $product->description);
    }

    public function deleteSavedImage($imageId)
    {
        $this->form->deleteSavedImage($imageId);
    }


    function cancel()
    {
        $this->form->cancel();
        $this->editing = false;
        $this->dispatch('update-quill-content', content: '');
    }


    function modal($type)
    {
        if ($type == 'category') {
            $this->btnCreateSupplier = false;
            $this->btnCreateCategory = true;
        } else {
            $this->btnCreateSupplier = true;
            $this->btnCreateCategory = false;
        }
        $this->dispatch('modalCatalogue');
    }


    function createCatalogue()
    {
        // Simple check based on what is being created
        if ($this->btnCreateSupplier) {
             $this->authorize('suppliers.create');
        } else {
             $this->authorize('categories.create');
        }

        if (empty($this->catalogueName)) {
            $this->dispatch('error', msg: 'Ingresa el nombre ' . $this->btnCreateSupplier ? ' del Proveedor' : ' de la Categoría');
            return;
        }

        //create supplier
        if ($this->btnCreateSupplier) {
            $sup = Supplier::create([
                'name' => $this->catalogueName
            ]);

            $this->suppliers = Supplier::orderBy('name')->get();
            $this->form->supplier_id =    $sup->id;
        }
        //create category
        else {
            $cat = Category::create([
                'name' => $this->catalogueName
            ]);
            $this->categories = Category::orderBy('name')->get();
            $this->form->category_id =  $cat->id; //$this->categories->last()->id;
        }
        $this->reset('catalogueName');
        $this->dispatch('close-modal');
        $this->dispatch('noty', msg: $this->btnCreateSupplier ? 'Proveedor registrado' : 'Categoría agregada');
    }



    public function storeTempPrice()
    {
        // Limpiar y normalizar posibles comas a puntos decimales
        $cleanPrice = str_replace(',', '.', trim(strval($this->form->value)));

        // Validar que el valor sea un número positivo mayor a cero con un máximo de cuatro decimales (de 1 a 4 decimales o entero)
        $validator = validator(
            ['price' => $cleanPrice],
            ['price' => ['required', 'numeric', 'gt:0', 'regex:/^\d+(\.\d{1,4})?$/']]
        );

        if ($validator->fails()) {
            $this->form->value = '';
            $this->dispatch('noty', msg: '¡El valor debe ser un número positivo con un máximo de cuatro decimales!');
            return;
        }

        $numericPrice = floatval($cleanPrice);

        // Validar que el valor no esté repetido (comparando numéricamente para evitar que 5.20 y 5.2 choquen o se dupliquen)
        $existingPrices = array_map(function ($item) {
            return floatval($item['price'] ?? 0);
        }, $this->form->values);

        if (!in_array($numericPrice, $existingPrices)) {
            $newId = Str::uuid()->toString();
            $this->form->values[] = [
                'id' => $newId, 
                'price' => $cleanPrice
            ];
            $this->form->value = ''; // limpiar property después de agregar
            session(['values' => $this->form->values]); // Guardar los valores en sesión
            $this->dispatch('noty', msg: 'Precio agregado correctamente');
        } else {
            $this->dispatch('noty', msg: '¡El precio ya existe!');
        }
        // $this->tab = 4;
    }

    public function removeTempPrice($id)
    {
        $this->form->values = array_values(array_filter($this->form->values, function ($item) use ($id) {
            return (string)($item['id'] ?? '') !== (string)$id;
        }));

        // actualizar los valores en sesión después de eliminar
        session(['values' => $this->form->values]);
        $this->dispatch('noty', msg: 'Precio eliminado correctamente');

        // $this->tab = 4;
    }

    public function addSupplier()
    {
        $this->validate([
            'form.temp_supplier_id' => 'required|not_in:0',
            'form.supplier_cost' => 'required|numeric|min:0'
        ]);

        // Check if supplier already exists in the list
        $exists = collect($this->form->product_suppliers)->contains('supplier_id', $this->form->temp_supplier_id);

        if ($exists) {
            $this->dispatch('noty', msg: 'El proveedor ya está agregado a la lista');
            return;
        }

        $supplier = Supplier::find($this->form->temp_supplier_id);

        $this->form->product_suppliers[] = [
            'supplier_id' => $this->form->temp_supplier_id,
            'name' => $supplier->name,
            'cost' => $this->form->supplier_cost
        ];

        $this->form->supplier_cost = '';
        $this->form->temp_supplier_id = 0; // Reset selection
        $this->dispatch('noty', msg: 'Proveedor agregado correctamente');
    }

    public function removeSupplier($index)
    {
        unset($this->form->product_suppliers[$index]);
        $this->form->product_suppliers = array_values($this->form->product_suppliers);
        $this->dispatch('noty', msg: 'Proveedor eliminado correctamente');
        $this->dispatch('noty', msg: 'Proveedor eliminado correctamente');
    }

    public function updatedSearchComponent()
    {
        if (strlen($this->search_component) > 2) {
            $this->component_search_results = Product::search($this->search_component)
                ->take(10)
                ->get();
        } else {
            $this->component_search_results = [];
        }
    }

    public function addComponent($productId, $name)
    {
        // Check if already exists
        $exists = collect($this->form->product_components)->contains('child_product_id', $productId);
        if ($exists) {
            $this->dispatch('noty', msg: 'El componente ya está en la lista');
            return;
        }

        // Prevent adding itself
        if ($this->form->product_id == $productId && $this->form->product_id != 0) {
            $this->dispatch('noty', msg: 'No puedes agregar el mismo producto como componente');
            return;
        }

        $this->form->product_components[] = [
            'child_product_id' => $productId,
            'name' => $name,
            'quantity' => 1
        ];

        $this->search_component = '';
        $this->component_search_results = [];
        $this->calculateCompositeCost();
        $this->dispatch('noty', msg: 'Componente agregado');
    }

    public function updatedSearchTarget()
    {
        if (strlen($this->search_target) > 2) {
            $this->target_search_results = Product::search($this->search_target)
                ->take(10)
                ->get();
        } else {
            $this->target_search_results = [];
        }
    }

    public function setTargetProduct($productId, $name)
    {
        $this->form->production_target_id = $productId;
        $this->search_target = $name;
        $this->target_search_results = [];
    }

    public function removeTargetProduct()
    {
        $this->form->production_target_id = null;
        $this->search_target = '';
        $this->target_search_results = [];
    }

    public function removeComponent($index)
    {
        unset($this->form->product_components[$index]);
        $this->form->product_components = array_values($this->form->product_components);
        $this->calculateCompositeCost();
        $this->dispatch('noty', msg: 'Componente eliminado');
    }

    public function updateComponentQty($index, $qty)
    {
        if ($qty > 0) {
            $this->form->product_components[$index]['quantity'] = $qty;
            $this->calculateCompositeCost();
        }
    }

    public function calculateCompositeCost()
    {
        $totalCost = 0;
        foreach ($this->form->product_components as $component) {
            $childProduct = Product::find($component['child_product_id']);
            if ($childProduct) {
                $totalCost += $childProduct->cost * $component['quantity'];
            }
        }
        
        $totalCost += floatval($this->form->additional_cost);
        $this->form->cost = round($totalCost, 4);
    }

    public function updatedFormAdditionalCost()
    {
        $this->calculateCompositeCost();
    }




    function Store()
    {
        $this->authorize('products.create');
        try {
            $this->resetErrorBag();
            $product = $this->form->store();

            if ($product instanceof Product) {
                try {
                    app(\App\Services\VpsSyncService::class)->pushSingleProduct($product);
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning("Instant product store VPS sync failed: " . $e->getMessage());
                }

                $this->syncBolsasProductSafe($product, null, 'store');
            }

            $this->dispatch('noty', msg: 'PRODUCTO CREADO');
            // Stay on form, switch to edit mode
            $this->Edit($product);

            //
        } catch (\Exception $th) {
            $this->dispatch('noty', msg: "Error al intentar crear el producto \n  {$th->getMessage()} ");
        }
    }

    function Update()
    {
        $this->authorize('products.edit');
        // dd($this->form);
        // dd($this->form);
        try {
            $this->resetErrorBag();

            $this->form->update();

            $updatedProduct = Product::find($this->form->product_id);
            if ($updatedProduct) {
                try {
                    app(\App\Services\VpsSyncService::class)->pushSingleProduct($updatedProduct);
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning("Instant product update VPS sync failed: " . $e->getMessage());
                }

                $this->syncBolsasProductSafe($updatedProduct, null, 'update');
            }

            $this->dispatch('noty', msg: 'PRODUCTO ACTUALIZADO');

            // $this->editing = false;

            //
        } catch (\Exception $th) {
            $this->dispatch('noty', msg: "Error al intentar actualizar el producto \n  {$th->getMessage()} ");
        }
    }


    #[On('quilContent')]
    public function setDescription($content)
    {
        $this->form->description = $content;
    }


    #[On('Destroy')]
    public function Destroy($id)
    {
        $this->authorize('products.delete');
        try {
            $product = Product::find($id);

            if ($product) {

                // delete all images
                $product->images()->each(function ($img) {
                    unlink('storage/products/' . $img->file);
                });

                // eliminar las relaciones
                $product->images()->delete();


                // delete from db
                $product->delete();

                $this->syncBolsasProductSafe($product, false, 'delete');

                $this->resetPage();


                $this->dispatch('noty', msg: 'PRODUCTO ELIMINADO CORRECTAMENTE');
            }
        } catch (\Exception $th) {
            $this->dispatch('noty', msg: "Error al intentar eliminar el producto \n {$th->getMessage()}");
        }
    }


    public function Restore($id)
    {
        $this->authorize('products.edit');
        try {
            $product = Product::withTrashed()->find($id);
            if ($product) {
                $product->restore();
                $this->syncBolsasProductSafe($product, true, 'restore');

                $this->dispatch('noty', msg: 'PRODUCTO RESTAURADO CORRECTAMENTE');
            }
        } catch (\Exception $th) {
            $this->dispatch('noty', msg: "Error al intentar restaurar el producto \n {$th->getMessage()}");
        }
    }


    public function addPriceTier($qty, $price)
    {
        $this->form->addPriceTier($qty, $price);
    }

    public function removePriceTier($index)
    {
        $this->form->removePriceTier($index);
    }

    public function updateStockDetail($index, $newQty)
    {
        try {
            // Validate input
            if (!is_numeric($newQty) || $newQty < 0) {
                $this->dispatch('noty', msg: 'Cantidad inválida');
                return;
            }

            $detail = $this->form->stock_details[$index] ?? null;

            if (!$detail || !$this->form->product_id) {
                return;
            }

            $warehouseId = $detail['warehouse_id'];
            $productId = $this->form->product_id;

            // Update DB
            $pw = \App\Models\ProductWarehouse::firstOrNew(
                ['product_id' => $productId, 'warehouse_id' => $warehouseId]
            );
            $pw->auditEventContext = 'EDICIÓN MANUAL';
            $pw->stock_qty = $newQty;
            $pw->save();

            // Update local state
            $this->form->stock_details[$index]['stock'] = $newQty;

            // Update local total for reference (optional, or just removing the override)
            // But we MUST check if this is the DEFAULT warehouse
            $config = \App\Models\Configuration::first();
            $defaultWarehouseId = $config->default_warehouse_id ?? \App\Models\Warehouse::first()->id;

            // Only update the main product stock if we modified the DEFAULT warehouse
            if ($warehouseId == $defaultWarehouseId) {
                $this->form->stock_qty = $newQty;

                // Update main product stock
                $product = Product::find($productId);
                if ($product) {
                    $product->stock_qty = $newQty;
                    $product->save();
                }
            }
            
            // Recalculate total for display in "TOTAL" row
            // We do not overwrite $this->form->stock_qty with TOTAL anymore


            $this->dispatch('noty', msg: 'Stock actualizado');

        } catch (\Exception $e) {
            $this->dispatch('noty', msg: 'Error al actualizar stock: ' . $e->getMessage());
        }
    }

    #[On('refreshProductStock')]
    public function refreshProductStock()
    {
        if ($this->form->product_id) {
            $product = Product::find($this->form->product_id);
            if ($product) {
                if ($product->is_variable_quantity) {
                    $this->form->stock_qty = \App\Models\ProductItem::where('product_id', $product->id)
                        ->where('status', 'available')
                        ->sum('quantity');
                } else {
                    $this->form->stock_qty = $product->stock_qty;
                }
                
                // Reload Stock Details
                $warehouses = \App\Models\Warehouse::all();
                $this->form->stock_details = $warehouses->map(function($warehouse) use ($product) {
                    if ($product->is_variable_quantity) {
                        $stock = \App\Models\ProductItem::where('product_id', $product->id)
                            ->where('warehouse_id', $warehouse->id)
                            ->where('status', 'available')
                            ->sum('quantity');
                    } else {
                        $stock = $product->warehouses()->where('warehouse_id', $warehouse->id)->first()->pivot->stock_qty ?? 0;
                    }
                    return [
                        'warehouse_id' => $warehouse->id,
                        'warehouse_name' => $warehouse->name,
                        'stock' => $stock
                    ];
                })->toArray();
            }
        }
    }

    protected function syncBolsasProductSafe(Product $product, ?bool $isActiveOverride = null, string $action = 'sync'): void
    {
        try {
            if (\App\Services\BagCatalogSyncService::isEnabled()) {
                \App\Services\BagCatalogSyncService::pushSingleProduct($product, $isActiveOverride);
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning("Instant product {$action} JSBolsas sync failed: " . $e->getMessage());
        }
    }

    public function syncToJsBolsas()
    {
        if (!\App\Services\BagCatalogSyncService::isEnabled()) {
            $this->dispatch('noty', msg: 'La sincronización con JSBolsas Pro no está configurada (BOLSAS_SYNC_URL / BOLSAS_SYNC_TOKEN).', type: 'error');
            return;
        }

        $result = \App\Services\BagCatalogSyncService::syncBidirectional(true);
        $this->dispatch('noty', msg: $result['message'], type: $result['success'] ? 'success' : 'error');
    }
}

