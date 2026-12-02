<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderDetail;
use App\Models\OrderHistoryLog;
use App\Models\Product;
use App\Models\Configuration;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;

class VpsSyncService
{
    protected string $baseUrl;
    protected ?string $token;

    public function __construct()
    {
        $this->baseUrl = rtrim((string) (config('services.vps_sync.url') ?: env('VPS_SYNC_URL', '')), '/');
        $this->token = (string) (config('services.vps_sync.token') ?: env('VPS_SYNC_TOKEN', ''));
    }

    public static function isEnabled(): bool
    {
        $url = trim((string) (config('services.vps_sync.url') ?: env('VPS_SYNC_URL', '')));
        $token = trim((string) (config('services.vps_sync.token') ?: env('VPS_SYNC_TOKEN', '')));

        return $url !== '' && $token !== '';
    }

    public function isConfigured(): bool
    {
        return !empty($this->baseUrl) && !empty($this->token);
    }

    /**
     * Send active catalog products to the VPS portal
     */
    public function pushCatalog(): array
    {
        if (!$this->isConfigured()) {
            return ['success' => false, 'message' => 'Sincronización con portal web no configurada (VPS_SYNC_URL / VPS_SYNC_TOKEN).'];
        }

        $ctx = $this->resolveStockReservationContext();

        $products = Product::with(['category', 'images'])
            ->get()
            ->map(fn ($p) => $this->formatProductPayload($p, $ctx['check_stock_reservation'], $ctx['reserved']))
            ->toArray();

        try {
            $response = Http::withHeaders([
                'X-Sync-Token' => $this->token,
                'Accept' => 'application/json',
            ])->timeout(60)->post("{$this->baseUrl}/api/sync/catalog", [
                'full' => true,
                'check_stock_reservation' => $ctx['check_stock_reservation'],
                'products' => $products,
            ]);

            if ($response->successful()) {
                Log::info("VPS Sync: Catálogo enviado con éxito (" . count($products) . " productos).");
                return ['success' => true, 'count' => count($products), 'data' => $response->json()];
            }

            Log::error("VPS Sync Error Catalog: " . $response->body());
            return ['success' => false, 'message' => $response->body()];
        } catch (\Exception $e) {
            Log::error("VPS Sync Exception Catalog: " . $e->getMessage());
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Send customers with passwords and pricing configurations to the VPS portal
     */
    public function pushCustomers(): array
    {
        if (!$this->isConfigured()) {
            return ['success' => false, 'message' => 'Sincronización con portal web no configurada (VPS_SYNC_URL / VPS_SYNC_TOKEN).'];
        }

        // Only send customers that can log in (have password) or all customers
        $customers = Customer::with(['latestCustomerConfig', 'dispatchRoute'])
            ->get()
            ->map(fn ($c) => $this->formatCustomerPayload($c))
            ->toArray();

        try {
            $response = Http::withHeaders([
                'X-Sync-Token' => $this->token,
                'Accept' => 'application/json',
            ])->timeout(60)->post("{$this->baseUrl}/api/sync/customers", [
                'customers' => $customers,
            ]);

            if ($response->successful()) {
                Log::info("VPS Sync: Clientes enviados con éxito (" . count($customers) . " clientes).");
                return ['success' => true, 'count' => count($customers), 'data' => $response->json()];
            }

            Log::error("VPS Sync Error Customers: " . $response->body());
            return ['success' => false, 'message' => $response->body()];
        } catch (\Exception $e) {
            Log::error("VPS Sync Exception Customers: " . $e->getMessage());
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Resolve POS order reservation switch and total reserved units per product
     */
    protected function resolveStockReservationContext(?array $productIds = null): array
    {
        $config = Configuration::first();
        $checkReservation = (bool) ($config->check_stock_reservation ?? false);
        $reservedByProduct = [];

        if ($checkReservation) {
            $query = OrderDetail::query()
                ->whereHas('order', function ($q) {
                    $q->whereNotIn('status', ['paid', 'returned', 'cancelled', 'annulled', 'processed', 'deleted']);
                });

            if ($productIds !== null) {
                if (empty($productIds)) {
                    return ['check_stock_reservation' => true, 'reserved' => []];
                }
                $query->whereIn('product_id', $productIds);
            }

            $reservedByProduct = $query
                ->selectRaw('product_id, SUM(quantity) as reserved_qty')
                ->groupBy('product_id')
                ->pluck('reserved_qty', 'product_id')
                ->map(fn ($v) => (float) $v)
                ->all();
        }

        return [
            'check_stock_reservation' => $checkReservation,
            'reserved' => $reservedByProduct,
        ];
    }

    /**
     * Format a product record for the sync payload
     */
    protected function formatProductPayload(Product $p, bool $checkReservation = false, array $reservedByProduct = []): array
    {
        $managesStock = (bool) ($p->manage_stock ?? true) && (($p->type ?? 'physical') !== 'service');
        $physicalStock = (float) $p->stock_qty;
        $effectiveStock = ($managesStock && $checkReservation)
            ? max(0.0, $physicalStock - (float) ($reservedByProduct[$p->id] ?? 0.0))
            : $physicalStock;

        return [
            'id' => $p->id,
            'sku' => $p->sku,
            'name' => $p->name,
            'price' => (float) $p->price,
            'freight_type' => $p->freight_type ?? 'none',
            'freight_value' => (float) ($p->freight_value ?? 0),
            'stock_qty' => $effectiveStock,
            'manage_stock' => $managesStock,
            'photo' => $p->photo,
            'category_name' => $p->category ? $p->category->name : null,
            'status' => $p->status,
            'show_in_sales' => (bool) $p->show_in_sales,
        ];
    }

    /**
     * Format a customer record with pricing configuration and active dispatch route
     */
    protected function formatCustomerPayload(Customer $c): array
    {
        $config = $c->latestCustomerConfig;
        $route = $c->dispatchRoute;
        $activeRoute = ($route && ($route->is_active ?? true)) ? $route : null;

        return [
            'id' => $c->id,
            'name' => $c->name,
            'taxpayer_id' => $c->taxpayer_id,
            'email' => $c->email,
            'phone' => $c->phone,
            'password' => $c->password, // Already bcrypt hashed
            'address' => $c->address,
            'city' => $c->city,
            'seller_id' => $c->seller_id,
            'dispatch_route' => $activeRoute ? [
                'name' => $activeRoute->name,
                'route_type' => $activeRoute->route_type,
                'dispatch_day' => $activeRoute->dispatch_day,
                'cutoff_day' => $activeRoute->cutoff_day,
                'cutoff_time' => $activeRoute->cutoff_time,
            ] : null,
            'config' => $config ? [
                'commission_percent' => (float) $config->commission_percent,
                'freight_percent' => (float) $config->freight_percent,
                'exchange_diff_percent' => (float) $config->exchange_diff_percent,
                'base_markup_percent' => (float) ($config->base_markup_percent ?? 0),
            ] : null,
        ];
    }

    /**
     * Send active administrators and operators to the VPS portal
     */
    public function pushAdmins(): array
    {
        if (!$this->isConfigured()) {
            return ['success' => false, 'message' => 'Sincronización con portal web no configurada (VPS_SYNC_URL / VPS_SYNC_TOKEN).'];
        }

        $admins = \App\Models\User::where('status', 'Active')
            ->whereIn('profile', ['Super Admin', 'Administrador', 'Admin'])
            ->get()
            ->map(function ($u) {
                return [
                    'id' => $u->id,
                    'name' => $u->name,
                    'email' => $u->email,
                    'password' => $u->password, // Exact bcrypt hash
                ];
            })
            ->toArray();

        try {
            $response = Http::withHeaders([
                'X-Sync-Token' => $this->token,
                'Accept' => 'application/json',
            ])->timeout(30)->post("{$this->baseUrl}/api/sync/admins", [
                'admins' => $admins,
            ]);

            if ($response->successful()) {
                Log::info("VPS Sync: Administradores enviados con éxito (" . count($admins) . " usuarios).");
                return ['success' => true, 'count' => count($admins), 'data' => $response->json()];
            }

            Log::error("VPS Sync Error Admins: " . $response->body());
            return ['success' => false, 'message' => $response->body()];
        } catch (\Exception $e) {
            Log::error("VPS Sync Exception Admins: " . $e->getMessage());
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Pull pending customer orders from the VPS portal and insert into local jspos-sales
     */
    public function pullPendingOrders(): array
    {
        if (!$this->isConfigured()) {
            return ['success' => false, 'message' => 'Sincronización con portal web no configurada (VPS_SYNC_URL / VPS_SYNC_TOKEN).'];
        }

        try {
            $response = Http::withHeaders([
                'X-Sync-Token' => $this->token,
                'Accept' => 'application/json',
            ])->timeout(30)->get("{$this->baseUrl}/api/sync/orders/pending");

            if (!$response->successful()) {
                Log::error("VPS Sync Error Pull Orders: " . $response->body());
                return ['success' => false, 'message' => $response->body()];
            }

            $data = $response->json();
            $pendingOrders = $data['orders'] ?? [];
            $ingestedCount = 0;
            $affectedProductIds = [];

            foreach ($pendingOrders as $vpsOrder) {
                $orderProductIds = collect($vpsOrder['details'] ?? [])->pluck('product_id')->all();

                DB::beginTransaction();
                try {
                    $customer = Customer::find($vpsOrder['customer_id']);
                    $assignedSellerId = ($customer && $customer->seller_id) ? $customer->seller_id : 1;
                    $customerName = $customer ? $customer->name : ($vpsOrder['customer']['name'] ?? 'Cliente Web');

                    $config = Configuration::lockForUpdate()->first();
                    $routeName = ($customer && $customer->dispatchRoute) ? $customer->dispatchRoute->name : 'General';
                    $deliveryNote = ($vpsOrder['delivery_type'] ?? 'route') === 'pickup'
                        ? '🏢 [RETIRO EN SEDE]'
                        : '🚚 [RUTA: ' . $routeName . ']';
                    $orderNotes = "{$deliveryNote} Pedido Web [{$vpsOrder['vps_order_number']}]. " . ($vpsOrder['notes'] ?? '');

                    // Check if this web order already exists in POS (customer re-submitted after draft edit)
                    $existingOrder = null;
                    if (!empty($vpsOrder['pos_order_number'])) {
                        $existingOrder = Order::where('order_number', $vpsOrder['pos_order_number'])
                            ->where('status', '!=', 'deleted')
                            ->first();
                    }
                    if (!$existingOrder && !empty($vpsOrder['vps_order_number'])) {
                        $existingOrder = Order::where('notes', 'like', "%[{$vpsOrder['vps_order_number']}]%")
                            ->where('status', '!=', 'deleted')
                            ->first();
                    }

                    if ($existingOrder) {
                        $oldDetails = OrderDetail::with('product')->where('order_id', $existingOrder->id)->get();
                        $orderProductIds = array_merge($orderProductIds, $oldDetails->pluck('product_id')->all());
                        $oldByPid = [];
                        foreach ($oldDetails as $od) {
                            $pid = $od->product_id;
                            $prodName = $od->product ? $od->product->name : "Producto #{$pid}";
                            if (!isset($oldByPid[$pid])) {
                                $oldByPid[$pid] = ['qty' => 0.0, 'name' => $prodName];
                            }
                            $oldByPid[$pid]['qty'] += (float) $od->quantity;
                        }

                        $newByPid = [];
                        foreach ($vpsOrder['details'] ?? [] as $detail) {
                            $pid = $detail['product_id'];
                            $newByPid[$pid] = ($newByPid[$pid] ?? 0.0) + (float) $detail['quantity'];
                        }

                        $changes = [];
                        foreach ($oldByPid as $pid => $oldInfo) {
                            if (!isset($newByPid[$pid])) {
                                $changes[] = "QUITÓ: {$oldInfo['name']} (Cant: {$oldInfo['qty']})";
                            }
                        }
                        foreach ($newByPid as $pid => $newQty) {
                            $product = Product::find($pid);
                            $prodName = $product ? $product->name : ($oldByPid[$pid]['name'] ?? "Producto #{$pid}");
                            if (!isset($oldByPid[$pid])) {
                                $changes[] = "AGREGÓ: {$prodName} (Cant: {$newQty})";
                            } elseif (abs($oldByPid[$pid]['qty'] - $newQty) > 0.0001) {
                                $changes[] = "CAMBIÓ: {$prodName} ({$oldByPid[$pid]['qty']} -> {$newQty})";
                            }
                        }

                        // Restore any reserved variable product items before replacing details
                        foreach ($oldDetails as $oldDetail) {
                            if (!empty($oldDetail->metadata)) {
                                $meta = json_decode($oldDetail->metadata, true);
                                if (isset($meta['product_item_id'])) {
                                    $pi = \App\Models\ProductItem::find($meta['product_item_id']);
                                    if ($pi && $pi->status === 'reserved') {
                                        $pi->status = 'available';
                                        $pi->save();
                                    }
                                }
                            }
                        }

                        $existingOrder->update([
                            'status' => 'pending',
                            'total' => (float) $vpsOrder['total'],
                            'items' => count($vpsOrder['details'] ?? []),
                            'notes' => $orderNotes,
                        ]);

                        $existingOrder->details()->delete();

                        foreach ($vpsOrder['details'] ?? [] as $detail) {
                            $product = Product::find($detail['product_id']);
                            $regularPrice = $product ? (float) $product->price : (float) $detail['regular_price'];

                            OrderDetail::create([
                                'order_id' => $existingOrder->id,
                                'product_id' => $detail['product_id'],
                                'quantity' => (float) $detail['quantity'],
                                'regular_price' => $regularPrice,
                                'sale_price' => (float) $detail['sale_price'],
                                'discount' => 0,
                                'warehouse_id' => $config->default_warehouse_id ?? 1,
                            ]);
                        }

                        OrderHistoryLog::create([
                            'order_id' => $existingOrder->id,
                            'user_id' => $assignedSellerId,
                            'action' => 'updated_from_vps',
                            'description' => count($changes) > 0
                                ? implode(', ', $changes)
                                : "Pedido reenviado desde Portal Web ({$vpsOrder['vps_order_number']}) sin cambios en productos.",
                            'details' => [
                                'source' => 'vps',
                                'actor_name' => "Cliente: {$customerName} (Portal Web)",
                                'vps_order_id' => $vpsOrder['id'],
                                'vps_order_number' => $vpsOrder['vps_order_number'],
                                'changes' => $changes,
                                'items_count' => count($vpsOrder['details'] ?? []),
                                'total' => (float) $vpsOrder['total'],
                            ],
                        ]);

                        $posOrderNumber = $existingOrder->order_number;
                    } else {
                        // Correlative Order Sequence for brand-new web orders
                        $config->order_sequence += 1;
                        $config->save();
                        $posOrderNumber = 'P' . str_pad($config->order_sequence, 8, '0', STR_PAD_LEFT);

                        $localOrder = Order::create([
                            'order_number' => $posOrderNumber,
                            'customer_id' => $vpsOrder['customer_id'],
                            'user_id' => $assignedSellerId,
                            'status' => 'pending', // Pending for office review
                            'total' => (float) $vpsOrder['total'],
                            'items' => count($vpsOrder['details'] ?? []),
                            'notes' => $orderNotes,
                            'discount' => 0,
                        ]);

                        $initialItems = [];
                        foreach ($vpsOrder['details'] ?? [] as $detail) {
                            $product = Product::find($detail['product_id']);
                            $regularPrice = $product ? (float) $product->price : (float) $detail['regular_price'];
                            $prodName = $product ? $product->name : "Producto #{$detail['product_id']}";
                            $qty = (float) $detail['quantity'];

                            OrderDetail::create([
                                'order_id' => $localOrder->id,
                                'product_id' => $detail['product_id'],
                                'quantity' => $qty,
                                'regular_price' => $regularPrice,
                                'sale_price' => (float) $detail['sale_price'],
                                'discount' => 0,
                                'warehouse_id' => $config->default_warehouse_id ?? 1,
                            ]);

                            $initialItems[] = "AGREGÓ: {$prodName} (Cant: {$qty})";
                        }

                        OrderHistoryLog::create([
                            'order_id' => $localOrder->id,
                            'user_id' => $assignedSellerId,
                            'action' => 'created_from_vps',
                            'description' => "Pedido {$vpsOrder['vps_order_number']} enviado desde Portal Web"
                                . (count($initialItems) > 0 ? ': ' . implode(', ', $initialItems) : '.'),
                            'details' => [
                                'source' => 'vps',
                                'actor_name' => "Cliente: {$customerName} (Portal Web)",
                                'vps_order_id' => $vpsOrder['id'],
                                'vps_order_number' => $vpsOrder['vps_order_number'],
                                'items_count' => count($vpsOrder['details'] ?? []),
                                'total' => (float) $vpsOrder['total'],
                            ],
                        ]);
                    }

                    DB::commit();

                    // Send Acknowledgment back to VPS
                    Http::withHeaders([
                        'X-Sync-Token' => $this->token,
                        'Accept' => 'application/json',
                    ])->timeout(15)->post("{$this->baseUrl}/api/sync/orders/{$vpsOrder['id']}/ack", [
                        'pos_order_number' => $posOrderNumber,
                    ]);

                    $affectedProductIds = array_merge($affectedProductIds, $orderProductIds);
                    $ingestedCount++;
                    Log::info("VPS Sync: Orden {$vpsOrder['vps_order_number']} sincronizada en POS como {$posOrderNumber}");
                } catch (\Exception $e) {
                    DB::rollBack();
                    Log::error("Error procesando orden VPS ID {$vpsOrder['id']}: " . $e->getMessage());
                }
            }

            if (!empty($affectedProductIds)) {
                try {
                    $this->pushProductsByIds($affectedProductIds);
                } catch (\Throwable $e) {
                    Log::warning("VPS Sync PushProductsAfterPull Warning: " . $e->getMessage());
                }
            }

            return ['success' => true, 'ingested_orders' => $ingestedCount];
        } catch (\Exception $e) {
            Log::error("VPS Sync Exception Pull Orders: " . $e->getMessage());
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Fetch orders that have requested editing on the VPS portal
     */
    public function getEditRequestedOrders(): array
    {
        if (!$this->isConfigured()) {
            return [];
        }

        try {
            $response = Http::withHeaders([
                'X-Sync-Token' => $this->token,
                'Accept' => 'application/json',
            ])->timeout(10)->get("{$this->baseUrl}/api/sync/orders/edit-requests");

            if ($response->successful()) {
                return $response->json('orders', []);
            }
            return [];
        } catch (\Exception $e) {
            Log::warning("VPS Sync Warning getEditRequestedOrders: " . $e->getMessage());
            return [];
        }
    }

    /**
     * Notify VPS that an order was reverted to draft by the office
     */
    public function notifyOrderRevertedToDraft(Order $order): array
    {
        if (!$this->isConfigured()) {
            return ['success' => false, 'message' => 'Sincronización con portal web no configurada (VPS_SYNC_URL / VPS_SYNC_TOKEN).'];
        }

        // Extract ORD-VPS number from notes if present
        $vpsOrderNumber = null;
        if (preg_match('/(ORD-VPS-[A-Z0-9\-]+)/', (string)$order->notes, $matches)) {
            $vpsOrderNumber = $matches[1];
        }

        try {
            $response = Http::withHeaders([
                'X-Sync-Token' => $this->token,
                'Accept' => 'application/json',
            ])->timeout(15)->post("{$this->baseUrl}/api/sync/orders/revert-draft", [
                'vps_order_number' => $vpsOrderNumber,
                'pos_order_number' => $order->order_number,
            ]);

            if ($response->successful()) {
                Log::info("VPS Sync: Orden {$vpsOrderNumber} ({$order->order_number}) revertida a borrador en VPS.");
                return ['success' => true, 'data' => $response->json()];
            }

            Log::warning("VPS Sync revert-draft response: " . $response->body());
            return ['success' => false, 'message' => $response->body()];
        } catch (\Exception $e) {
            Log::error("VPS Sync Exception notifyOrderRevertedToDraft: " . $e->getMessage());
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Notify VPS portal when a web order is invoiced or deleted/cancelled in local POS
     */
    public function notifyOrderStatus(Order $order, string $status, ?string $invoiceNumber = null, ?string $reason = null): array
    {
        if (!$this->isConfigured()) {
            return ['success' => false, 'message' => 'Sincronización con portal web no configurada (VPS_SYNC_URL / VPS_SYNC_TOKEN).'];
        }

        if (!preg_match('/(ORD-VPS-[A-Z0-9\-]+)/', (string) $order->notes, $matches)) {
            return ['success' => true, 'skipped' => true];
        }

        $vpsOrderNumber = $matches[1];

        try {
            $response = Http::withHeaders([
                'X-Sync-Token' => $this->token,
                'Accept' => 'application/json',
            ])->connectTimeout(3)->timeout(5)->post("{$this->baseUrl}/api/sync/orders/status", [
                'vps_order_number' => $vpsOrderNumber,
                'pos_order_number' => $order->order_number,
                'status' => $status,
                'invoice_number' => $invoiceNumber,
                'reason' => $reason,
            ]);

            if ($response->successful()) {
                Log::info("VPS Sync: Orden {$vpsOrderNumber} actualizada a '{$status}' en VPS.");
                return ['success' => true, 'data' => $response->json()];
            }

            Log::warning("VPS Sync order status warning ({$vpsOrderNumber}): " . $response->body());
            return ['success' => false, 'message' => $response->body()];
        } catch (\Exception $e) {
            Log::warning("VPS Sync Exception notifyOrderStatus ({$vpsOrderNumber}): " . $e->getMessage());
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Upload a single product image to the VPS portal
     */
    public function uploadProductImage(string $filePath, ?string $filename = null): array
    {
        if (!$this->isConfigured()) {
            return ['success' => false, 'message' => 'Sincronización con portal web no configurada (VPS_SYNC_URL / VPS_SYNC_TOKEN).'];
        }

        if (!file_exists($filePath)) {
            return ['success' => false, 'message' => "El archivo no existe: {$filePath}"];
        }

        $filename = $filename ?: basename($filePath);

        try {
            $response = Http::withHeaders([
                'X-Sync-Token' => $this->token,
                'Accept' => 'application/json',
            ])->timeout(30)->attach(
                'image',
                file_get_contents($filePath),
                $filename
            )->post("{$this->baseUrl}/api/sync/upload-image", [
                'filename' => $filename,
            ]);

            if ($response->successful()) {
                return ['success' => true, 'filename' => $filename, 'data' => $response->json()];
            }

            return ['success' => false, 'message' => $response->body()];
        } catch (\Exception $e) {
            Log::error("VPS Sync Exception uploadProductImage ({$filename}): " . $e->getMessage());
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Batch upload all local product images to the VPS portal
     */
    public function pushProductImages(): array
    {
        if (!$this->isConfigured()) {
            return ['success' => false, 'message' => 'Sincronización con portal web no configurada (VPS_SYNC_URL / VPS_SYNC_TOKEN).'];
        }

        $products = Product::where('status', 'available')
            ->where('show_in_sales', true)
            ->with('images')
            ->get();

        $uploaded = 0;
        $failed = 0;
        $skipped = 0;

        // Track already-uploaded files (filename => mtime) to avoid re-sending unchanged images
        $stateFile = storage_path('app/vps_images_synced.json');
        $state = file_exists($stateFile) ? (json_decode(file_get_contents($stateFile), true) ?: []) : [];

        foreach ($products as $p) {
            $rawPhoto = $p->photo;
            if (empty($rawPhoto) || str_contains($rawPhoto, 'noimage')) {
                $skipped++;
                continue;
            }

            $filename = basename($rawPhoto);
            $localPath = storage_path('app/public/products/' . $filename);

            if (!file_exists($localPath)) {
                $skipped++;
                continue;
            }

            $mtime = filemtime($localPath);
            if (($state[$filename] ?? null) === $mtime) {
                $skipped++;
                continue;
            }

            $res = $this->uploadProductImage($localPath, $filename);
            if ($res['success']) {
                $state[$filename] = $mtime;
                $uploaded++;
                if ($uploaded % 10 === 0) {
                    file_put_contents($stateFile, json_encode($state));
                }
            } else {
                $failed++;
            }
        }

        file_put_contents($stateFile, json_encode($state));

        return [
            'success' => true,
            'uploaded' => $uploaded,
            'failed' => $failed,
            'skipped' => $skipped,
        ];
    }

    /**
     * Instantly sync a single customer (pricing config, password, route) to the VPS portal
     */
    public function pushSingleCustomer(Customer $customer): array
    {
        if (!$this->isConfigured()) {
            return ['success' => false, 'message' => 'Sincronización con portal web no configurada (VPS_SYNC_URL / VPS_SYNC_TOKEN).'];
        }

        $customer->load(['latestCustomerConfig', 'dispatchRoute']);

        try {
            $response = Http::withHeaders([
                'X-Sync-Token' => $this->token,
                'Accept' => 'application/json',
            ])->connectTimeout(3)->timeout(5)->post("{$this->baseUrl}/api/sync/customers", [
                'customers' => [$this->formatCustomerPayload($customer)],
            ]);

            if ($response->successful()) {
                Log::info("VPS Instant Sync: Cliente #{$customer->id} sincronizado.");
                return ['success' => true, 'count' => 1, 'data' => $response->json()];
            }

            Log::warning("VPS Instant Sync Warning Customer #{$customer->id}: " . $response->body());
            return ['success' => false, 'message' => $response->body()];
        } catch (\Exception $e) {
            Log::warning("VPS Instant Sync Exception Customer #{$customer->id}: " . $e->getMessage());
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Instantly sync a specific subset of customers by IDs (e.g., when a dispatch route changes)
     */
    public function pushCustomersByIds(array $customerIds): array
    {
        if (!$this->isConfigured()) {
            return ['success' => false, 'message' => 'Sincronización con portal web no configurada (VPS_SYNC_URL / VPS_SYNC_TOKEN).'];
        }

        if (empty($customerIds)) {
            return ['success' => true, 'count' => 0];
        }

        $customers = Customer::whereIn('id', $customerIds)
            ->with(['latestCustomerConfig', 'dispatchRoute'])
            ->get()
            ->map(fn ($c) => $this->formatCustomerPayload($c))
            ->toArray();

        if (empty($customers)) {
            return ['success' => true, 'count' => 0];
        }

        try {
            $response = Http::withHeaders([
                'X-Sync-Token' => $this->token,
                'Accept' => 'application/json',
            ])->connectTimeout(5)->timeout(15)->post("{$this->baseUrl}/api/sync/customers", [
                'customers' => $customers,
            ]);

            if ($response->successful()) {
                Log::info("VPS Instant Sync: " . count($customers) . " clientes de ruta sincronizados.");
                return ['success' => true, 'count' => count($customers), 'data' => $response->json()];
            }

            Log::warning("VPS Instant Sync Warning CustomersByIds: " . $response->body());
            return ['success' => false, 'message' => $response->body()];
        } catch (\Exception $e) {
            Log::warning("VPS Instant Sync Exception CustomersByIds: " . $e->getMessage());
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Instantly sync a single product (and its photo if changed) without sending full=true
     */
    public function pushSingleProduct(Product $product, bool $includeImage = true): array
    {
        if (!$this->isConfigured()) {
            return ['success' => false, 'message' => 'Sincronización con portal web no configurada (VPS_SYNC_URL / VPS_SYNC_TOKEN).'];
        }

        $product->load(['category', 'images']);
        $ctx = $this->resolveStockReservationContext([$product->id]);

        try {
            $response = Http::withHeaders([
                'X-Sync-Token' => $this->token,
                'Accept' => 'application/json',
            ])->connectTimeout(3)->timeout(5)->post("{$this->baseUrl}/api/sync/catalog", [
                'check_stock_reservation' => $ctx['check_stock_reservation'],
                'products' => [$this->formatProductPayload($product, $ctx['check_stock_reservation'], $ctx['reserved'])],
            ]);

            if ($response->successful()) {
                Log::info("VPS Instant Sync: Producto #{$product->id} sincronizado.");
            } else {
                Log::warning("VPS Instant Sync Warning Product #{$product->id}: " . $response->body());
                return ['success' => false, 'message' => $response->body()];
            }

            if ($includeImage) {
                $rawPhoto = $product->photo;
                if (!empty($rawPhoto) && !str_contains($rawPhoto, 'noimage')) {
                    $filename = basename($rawPhoto);
                    $localPath = storage_path('app/public/products/' . $filename);
                    if (file_exists($localPath)) {
                        $stateFile = storage_path('app/vps_images_synced.json');
                        $state = file_exists($stateFile) ? (json_decode(file_get_contents($stateFile), true) ?: []) : [];
                        $mtime = filemtime($localPath);

                        if (($state[$filename] ?? null) !== $mtime) {
                            $imgRes = $this->uploadProductImage($localPath, $filename);
                            if ($imgRes['success'] ?? false) {
                                $state[$filename] = $mtime;
                                file_put_contents($stateFile, json_encode($state));
                            }
                        }
                    }
                }
            }

            return ['success' => true, 'count' => 1, 'data' => $response->json()];
        } catch (\Exception $e) {
            Log::warning("VPS Instant Sync Exception Product #{$product->id}: " . $e->getMessage());
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Instantly sync a specific subset of products by IDs (without full=true)
     */
    public function pushProductsByIds(array $productIds): array
    {
        if (!$this->isConfigured()) {
            return ['success' => false, 'message' => 'Sincronización con portal web no configurada (VPS_SYNC_URL / VPS_SYNC_TOKEN).'];
        }

        $ids = array_values(array_unique(array_filter(array_map('intval', $productIds))));
        if (empty($ids)) {
            return ['success' => true, 'count' => 0];
        }

        $ctx = $this->resolveStockReservationContext($ids);

        $products = Product::whereIn('id', $ids)
            ->with(['category', 'images'])
            ->get()
            ->map(fn ($p) => $this->formatProductPayload($p, $ctx['check_stock_reservation'], $ctx['reserved']))
            ->toArray();

        if (empty($products)) {
            return ['success' => true, 'count' => 0];
        }

        try {
            $response = Http::withHeaders([
                'X-Sync-Token' => $this->token,
                'Accept' => 'application/json',
            ])->connectTimeout(3)->timeout(5)->post("{$this->baseUrl}/api/sync/catalog", [
                'check_stock_reservation' => $ctx['check_stock_reservation'],
                'products' => $products,
            ]);

            if ($response->successful()) {
                Log::info("VPS Instant Sync: " . count($products) . " producto(s) actualizados.");
                return ['success' => true, 'count' => count($products), 'data' => $response->json()];
            }

            Log::warning("VPS Instant Sync Warning ProductsByIds: " . $response->body());
            return ['success' => false, 'message' => $response->body()];
        } catch (\Exception $e) {
            Log::warning("VPS Instant Sync Exception ProductsByIds: " . $e->getMessage());
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }
}
