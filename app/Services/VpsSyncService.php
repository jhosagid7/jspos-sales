<?php

namespace App\Services;

use App\Models\Bank;
use App\Models\BankRecord;
use App\Models\Configuration;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\ExchangeRateHistory;
use App\Models\Order;
use App\Models\OrderDetail;
use App\Models\OrderHistoryLog;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SalePaymentDetail;
use App\Models\UsdtRecord;
use App\Models\User;
use App\Models\ZelleRecord;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class VpsSyncService
{
    protected const INVOICES_SYNC_SCHEMA_VERSION = 2;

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
            $cfg = \App\Models\Configuration::first();
            $overdueBlockDays = max(0, (int) ($cfg?->portal_overdue_block_days ?? 0));
            $portalOrdersEnabled = (bool) ($cfg?->portal_orders_enabled ?? true);

            $response = Http::withHeaders([
                'X-Sync-Token' => $this->token,
                'Accept' => 'application/json',
            ])->timeout(60)->post("{$this->baseUrl}/api/sync/catalog", [
                'full' => true,
                'check_stock_reservation' => $ctx['check_stock_reservation'],
                'portal_overdue_block_days' => $overdueBlockDays,
                'portal_orders_enabled' => $portalOrdersEnabled,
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
            'can_upload_payments' => (bool) ($c->can_upload_payments ?? false),
            'can_place_web_orders' => (bool) ($c->can_place_web_orders ?? true),
            'portal_overdue_block_days' => $c->portal_overdue_block_days !== null ? max(0, (int) $c->portal_overdue_block_days) : null,
            'allow_overdue_web_orders' => (bool) ($c->allow_overdue_web_orders ?? false),
            'allowed_bank_ids' => is_array($c->allowed_bank_ids)
                ? array_values(array_unique(array_filter(array_map('intval', $c->allowed_bank_ids), fn ($id) => $id > 0)))
                : [],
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

            $users = User::with(['roles.permissions', 'sharedSellers', 'banks'])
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
                        'can_place_web_orders' => (bool) ($u->can_place_web_orders ?? true),
                        'can_view_usd_exchange_rate' => (bool) ($u->can_view_usd_exchange_rate ?? false),
                        'can_view_all_customers' => $canViewAll,
                        'shared_seller_ids' => $sharedIds,
                        'allowed_bank_ids' => $u->banks->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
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
     * Extract the web portal order number (ORD-VPS-... or WEB-...) from POS order notes.
     */
    protected function extractVpsOrderNumberFromNotes(?string $notes): ?string
    {
        if (empty($notes)) {
            return null;
        }

        if (preg_match('/((?:ORD-VPS|WEB)-[A-Z0-9\-]+)/', (string) $notes, $matches)) {
            return $matches[1];
        }

        return null;
    }

    /**
     * Notify VPS that an order was reverted to draft by the office
     */
    public function notifyOrderRevertedToDraft(Order $order): array
    {
        if (!$this->isConfigured()) {
            return ['success' => false, 'message' => 'Sincronización con portal web no configurada (VPS_SYNC_URL / VPS_SYNC_TOKEN).'];
        }

        $vpsOrderNumber = $this->extractVpsOrderNumberFromNotes($order->notes);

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

        $vpsOrderNumber = $this->extractVpsOrderNumberFromNotes($order->notes);
        if (!$vpsOrderNumber) {
            return ['success' => true, 'skipped' => true];
        }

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
     * Push edited order line items and totals from local POS back to the VPS web portal
     * so web and POS always match when office edits a web order.
     */
    public function syncOrderDetailsFromPos(Order $order): array
    {
        if (!$this->isConfigured()) {
            return ['success' => false, 'message' => 'VPS Sync no configurado.'];
        }

        $vpsOrderNumber = $this->extractVpsOrderNumberFromNotes($order->notes);
        if (!$vpsOrderNumber && empty($order->order_number)) {
            return ['success' => false, 'message' => 'La orden no tiene identificador de sincronización.'];
        }

        // Only push if the order originated from the web portal
        if (!$vpsOrderNumber) {
            return ['success' => true, 'skipped' => true];
        }

        $order->loadMissing('details.product');
        $detailsPayload = $order->details->map(function (OrderDetail $d) {
            $qty = (float) $d->quantity;
            $salePrice = (float) $d->sale_price;
            return [
                'product_id' => (int) $d->product_id,
                'sku' => $d->product?->sku,
                'product_name' => $d->product?->name,
                'quantity' => $qty,
                'regular_price' => (float) $d->regular_price,
                'sale_price' => $salePrice,
                'subtotal' => round($qty * $salePrice, 2),
            ];
        })->values()->all();

        try {
            $response = Http::withHeaders([
                'X-Sync-Token' => $this->token,
                'Accept' => 'application/json',
            ])->connectTimeout(3)->timeout(8)->post("{$this->baseUrl}/api/sync/orders/update-details", [
                'vps_order_number' => $vpsOrderNumber,
                'pos_order_number' => $order->order_number,
                'status' => $order->status === 'draft' ? 'draft' : 'synced_to_pos',
                'total' => round((float) $order->total, 2),
                'items_count' => count($detailsPayload),
                'details' => $detailsPayload,
            ]);

            if ($response->successful()) {
                Log::info("VPS Sync: Renglones de orden {$vpsOrderNumber} sincronizados desde POS (" . count($detailsPayload) . " artículos).");
                return ['success' => true, 'data' => $response->json()];
            }

            Log::warning("VPS Sync order details warning ({$vpsOrderNumber}): " . $response->body());
            return ['success' => false, 'message' => $response->body()];
        } catch (\Throwable $e) {
            Log::warning("VPS Sync Exception syncOrderDetailsFromPos ({$vpsOrderNumber}): " . $e->getMessage());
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
     * Normalize a POS receipt path relative to storage/app/public and validate safe path segments.
     */
    protected function normalizeReceiptRelativePath(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $clean = str_replace('\\', '/', trim($raw));
        $clean = ltrim($clean, '/');

        foreach (['public/', 'storage/'] as $prefix) {
            if (str_starts_with($clean, $prefix)) {
                $clean = substr($clean, strlen($prefix));
            }
        }
        $clean = ltrim($clean, '/');

        if ($clean === '' || str_contains($clean, "\0")) {
            return null;
        }

        $segments = explode('/', $clean);
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return null;
            }
            if (!preg_match('/^[A-Za-z0-9_\-\.]+$/', $segment)) {
                return null;
            }
        }

        return implode('/', $segments);
    }

    protected function extractPaymentDetailReceiptPath($detail): ?string
    {
        foreach ([
            $detail->bankRecord?->image_path,
            $detail->zelleRecord?->image_path,
            $detail->usdtRecord?->image_path,
        ] as $candidate) {
            $normalized = $this->normalizeReceiptRelativePath($candidate);
            if ($normalized !== null) {
                return $normalized;
            }
        }

        return null;
    }

    protected function extractPaymentReceiptPath(Payment $payment): ?string
    {
        foreach ([
            $payment->bank_image,
            $payment->zelle_image,
            $payment->bankRecord?->image_path,
            $payment->zelleRecord?->image_path,
            $payment->usdtRecord?->image_path,
        ] as $candidate) {
            $normalized = $this->normalizeReceiptRelativePath($candidate);
            if ($normalized !== null) {
                return $normalized;
            }
        }

        return null;
    }

    protected function resolveLocalReceiptFile(string $relativePath): ?string
    {
        foreach ([
            storage_path('app/public/' . $relativePath),
            public_path('storage/' . $relativePath),
        ] as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Option 1 scope: all unpaid credit invoices + all paid/cash invoices from the last 12 months (+ recent 24h edits).
     */
    protected function buildOptionOneInvoiceQuery(): \Illuminate\Database\Eloquent\Builder
    {
        $cutoffPaid = now()->subMonths(12);
        $cutoffRecentTouch = now()->subHours(24);

        return Sale::query()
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
    }

    /**
     * Format a POS Sale (with details, payments, paymentDetails, returns, debitNotes)
     * into the VPS customer invoice sync payload using exact USD settlement/debt math.
     */
    public function formatSaleForInvoiceSync(Sale $sale): array
    {
        $sale->loadMissing([
            'customer',
            'details.product',
            'payments.bankRecord',
            'payments.zelleRecord',
            'payments.usdtRecord',
            'paymentDetails.bankRecord',
            'paymentDetails.zelleRecord',
            'paymentDetails.usdtRecord',
            'returns',
            'debitNotes',
        ]);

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
                'receipt_path' => $this->extractPaymentDetailReceiptPath($detail),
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
                'receipt_path' => $this->extractPaymentReceiptPath($p),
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

        // Automatically backfill once on first sync after upgrading to v1.10.490 (receipt_path support)
        if (!$full && ((int) ($state['schema_version'] ?? 1)) < self::INVOICES_SYNC_SCHEMA_VERSION) {
            $full = true;
        }

        $query = $this->buildOptionOneInvoiceQuery();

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
            $query->with([
                'customer',
                'details.product',
                'payments.bankRecord',
                'payments.zelleRecord',
                'payments.usdtRecord',
                'paymentDetails.bankRecord',
                'paymentDetails.zelleRecord',
                'paymentDetails.usdtRecord',
                'returns',
                'debitNotes',
            ])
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

            $state['schema_version'] = self::INVOICES_SYNC_SCHEMA_VERSION;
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

        $sale = Sale::with([
            'customer',
            'details.product',
            'payments.bankRecord',
            'payments.zelleRecord',
            'payments.usdtRecord',
            'paymentDetails.bankRecord',
            'paymentDetails.zelleRecord',
            'paymentDetails.usdtRecord',
            'returns',
            'debitNotes',
        ])->find($saleId);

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

    /**
     * Push active banks, currencies, and latest BCV/Binance rates to the VPS portal.
     */
    public function pushPaymentMethods(): array
    {
        if (!$this->isConfigured()) {
            return ['success' => false, 'message' => 'Sincronización con portal web no configurada (VPS_SYNC_URL / VPS_SYNC_TOKEN).'];
        }

        $banks = Bank::where('state', true)
            ->orderBy('sort')
            ->orderBy('id')
            ->get()
            ->map(function (Bank $b) {
                return [
                    'id' => (int) $b->id,
                    'name' => $b->name,
                    'currency_code' => $b->currency_code ?: 'VED',
                    'account_holder' => $b->account_holder,
                    'account_number' => $b->account_number,
                    'cedula' => $b->cedula,
                    'phone' => $b->phone,
                    'is_active' => (bool) $b->state,
                    'sort' => (int) ($b->sort ?? 0),
                ];
            })
            ->values()
            ->all();

        $currencies = Currency::orderBy('id')
            ->get()
            ->map(function (Currency $c) {
                return [
                    'id' => (int) $c->id,
                    'code' => $c->code,
                    'name' => $c->name,
                    'symbol' => $c->symbol,
                    'exchange_rate' => (float) $c->exchange_rate,
                    'is_primary' => (bool) $c->is_primary,
                ];
            })
            ->values()
            ->all();

        $config = Configuration::first();
        $bcvRate = (float) (ExchangeRateHistory::where('rate_type', 'BCV')->orderByDesc('created_at')->value('rate') ?? ($config->bcv_rate ?? 0));
        $binanceRate = (float) (ExchangeRateHistory::where('rate_type', 'BinanceReal')->orderByDesc('created_at')->value('rate') ?? ($config->binance_rate ?? 0));

        $rateHistory = ExchangeRateHistory::whereIn('rate_type', ['BCV', 'BinanceReal'])
            ->where('rate', '>', 0)
            ->orderByDesc('created_at')
            ->limit(500)
            ->get()
            ->map(function (ExchangeRateHistory $h) {
                $ts = $h->created_at ? Carbon::parse($h->created_at) : now();
                return [
                    'id' => (int) $h->id,
                    'rate_type' => (string) $h->rate_type,
                    'rate' => round((float) $h->rate, 4),
                    'period' => $h->period ? (string) $h->period : null,
                    'effective_date' => $ts->toDateString(),
                    'recorded_at' => $ts->toIso8601String(),
                ];
            })
            ->values()
            ->all();

        try {
            $response = Http::withHeaders([
                'X-Sync-Token' => $this->token,
                'Accept' => 'application/json',
            ])->timeout(30)->post("{$this->baseUrl}/api/sync/payment-methods", [
                'full' => true,
                'banks' => $banks,
                'currencies' => $currencies,
                'bcv_rate' => $bcvRate > 0 ? $bcvRate : null,
                'binance_rate' => $binanceRate > 0 ? $binanceRate : null,
                'exchange_rate_history' => $rateHistory,
            ]);

            if ($response->successful()) {
                return [
                    'success' => true,
                    'banks' => count($banks),
                    'currencies' => count($currencies),
                    'data' => $response->json(),
                ];
            }

            Log::error("VPS Sync Error PaymentMethods: " . $response->body());
            return ['success' => false, 'message' => $response->body()];
        } catch (\Throwable $e) {
            Log::error("VPS Sync Exception PaymentMethods: " . $e->getMessage());
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Upload a single payment receipt file to private storage on the VPS portal.
     */
    public function uploadReceiptFile(string $localPath, string $relativePath): array
    {
        if (!$this->isConfigured()) {
            return ['success' => false, 'message' => 'Sincronización con portal web no configurada (VPS_SYNC_URL / VPS_SYNC_TOKEN).'];
        }

        $cleanRelPath = $this->normalizeReceiptRelativePath($relativePath);
        if ($cleanRelPath === null || !is_file($localPath)) {
            return ['success' => false, 'message' => "Comprobante local inválido o inaccesible: {$relativePath}"];
        }

        $ext = strtolower(pathinfo($localPath, PATHINFO_EXTENSION));
        $size = (int) @filesize($localPath);
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'pdf'], true) || $size <= 0 || $size > 10 * 1024 * 1024) {
            return ['success' => false, 'message' => "Formato o tamaño no permitido para comprobante: {$cleanRelPath}"];
        }

        try {
            $response = Http::withHeaders([
                'X-Sync-Token' => $this->token,
                'Accept' => 'application/json',
            ])->timeout(30)->attach(
                'file',
                file_get_contents($localPath),
                basename($cleanRelPath)
            )->post("{$this->baseUrl}/api/sync/upload-receipt", [
                'relative_path' => $cleanRelPath,
            ]);

            if ($response->successful()) {
                return ['success' => true, 'relative_path' => $cleanRelPath, 'data' => $response->json()];
            }

            return ['success' => false, 'message' => $response->body()];
        } catch (\Throwable $e) {
            Log::warning("VPS Sync Exception uploadReceiptFile ({$cleanRelPath}): " . $e->getMessage());
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Incrementally upload payment receipts matching Option 1 invoices (batch cap per run).
     */
    public function pushPaymentReceipts(bool $full = false, int $maxPerRun = 250): array
    {
        if (!$this->isConfigured()) {
            return ['success' => false, 'message' => 'Sincronización con portal web no configurada (VPS_SYNC_URL / VPS_SYNC_TOKEN).'];
        }

        $stateFile = storage_path('app/vps_receipts_synced.json');
        $state = file_exists($stateFile) ? (json_decode((string) @file_get_contents($stateFile), true) ?: []) : [];

        $uploaded = 0;
        $skipped = 0;
        $failed = 0;
        $seenPaths = [];

        try {
            $sales = $this->buildOptionOneInvoiceQuery()
                ->with([
                    'payments.bankRecord',
                    'payments.zelleRecord',
                    'payments.usdtRecord',
                    'paymentDetails.bankRecord',
                    'paymentDetails.zelleRecord',
                    'paymentDetails.usdtRecord',
                ])
                ->orderByDesc('updated_at')
                ->orderByDesc('id')
                ->lazy(200);

            foreach ($sales as $sale) {
                $candidatePaths = [];

                foreach ($sale->paymentDetails as $detail) {
                    $relPath = $this->extractPaymentDetailReceiptPath($detail);
                    if ($relPath !== null) {
                        $candidatePaths[] = $relPath;
                    }
                }

                foreach ($sale->payments as $payment) {
                    if (strtolower(trim((string) ($payment->status ?? 'pending'))) === 'voided') {
                        continue;
                    }
                    $relPath = $this->extractPaymentReceiptPath($payment);
                    if ($relPath !== null) {
                        $candidatePaths[] = $relPath;
                    }
                }

                foreach ($candidatePaths as $relPath) {
                    if (isset($seenPaths[$relPath])) {
                        continue;
                    }
                    $seenPaths[$relPath] = true;

                    $localPath = $this->resolveLocalReceiptFile($relPath);
                    if ($localPath === null) {
                        $skipped++;
                        continue;
                    }

                    $ext = strtolower(pathinfo($localPath, PATHINFO_EXTENSION));
                    $size = (int) @filesize($localPath);
                    if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'pdf'], true) || $size <= 0 || $size > 10 * 1024 * 1024) {
                        $skipped++;
                        continue;
                    }

                    $mtime = (int) @filemtime($localPath);
                    if (!$full && ($state[$relPath] ?? null) === $mtime) {
                        $skipped++;
                        continue;
                    }

                    $res = $this->uploadReceiptFile($localPath, $relPath);
                    if ($res['success']) {
                        $state[$relPath] = $mtime;
                        $uploaded++;
                        if ($uploaded % 10 === 0) {
                            @file_put_contents($stateFile, json_encode($state));
                        }
                    } else {
                        $failed++;
                    }

                    if ($maxPerRun > 0 && $uploaded >= $maxPerRun) {
                        break 2;
                    }
                }
            }

            @file_put_contents($stateFile, json_encode($state));

            if ($uploaded > 0 || $failed > 0) {
                Log::info("VPS Sync Captures: Subidos={$uploaded}, Omitidos={$skipped}, Fallidos={$failed}");
            }

            return [
                'success' => true,
                'uploaded' => $uploaded,
                'skipped' => $skipped,
                'failed' => $failed,
            ];
        } catch (\Throwable $e) {
            @file_put_contents($stateFile, json_encode($state));
            Log::error("VPS Sync Exception pushPaymentReceipts: " . $e->getMessage());
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Pull pending web payment submissions into POS as status='pending' for admin verification.
     */
    public function pullPendingPayments(): array
    {
        if (!$this->isConfigured()) {
            return ['success' => false, 'message' => 'Sincronización con portal web no configurada (VPS_SYNC_URL / VPS_SYNC_TOKEN).'];
        }

        try {
            $response = Http::withHeaders([
                'X-Sync-Token' => $this->token,
                'Accept' => 'application/json',
            ])->timeout(30)->get("{$this->baseUrl}/api/sync/payments/pending");

            if (!$response->successful()) {
                Log::error("VPS Sync Error Pull Pending Payments: " . $response->body());
                return ['success' => false, 'message' => $response->body()];
            }

            $rows = $response->json('payments', []);
            if (empty($rows)) {
                return ['success' => true, 'ingested_payments' => 0, 'rejected_payments' => 0];
            }

            $receiptsStateFile = storage_path('app/vps_receipts_synced.json');
            $receiptsState = file_exists($receiptsStateFile) ? (json_decode((string) @file_get_contents($receiptsStateFile), true) ?: []) : [];

            $ingested = 0;
            $rejected = 0;

            foreach ($rows as $sub) {
                $subId = (int) ($sub['id'] ?? 0);
                if ($subId <= 0) {
                    continue;
                }

                try {
                    $method = strtolower(trim((string) ($sub['method'] ?? '')));
                    $saleId = (int) ($sub['invoice_id'] ?? 0);
                    $customerId = (int) ($sub['customer_id'] ?? 0);
                    $reference = trim((string) ($sub['reference'] ?? ''));
                    $amount = round((float) ($sub['amount'] ?? 0), 2);
                    $currencyCode = strtoupper(trim((string) ($sub['currency'] ?? 'USD')));

                    if (!in_array($method, ['bank', 'zelle', 'usdt'], true)) {
                        $this->acknowledgePendingPayment($subId, [
                            'status' => 'rejected_sync',
                            'error' => 'Método de pago no permitido (no se aceptan pagos en efectivo por portal web).',
                        ]);
                        $rejected++;
                        continue;
                    }

                    $sale = Sale::with('customer')->find($saleId);
                    $saleStatus = $sale ? strtolower(trim((string) ($sale->status ?? ''))) : '';
                    if (
                        !$sale
                        || (int) $sale->customer_id !== $customerId
                        || $sale->deletion_approved_at !== null
                        || in_array($saleStatus, ['voided', 'cancelled', 'anulated', 'returned'], true)
                        || $amount <= 0
                        || $reference === ''
                    ) {
                        $this->acknowledgePendingPayment($subId, [
                            'status' => 'rejected_sync',
                            'error' => 'Factura inválida, anulada o datos del pago incompletos en POS.',
                        ]);
                        $rejected++;
                        continue;
                    }

                    $bankModel = !empty($sub['bank_id']) ? Bank::find((int) $sub['bank_id']) : null;
                    $resolvedBankName = $method === 'bank'
                        ? ($bankModel?->name ?: (!empty($sub['bank_name']) ? (string) $sub['bank_name'] : null))
                        : null;

                    // 1) Idempotent retry after a lost ACK (same web submission already ingested)
                    $alreadyIngested = Payment::where('sale_id', $sale->id)
                        ->where('deposit_number', $reference)
                        ->whereNotIn('status', ['rejected', 'voided'])
                        ->get()
                        ->first(function ($p) use ($subId) {
                            return str_contains((string) ($p->bank_image ?: $p->zelle_image ?: ''), "web_{$subId}_");
                        });

                    if ($alreadyIngested) {
                        $existingImg = (string) ($alreadyIngested->bank_image ?: $alreadyIngested->zelle_image ?: '');
                        $this->acknowledgePendingPayment($subId, [
                            'status' => 'synced',
                            'pos_payment_id' => $alreadyIngested->id,
                            'pos_receipt_path' => $existingImg !== '' ? $existingImg : null,
                        ]);
                        $this->pushSingleInvoice($sale->id);
                        $ingested++;
                        continue;
                    }

                    // 2) Duplicate reference scoped to the SAME payment method (and bank for transfers)
                    // Skip duplicate checks for VED same-bank temporary codes (SIN-REF-YYYYMMDD-XXXX)
                    $isTempNoRef = ($method === 'bank' && $currencyCode === 'VED' && str_starts_with(strtoupper($reference), 'SIN-REF-'));

                    if (!$isTempNoRef) {
                        $paymentDupQuery = Payment::where('deposit_number', $reference)
                            ->whereNotIn('status', ['rejected', 'voided']);

                        if ($method === 'bank') {
                            $paymentDupQuery->whereIn('pay_way', ['deposit', 'bank']);
                            if ($resolvedBankName) {
                                $paymentDupQuery->whereRaw("LOWER(TRIM(COALESCE(bank, ''))) = ?", [mb_strtolower(trim($resolvedBankName))]);
                            }
                        } elseif ($method === 'zelle') {
                            $paymentDupQuery->whereRaw("LOWER(COALESCE(pay_way, '')) = 'zelle'")
                                ->whereRaw("LOWER(COALESCE(bank, '')) NOT LIKE '%usdt%'")
                                ->whereRaw("LOWER(COALESCE(bank, '')) NOT LIKE '%binance%'");
                        } else {
                            $paymentDupQuery->where(function ($q) {
                                $q->whereRaw("LOWER(COALESCE(pay_way, '')) = 'usdt'")
                                    ->orWhereRaw("LOWER(COALESCE(bank, '')) LIKE '%usdt%'")
                                    ->orWhereRaw("LOWER(COALESCE(bank, '')) LIKE '%binance%'");
                            });
                        }

                        if ($paymentDupQuery->exists()) {
                            $this->acknowledgePendingPayment($subId, [
                                'status' => 'rejected_sync',
                                'error' => 'El número de referencia ya fue utilizado en otro abono del mismo medio de pago en el POS.',
                            ]);
                            $rejected++;
                            continue;
                        }

                        $duplicateReason = $this->findDuplicateReferenceReason(
                            $reference,
                            $method,
                            $bankModel?->id,
                            $resolvedBankName
                        );
                        if ($duplicateReason !== null) {
                            $this->acknowledgePendingPayment($subId, [
                                'status' => 'rejected_sync',
                                'error' => $duplicateReason,
                            ]);
                            $rejected++;
                            continue;
                        }
                    }

                    $receiptRes = Http::withHeaders([
                        'X-Sync-Token' => $this->token,
                    ])->timeout(30)->get("{$this->baseUrl}/api/sync/payments/{$subId}/receipt");

                    if (in_array($receiptRes->status(), [404, 422], true)) {
                        $this->acknowledgePendingPayment($subId, [
                            'status' => 'rejected_sync',
                            'error' => 'El comprobante adjunto no está disponible en el portal.',
                        ]);
                        $rejected++;
                        continue;
                    }

                    $bytes = $receiptRes->body();
                    if (!$receiptRes->successful() || $bytes === '') {
                        Log::warning("VPS Sync PullPayment #{$subId}: HTTP {$receiptRes->status()} descargando comprobante; se reintentará.");
                        continue;
                    }

                    $folder = ($method === 'usdt')
                        ? 'usdt_receipts'
                        : (($method === 'zelle') ? 'zelle_receipts' : 'bank_receipts');

                    $ext = strtolower(pathinfo((string) ($sub['receipt_path'] ?? ''), PATHINFO_EXTENSION));
                    if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'pdf'], true)) {
                        $ext = 'jpg';
                    }

                    $uuidSlug = preg_replace('/[^A-Za-z0-9]/', '', (string) ($sub['submission_uuid'] ?? ''));
                    $fileName = 'web_' . $subId . '_' . ($uuidSlug !== '' ? substr($uuidSlug, 0, 16) : uniqid()) . '.' . $ext;
                    $localRelPath = $folder . '/' . $fileName;

                    if (!Storage::disk('public')->put($localRelPath, $bytes)) {
                        Log::error("VPS Sync PullPayment #{$subId}: No se pudo guardar el archivo local {$localRelPath}.");
                        continue;
                    }

                    DB::beginTransaction();
                    try {
                        $primaryCurrency = Currency::where('is_primary', true)->first();
                        $paymentCurrency = Currency::where('code', $currencyCode)->first();
                        $primaryRate = ($primaryCurrency && (float) $primaryCurrency->exchange_rate > 0)
                            ? (float) $primaryCurrency->exchange_rate
                            : 1.0;
                        $exchangeRate = ((float) ($sub['exchange_rate'] ?? 0) > 0)
                            ? (float) $sub['exchange_rate']
                            : (($paymentCurrency && (float) $paymentCurrency->exchange_rate > 0) ? (float) $paymentCurrency->exchange_rate : 1.0);

                        $userId = null;
                        if (($sub['submitted_by_type'] ?? '') === 'seller' && !empty($sub['submitted_by_id'])) {
                            $candidateUserId = (int) $sub['submitted_by_id'];
                            if (User::where('id', $candidateUserId)->exists()) {
                                $userId = $candidateUserId;
                            }
                        }
                        $userId = $userId ?: ($sale->seller_id ?: ($sale->user_id ?: (User::min('id') ?: 1)));

                        $bankModel = !empty($sub['bank_id']) ? Bank::find((int) $sub['bank_id']) : null;
                        $bankName = $method === 'bank'
                            ? ($bankModel?->name ?: ($sub['bank_name'] ?: 'Banco'))
                            : ($method === 'zelle'
                                ? ($sub['bank_name'] ?: 'ZELLE')
                                : ($bankModel?->name ?: ($sub['bank_name'] ?: 'USDT BINANCE')));

                        $payWay = ($method === 'bank') ? 'deposit' : $method;
                        $paymentDateStr = !empty($sub['payment_date'])
                            ? Carbon::parse($sub['payment_date'])->toDateString()
                            : now()->toDateString();
                        $issuerName = trim((string) ($sub['issuer_name'] ?? ''))
                            ?: (trim((string) ($sub['submitted_by_name'] ?? '')) ?: ($sale->customer?->name ?? 'Portal Web'));

                        // NEVER create a BankRecord for pending payments (BankRecord::booted triggers treasury balance recalc)
                        $usdtRecordId = null;
                        if ($method === 'usdt') {
                            $usdtRecord = UsdtRecord::create([
                                'sender_name' => $issuerName,
                                'usdt_date' => $paymentDateStr,
                                'amount' => $amount,
                                'reference' => $reference,
                                'image_path' => $localRelPath,
                                'status' => 'used',
                                'remaining_balance' => 0,
                                'customer_id' => $sale->customer_id,
                                'sale_id' => $sale->id,
                                'invoice_total' => $sale->total,
                            ]);
                            $usdtRecordId = $usdtRecord->id;
                        }

                        $payment = Payment::create([
                            'user_id' => $userId,
                            'sale_id' => $sale->id,
                            'amount' => $amount,
                            'currency' => $currencyCode,
                            'exchange_rate' => $exchangeRate,
                            'primary_exchange_rate' => $primaryRate,
                            'pay_way' => $payWay,
                            'type' => 'pay',
                            'status' => 'pending',
                            'bank' => $bankName,
                            'account_number' => $bankModel?->account_number,
                            'deposit_number' => $reference,
                            'payment_date' => $paymentDateStr,
                            'issuer_name' => $issuerName,
                            'bank_image' => ($method === 'bank') ? $localRelPath : null,
                            'zelle_image' => ($method === 'zelle' || $method === 'usdt') ? $localRelPath : null,
                            'usdt_record_id' => $usdtRecordId,
                        ]);

                        DB::commit();
                    } catch (\Throwable $txErr) {
                        DB::rollBack();
                        throw $txErr;
                    }

                    $storedFullPath = storage_path('app/public/' . $localRelPath);
                    if (is_file($storedFullPath)) {
                        $receiptsState[$localRelPath] = (int) @filemtime($storedFullPath);
                    }

                    $this->acknowledgePendingPayment($subId, [
                        'status' => 'synced',
                        'pos_payment_id' => $payment->id,
                        'pos_receipt_path' => $localRelPath,
                    ]);

                    $this->pushSingleInvoice($sale->id);
                    $ingested++;
                } catch (\Throwable $rowErr) {
                    Log::error("VPS Sync Error ingresando pago web #{$subId}: " . $rowErr->getMessage());
                }
            }

            if ($ingested > 0) {
                @file_put_contents($receiptsStateFile, json_encode($receiptsState));
                Log::info("VPS Sync: Pagos web en revisión ingresados al POS ({$ingested}).");
            }

            return [
                'success' => true,
                'ingested_payments' => $ingested,
                'rejected_payments' => $rejected,
            ];
        } catch (\Throwable $e) {
            Log::error("VPS Sync Exception Pull Pending Payments: " . $e->getMessage());
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    protected function findDuplicateReferenceReason(string $reference, string $method, ?int $bankId = null, ?string $bankName = null): ?string
    {
        $activeStatus = function ($q) {
            $q->whereNull('status')->orWhereNotIn('status', ['voided', 'rejected', 'cancelled']);
        };

        $detailQuery = SalePaymentDetail::where('reference_number', $reference)
            ->whereHas('sale', function ($q) {
                $q->whereNull('deletion_approved_at')
                    ->whereNotIn('status', ['voided', 'cancelled', 'anulated', 'returned']);
            });

        if ($method === 'zelle') {
            $detailQuery->where(function ($q) {
                $q->whereRaw("LOWER(COALESCE(payment_method, '')) = 'zelle'")
                    ->orWhereRaw("LOWER(COALESCE(bank_name, '')) LIKE '%zelle%'");
            });

            if ($detailQuery->exists()) {
                return 'El número de referencia ya fue utilizado en un pago Zelle inicial de una factura en el POS.';
            }

            if (ZelleRecord::where('reference', $reference)->where($activeStatus)->exists()) {
                return 'El número de referencia ya está registrado en los pagos Zelle del POS.';
            }

            return null;
        }

        if ($method === 'usdt') {
            $detailQuery->where(function ($q) {
                $q->whereRaw("LOWER(COALESCE(payment_method, '')) = 'usdt'")
                    ->orWhereRaw("LOWER(COALESCE(bank_name, '')) LIKE '%usdt%'")
                    ->orWhereRaw("LOWER(COALESCE(bank_name, '')) LIKE '%binance%'");
            });

            if ($detailQuery->exists()) {
                return 'El número de referencia ya fue utilizado en un pago USDT inicial de una factura en el POS.';
            }

            if (UsdtRecord::where('reference', $reference)->where($activeStatus)->exists()) {
                return 'El número de referencia ya está registrado en los pagos USDT del POS.';
            }

            return null;
        }

        // bank transfer / pago móvil
        if ($bankName !== null && trim($bankName) !== '') {
            $detailQuery->whereRaw("LOWER(TRIM(COALESCE(bank_name, ''))) = ?", [mb_strtolower(trim($bankName))]);
        } else {
            $detailQuery->whereRaw("LOWER(COALESCE(payment_method, '')) NOT IN ('zelle', 'usdt', 'cash', 'efectivo', 'credito', 'credit', 'wallet')")
                ->whereRaw("LOWER(COALESCE(bank_name, '')) NOT LIKE '%zelle%'")
                ->whereRaw("LOWER(COALESCE(bank_name, '')) NOT LIKE '%usdt%'")
                ->whereRaw("LOWER(COALESCE(bank_name, '')) NOT LIKE '%binance%'");
        }

        if ($detailQuery->exists()) {
            return 'El número de referencia ya fue utilizado en el pago inicial de una factura del mismo banco en el POS.';
        }

        $bankRecordQuery = BankRecord::where('reference', $reference)->where($activeStatus);
        if ($bankId) {
            $bankRecordQuery->where('bank_id', $bankId);
        }

        if ($bankRecordQuery->exists()) {
            return 'El número de referencia ya está registrado en los movimientos de este banco en el POS.';
        }

        return null;
    }

    protected function acknowledgePendingPayment(int $submissionId, array $payload): bool
    {
        try {
            $res = Http::withHeaders([
                'X-Sync-Token' => $this->token,
                'Accept' => 'application/json',
            ])->timeout(15)->post("{$this->baseUrl}/api/sync/payments/{$submissionId}/ack", $payload);

            if (!$res->successful()) {
                Log::warning("VPS Sync ACK Payment #{$submissionId} HTTP {$res->status()}: " . $res->body());
                return false;
            }

            return true;
        } catch (\Throwable $e) {
            Log::warning("VPS Sync ACK Payment #{$submissionId} Exception: " . $e->getMessage());
            return false;
        }
    }
}
