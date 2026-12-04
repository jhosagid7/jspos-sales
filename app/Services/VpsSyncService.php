<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderDetail;
use App\Models\OrderHistoryLog;
use App\Models\Product;
use App\Models\Configuration;
use App\Models\Sale;
use App\Models\User;
use Carbon\Carbon;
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
     * Send active and locked sellers (foreign, office & admins) to the VPS portal
     */
    public function pushSellers(): array
    {
        if (!$this->isConfigured()) {
            return ['success' => false, 'message' => 'Sincronización con portal web no configurada (VPS_SYNC_URL / VPS_SYNC_TOKEN).'];
        }

        try {
            $assignedSellerIds = Customer::whereNotNull('seller_id')
                ->distinct()
                ->pluck('seller_id')
                ->all();

            $users = User::with(['roles.permissions', 'sharedSellers'])
                ->where(function ($q) use ($assignedSellerIds) {
                    if (!empty($assignedSellerIds)) {
                        $q->whereIn('id', $assignedSellerIds)->orWhere(function ($sub) {
                            $this->applySellerRoleFilter($sub);
                        });
                    } else {
                        $this->applySellerRoleFilter($q);
                    }
                })
                ->get();

            $sellers = $users
                ->filter(fn ($u) => !empty(trim((string) $u->email)) && !empty($u->password))
                ->map(function ($u) {
                    try {
                        $perms = $u->getAllPermissions()->pluck('name')->all();
                    } catch (\Throwable $e) {
                        $perms = [];
                    }

                    $roleNames = $u->roles->pluck('name')->map(fn ($r) => strtolower(trim((string) $r)))->all();
                    $profileLower = strtolower(trim((string) ($u->profile ?? '')));

                    $isAdmin = in_array($profileLower, ['admin', 'super admin', 'administrador'], true)
                        || !empty(array_intersect($roleNames, ['admin', 'super admin', 'administrador']));

                    $canViewAll = $isAdmin || in_array('customers.view_all', $perms, true);
                    $sharedIds = array_values(array_unique(array_map('intval', $u->getSharedSellerIds())));
                    $isActive = strtolower(trim((string) ($u->status ?? 'Active'))) === 'active';

                    $rawDeadline = $u->getRawOriginal('order_deadline_at');
                    $deadlineIso = null;
                    if (!empty($rawDeadline)) {
                        try {
                            $deadlineIso = Carbon::parse($rawDeadline)->toIso8601String();
                        } catch (\Throwable $e) {
                            $deadlineIso = null;
                        }
                    }

                    return [
                        'id' => (int) $u->id,
                        'name' => $u->name,
                        'email' => strtolower(trim((string) $u->email)),
                        'phone' => $u->phone,
                        'password' => $u->password,
                        'profile' => $u->profile,
                        'is_active' => $isActive,
                        'can_view_all_customers' => $canViewAll,
                        'shared_seller_ids' => $sharedIds,
                        'is_deadline_active' => (bool) ($u->is_deadline_active ?? false),
                        'order_deadline_at' => $deadlineIso,
                    ];
                })
                ->values()
                ->all();

            $response = Http::withHeaders([
                'X-Sync-Token' => $this->token,
                'Accept' => 'application/json',
            ])->timeout(30)->post("{$this->baseUrl}/api/sync/sellers", [
                'full' => true,
                'sellers' => $sellers,
            ]);

            if ($response->successful()) {
                Log::info("VPS Sync: Vendedores enviados con éxito (" . count($sellers) . " vendedores).");
                return ['success' => true, 'count' => count($sellers), 'data' => $response->json()];
            }

            Log::error("VPS Sync Error Sellers: " . $response->body());
            return ['success' => false, 'message' => $response->body()];
        } catch (\Throwable $e) {
            Log::error("VPS Sync Exception Sellers: " . $e->getMessage());
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    public static function pushSellersSafe(): void
    {
        if (!self::isEnabled()) {
            return;
        }

        try {
            app(self::class)->pushSellers();
        } catch (\Throwable $e) {
            Log::warning("VPS Instant Sync Safe Sellers failed: " . $e->getMessage());
        }
    }

    protected function applySellerRoleFilter($query): void
    {
        $profilesAndRoles = [
            'Vendedor',
            'vendedor',
            'Vendedor Foraneo',
            'Vendedor foraneo',
            'Vendedor Oficina',
            'Vendedor de Oficina',
            'Admin',
            'Super Admin',
            'Administrador',
            'Supervisor',
        ];

        $query->whereIn('profile', $profilesAndRoles)
            ->orWhere('name', 'OFICINA')
            ->orWhereIn('email', ['oficina@gmail.com', 'oficina@example.com'])
            ->orWhereHas('roles', function ($rq) use ($profilesAndRoles) {
                $rq->whereIn('name', $profilesAndRoles)
                    ->orWhereHas('permissions', function ($pq) {
                        $pq->whereIn('name', ['system.is_seller', 'system.is_foreign_seller']);
                    });
            });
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
                    $placedByType = $vpsOrder['placed_by_type'] ?? 'customer';
                    $orderSellerId = !empty($vpsOrder['seller_id']) ? (int) $vpsOrder['seller_id'] : null;
                    $assignedSellerId = $orderSellerId ?: (($customer && $customer->seller_id) ? $customer->seller_id : 1);
                    $customerName = $customer ? $customer->name : ($vpsOrder['customer']['name'] ?? 'Cliente Web');
                    $sellerName = $vpsOrder['seller']['name'] ?? null;

                    $originLabel = $placedByType === 'seller'
                        ? ($sellerName ? "Pedido Vendedor ({$sellerName})" : 'Pedido Vendedor')
                        : 'Pedido Web';
                    $actorName = $placedByType === 'seller'
                        ? ($sellerName ? "Vendedor: {$sellerName} (Portal Web)" : 'Vendedor (Portal Web)')
                        : "Cliente: {$customerName} (Portal Web)";

                    $config = Configuration::lockForUpdate()->first();
                    $routeName = ($customer && $customer->dispatchRoute) ? $customer->dispatchRoute->name : 'General';
                    $deliveryNote = ($vpsOrder['delivery_type'] ?? 'route') === 'pickup'
                        ? '🏢 [RETIRO EN SEDE]'
                        : '🚚 [RUTA: ' . $routeName . ']';
                    $orderNotes = "{$deliveryNote} {$originLabel} [{$vpsOrder['vps_order_number']}]. " . ($vpsOrder['notes'] ?? '');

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
                            'user_id' => $assignedSellerId,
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
                                'placed_by_type' => $placedByType,
                                'seller_id' => $assignedSellerId,
                                'actor_name' => $actorName,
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
                            'description' => ($placedByType === 'seller'
                                    ? "Pedido {$vpsOrder['vps_order_number']} enviado por {$actorName}"
                                    : "Pedido {$vpsOrder['vps_order_number']} enviado desde Portal Web")
                                . (count($initialItems) > 0 ? ': ' . implode(', ', $initialItems) : '.'),
                            'details' => [
                                'source' => 'vps',
                                'placed_by_type' => $placedByType,
                                'seller_id' => $assignedSellerId,
                                'actor_name' => $actorName,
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

    /**
     * Format a POS Sale (with details, payments, paymentDetails, returns, debitNotes)
     * into the VPS customer invoice sync payload using exact USD settlement/debt math.
     */
    public function formatSaleForInvoiceSync(Sale $sale): array
    {
        $sale->loadMissing(['customer', 'details.product', 'payments', 'paymentDetails', 'returns', 'debitNotes']);

        $saleRate = ((float) ($sale->primary_exchange_rate ?? 0) > 0)
            ? (float) $sale->primary_exchange_rate
            : 1.0;

        $baseTotalUSD = ((float) ($sale->total_usd ?? 0) > 0)
            ? (float) $sale->total_usd
            : ((float) $sale->total / $saleRate);

        $debitNotesUSD = $sale->debitNotes
            ->where('status', '!=', 'voided')
            ->sum(function ($dn) {
                $rate = ((float) ($dn->exchange_rate ?? 0) > 0) ? (float) $dn->exchange_rate : 1.0;
                return (float) $dn->amount / $rate;
            });

        $totalUSD = round($baseTotalUSD + $debitNotesUSD, 2);

        $approvedPaymentsUSD = $sale->payments
            ->whereIn('status', ['approved', 'settled'])
            ->sum(function ($p) {
                $rate = ((float) ($p->exchange_rate ?? 0) > 0) ? (float) $p->exchange_rate : 1.0;
                $amountUSD = (float) $p->amount / $rate;
                $discountVal = (float) ($p->discount_applied ?? 0);
                return ($p->rule_type === 'overdue') ? ($amountUSD - $discountVal) : ($amountUSD + $discountVal);
            });

        $initialPaymentDetails = $sale->paymentDetails->filter(function ($detail) {
            return !in_array(strtolower(trim((string) ($detail->payment_method ?? ''))), ['credito', 'credit'], true);
        });

        $initialPaidUSD = $initialPaymentDetails->sum(function ($detail) {
            $rate = ((float) ($detail->exchange_rate ?? 0) > 0) ? (float) $detail->exchange_rate : 1.0;
            return (float) $detail->amount / $rate;
        });

        $pendingUSD = round($sale->payments->where('status', 'pending')->sum(function ($p) {
            $rate = ((float) ($p->exchange_rate ?? 0) > 0) ? (float) $p->exchange_rate : 1.0;
            return (float) $p->amount / $rate;
        }), 2);

        $returnsUSD = round($sale->returns
            ->where('refund_method', 'debt_reduction')
            ->where('status', 'approved')
            ->sum(fn ($ret) => (float) $ret->total_returned / $saleRate), 2);

        $rawStatus = strtolower(trim((string) ($sale->status ?? 'pending')));
        $isVoided = in_array($rawStatus, ['voided', 'cancelled', 'anulated', 'returned'], true)
            || $sale->deletion_approved_at !== null;

        $paidUSD = round($approvedPaymentsUSD + $initialPaidUSD, 2);

        if ($isVoided) {
            $syncStatus = 'voided';
            $debtUSD = 0.0;
            $pendingUSD = 0.0;
        } elseif ($rawStatus === 'paid') {
            $syncStatus = 'paid';
            $debtUSD = 0.0;
            $paidUSD = round(max($paidUSD, max(0.0, $totalUSD - $returnsUSD)), 2);
        } else {
            $debtUSD = max(0.0, round($totalUSD - ($approvedPaymentsUSD + $initialPaidUSD + $returnsUSD), 2));
            if ($debtUSD <= 0.01) {
                $debtUSD = 0.0;
                $syncStatus = 'paid';
            } else {
                $syncStatus = 'pending';
            }
        }

        $creditDays = (int) ($sale->credit_days ?? ($sale->customer->credit_days ?? 0));
        $startDate = $sale->delivered_at ? Carbon::parse($sale->delivered_at) : Carbon::parse($sale->created_at);
        $dueDate = (strtolower((string) $sale->type) === 'credit' && $creditDays > 0)
            ? $startDate->copy()->addDays($creditDays)->toDateString()
            : $startDate->toDateString();

        $items = $sale->details->map(function ($d) use ($saleRate) {
            $unitPriceUsd = round((float) $d->sale_price / $saleRate, 4);
            $discountUsd = (float) ($d->discount ?? 0) / $saleRate;
            $subtotalUsd = round(max(0.0, ((float) $d->quantity * $unitPriceUsd) - $discountUsd), 2);

            return [
                'product_id' => $d->product_id ? (int) $d->product_id : null,
                'product_sku' => $d->product?->sku,
                'product_name' => $d->custom_name ?: ($d->product?->name ?? 'Producto'),
                'quantity' => (float) $d->quantity,
                'unit_price_usd' => $unitPriceUsd,
                'subtotal_usd' => $subtotalUsd,
            ];
        })->values()->all();

        $payments = [];
        foreach ($initialPaymentDetails as $detail) {
            $rate = ((float) ($detail->exchange_rate ?? 0) > 0) ? (float) $detail->exchange_rate : 1.0;
            $payments[] = [
                'pos_payment_id' => null,
                'amount' => round((float) $detail->amount, 2),
                'currency' => $detail->currency_code ?: 'USD',
                'exchange_rate' => round($rate, 4),
                'amount_usd' => round((float) $detail->amount / $rate, 2),
                'pay_way' => 'initial',
                'bank' => $detail->bank_name ?: ($detail->payment_method ?: null),
                'reference' => $detail->reference_number,
                'status' => 'approved',
                'rejection_reason' => null,
                'payment_date' => $sale->created_at ? Carbon::parse($sale->created_at)->toIso8601String() : now()->toIso8601String(),
            ];
        }

        foreach ($sale->payments as $p) {
            $pStatus = strtolower(trim((string) ($p->status ?? 'pending')));
            if ($pStatus === 'voided') {
                continue;
            }
            if ($pStatus === 'settled') {
                $pStatus = 'approved';
            }

            $rate = ((float) ($p->exchange_rate ?? 0) > 0) ? (float) $p->exchange_rate : 1.0;
            $payments[] = [
                'pos_payment_id' => (int) $p->id,
                'amount' => round((float) $p->amount, 2),
                'currency' => $p->currency ?: 'USD',
                'exchange_rate' => round($rate, 4),
                'amount_usd' => round((float) $p->amount / $rate, 2),
                'pay_way' => (string) ($p->pay_way ?: 'cash'),
                'bank' => $p->bank,
                'reference' => $p->deposit_number,
                'status' => $pStatus,
                'rejection_reason' => $p->rejection_reason,
                'payment_date' => $p->payment_date
                    ? Carbon::parse($p->payment_date)->toIso8601String()
                    : ($p->created_at ? Carbon::parse($p->created_at)->toIso8601String() : now()->toIso8601String()),
            ];
        }

        return [
            'id' => (int) $sale->id,
            'customer_id' => (int) $sale->customer_id,
            'seller_id' => $sale->seller_id ? (int) $sale->seller_id : ($sale->customer?->seller_id ? (int) $sale->customer->seller_id : null),
            'invoice_number' => $sale->invoice_number ?: ('F-' . str_pad((string) $sale->id, 6, '0', STR_PAD_LEFT)),
            'order_number' => $sale->order_number,
            'type' => strtolower((string) ($sale->type ?: 'cash')),
            'status' => $syncStatus,
            'total_usd' => $totalUSD,
            'paid_usd' => $paidUSD,
            'returned_usd' => $returnsUSD,
            'pending_usd' => $pendingUSD,
            'debt_usd' => $debtUSD,
            'credit_days' => $creditDays,
            'issued_at' => $sale->created_at ? Carbon::parse($sale->created_at)->toIso8601String() : now()->toIso8601String(),
            'delivered_at' => $sale->delivered_at ? Carbon::parse($sale->delivered_at)->toIso8601String() : null,
            'due_date' => $dueDate,
            'payment_agreement' => $sale->payment_agreement,
            'notes' => $sale->notes,
            'items' => $items,
            'payments' => $payments,
        ];
    }

    /**
     * Push customer invoices (Option 1: all unpaid credit + last 12 months paid/cash)
     * in chunked incremental batches to the VPS portal.
     */
    public function pushInvoices(bool $full = false): array
    {
        if (!$this->isConfigured()) {
            return ['success' => false, 'message' => 'Sincronización con portal web no configurada (VPS_SYNC_URL / VPS_SYNC_TOKEN).'];
        }

        $stateFile = storage_path('app/vps_invoices_synced.json');
        $state = file_exists($stateFile) ? (json_decode((string) @file_get_contents($stateFile), true) ?: []) : [];
        $syncStartedAt = now()->toIso8601String();

        $cutoffPaid = now()->subMonths(12);
        $cutoffRecentTouch = now()->subHours(24);

        $query = Sale::query()
            ->whereNotNull('customer_id')
            ->where(function ($q) use ($cutoffPaid, $cutoffRecentTouch) {
                $q->where(function ($unpaid) {
                    $unpaid->where('type', 'credit')
                        ->whereNotIn('status', ['paid', 'voided', 'cancelled', 'anulated', 'returned'])
                        ->whereNull('deletion_approved_at');
                })
                ->orWhere('created_at', '>=', $cutoffPaid)
                ->orWhere('updated_at', '>=', $cutoffRecentTouch);
            });

        if (!$full && !empty($state['last_synced_at'])) {
            try {
                $since = Carbon::parse($state['last_synced_at'])->subMinutes(5);
                $query->where(function ($mod) use ($since) {
                    $mod->where('updated_at', '>=', $since)
                        ->orWhereHas('payments', fn ($p) => $p->where('updated_at', '>=', $since))
                        ->orWhereHas('returns', fn ($r) => $r->where('updated_at', '>=', $since))
                        ->orWhereHas('debitNotes', fn ($d) => $d->where('updated_at', '>=', $since));
                });
            } catch (\Throwable $e) {
                // Fallback to full Option 1 scope if state timestamp is unreadable
            }
        }

        $totalSynced = 0;

        try {
            $query->with(['customer', 'details.product', 'payments', 'paymentDetails', 'returns', 'debitNotes'])
                ->orderBy('id')
                ->chunkById(100, function ($salesChunk) use (&$totalSynced) {
                    $payload = $salesChunk->map(fn (Sale $sale) => $this->formatSaleForInvoiceSync($sale))->values()->all();
                    if (empty($payload)) {
                        return;
                    }

                    $res = $this->sendInvoicesPayload($payload, 30);
                    if (!$res['success']) {
                        throw new \RuntimeException($res['message'] ?? 'Error enviando lote de facturas al VPS.');
                    }

                    $totalSynced += count($payload);
                });

            $state['last_synced_at'] = $syncStartedAt;
            $state['last_synced_count'] = $totalSynced;
            @file_put_contents($stateFile, json_encode($state, JSON_PRETTY_PRINT));

            if ($totalSynced > 0) {
                Log::info("VPS Sync: Facturas sincronizadas con éxito ({$totalSynced} facturas).");
            }

            return ['success' => true, 'count' => $totalSynced];
        } catch (\Throwable $e) {
            Log::error("VPS Sync Exception Invoices: " . $e->getMessage());
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Instantly sync a single customer invoice/sale to the VPS portal.
     */
    public function pushSingleInvoice(int $saleId): array
    {
        if (!$this->isConfigured()) {
            return ['success' => false, 'message' => 'Sincronización con portal web no configurada (VPS_SYNC_URL / VPS_SYNC_TOKEN).'];
        }

        if ($saleId <= 0) {
            return ['success' => true, 'count' => 0];
        }

        $sale = Sale::with(['customer', 'details.product', 'payments', 'paymentDetails', 'returns', 'debitNotes'])
            ->find($saleId);

        if (!$sale || !$sale->customer_id) {
            return ['success' => true, 'count' => 0];
        }

        try {
            $res = $this->sendInvoicesPayload([$this->formatSaleForInvoiceSync($sale)], 5, 3);
            if ($res['success']) {
                Log::info("VPS Instant Sync: Factura #{$sale->id} sincronizada.");
            } else {
                Log::warning("VPS Instant Sync Warning Invoice #{$sale->id}: " . ($res['message'] ?? 'Error'));
            }
            return $res;
        } catch (\Throwable $e) {
            Log::warning("VPS Instant Sync Exception Invoice #{$saleId}: " . $e->getMessage());
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Safe non-blocking trigger for POS Livewire/API payment and sale hooks.
     */
    public static function pushSingleInvoiceSafe(?int $saleId): void
    {
        if (!self::isEnabled() || !$saleId || $saleId <= 0) {
            return;
        }

        try {
            app(self::class)->pushSingleInvoice((int) $saleId);
        } catch (\Throwable $e) {
            Log::warning("VPS Instant Sync Safe Invoice #{$saleId} failed: " . $e->getMessage());
        }
    }

    protected function sendInvoicesPayload(array $invoicesPayload, int $timeout = 30, int $connectTimeout = 5): array
    {
        $response = Http::withHeaders([
            'X-Sync-Token' => $this->token,
            'Accept' => 'application/json',
        ])
            ->connectTimeout($connectTimeout)
            ->timeout($timeout)
            ->post("{$this->baseUrl}/api/sync/invoices", [
                'invoices' => $invoicesPayload,
            ]);

        if ($response->successful()) {
            return ['success' => true, 'count' => count($invoicesPayload), 'data' => $response->json()];
        }

        return ['success' => false, 'message' => $response->body()];
    }
}
