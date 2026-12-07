<?php

namespace App\Livewire\Header;

use App\Models\Order;
use App\Models\Payment;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

class PortalAlerts extends Component
{
    public bool $notifyOrders = false;
    public bool $notifyPayments = false;
    public bool $canApprovePayments = false;

    public int $lastSeenOrderId = 0;
    public int $lastSeenPaymentId = 0;
    public int $pendingPaymentsCount = 0;

    public function mount(): void
    {
        $user = Auth::user();
        if (!$user) {
            return;
        }

        $this->syncUserFlags($user);

        $orderKey = "portal_alerts_last_order_{$user->id}";
        $paymentKey = "portal_alerts_last_payment_{$user->id}";

        if (!session()->has($orderKey)) {
            $maxOrderId = (int) (Order::max('id') ?? 0);
            session([$orderKey => $maxOrderId]);
        }
        $this->lastSeenOrderId = (int) session($orderKey, 0);

        if (!session()->has($paymentKey)) {
            $maxPaymentId = (int) (Payment::where('status', 'pending')->max('id') ?? 0);
            session([$paymentKey => $maxPaymentId]);
        }
        $this->lastSeenPaymentId = (int) session($paymentKey, 0);

        if ($this->notifyPayments || $this->canApprovePayments) {
            $this->pendingPaymentsCount = (int) Payment::where('status', 'pending')->count();
        }
    }

    protected function syncUserFlags($user): void
    {
        $this->notifyOrders = (bool) ($user->notify_web_orders ?? false);
        $this->notifyPayments = (bool) ($user->notify_web_payments ?? false);
        $this->canApprovePayments = $user->can('payments.approve');
    }

    public function checkAlerts(): void
    {
        try {
            $this->runCheckAlerts();
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::debug('PortalAlerts check skipped: ' . $e->getMessage());
        }
    }

    protected function runCheckAlerts(): void
    {
        $user = Auth::user()?->fresh();
        if (!$user) {
            return;
        }

        $this->syncUserFlags($user);

        if ($this->notifyPayments || $this->canApprovePayments) {
            $this->pendingPaymentsCount = (int) Payment::where('status', 'pending')->count();
        }

        $orderKey = "portal_alerts_last_order_{$user->id}";
        $paymentKey = "portal_alerts_last_payment_{$user->id}";

        if ($this->notifyOrders) {
            $lastOrder = max($this->lastSeenOrderId, (int) session($orderKey, 0));
            $newOrders = Order::with('customer:id,name')
                ->where('id', '>', $lastOrder)
                ->orderBy('id', 'asc')
                ->limit(3)
                ->get();

            if ($newOrders->isNotEmpty()) {
                $latest = $newOrders->last();
                $this->lastSeenOrderId = (int) $latest->id;
                session([$orderKey => $this->lastSeenOrderId]);

                $count = $newOrders->count();
                $orderRef = $latest->order_number ?: ('Orden #' . $latest->id);
                $customerName = $latest->customer?->name ?? 'Cliente';
                $msg = $count > 1
                    ? "{$count} pedidos nuevos (último: {$orderRef} — {$customerName})"
                    : "{$orderRef} — {$customerName}";

                $this->dispatch(
                    'portal-alert-event',
                    eventKey: 'order-' . $latest->id,
                    type: 'order',
                    badge: 'NUEVO PEDIDO',
                    title: 'Pedido Recibido',
                    message: $msg,
                    cta: 'Abrir Pedidos / Ventas',
                    url: route('sales')
                );
            }
        }

        if ($this->notifyPayments) {
            $lastPayment = max($this->lastSeenPaymentId, (int) session($paymentKey, 0));
            $newPayments = Payment::with(['sale:id,invoice_number,customer_id', 'sale.customer:id,name'])
                ->where('status', 'pending')
                ->where('id', '>', $lastPayment)
                ->orderBy('id', 'asc')
                ->limit(3)
                ->get();

            if ($newPayments->isNotEmpty()) {
                $latest = $newPayments->last();
                $this->lastSeenPaymentId = (int) $latest->id;
                session([$paymentKey => $this->lastSeenPaymentId]);

                $count = $newPayments->count();
                $customerName = $latest->sale?->customer?->name ?? 'Cliente';
                $methodText = $latest->bank ?: strtoupper((string) $latest->pay_way);
                $amtText = number_format((float) $latest->amount, 2) . ' ' . ($latest->currency ?: 'USD');
                $msg = $count > 1
                    ? "{$count} pagos nuevos (último: {$customerName} • {$amtText})"
                    : "{$customerName} • {$methodText} • {$amtText}";

                $this->dispatch(
                    'portal-alert-event',
                    eventKey: 'payment-' . $latest->id,
                    type: 'payment',
                    badge: 'PAGO EN REVISIÓN',
                    title: 'Nuevo Comprobante Subido',
                    message: $msg,
                    cta: 'Ir a Pagos por Aprobar',
                    url: route('payments.pending.queue')
                );
            }
        }
    }

    public function render()
    {
        return view('livewire.header.portal-alerts');
    }
}
