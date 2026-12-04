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

        $this->notifyOrders = (bool) ($user->notify_web_orders ?? false);
        $this->notifyPayments = (bool) ($user->notify_web_payments ?? false);
        $this->canApprovePayments = $user->can('payments.approve');

        if ($this->notifyOrders) {
            $this->lastSeenOrderId = (int) (Order::max('id') ?? 0);
        }

        if ($this->notifyPayments || $this->canApprovePayments) {
            $this->lastSeenPaymentId = (int) (Payment::where('status', 'pending')->max('id') ?? 0);
            $this->pendingPaymentsCount = (int) Payment::where('status', 'pending')->count();
        }
    }

    public function checkAlerts(): void
    {
        $user = Auth::user();
        if (!$user) {
            return;
        }

        if ($this->notifyPayments || $this->canApprovePayments) {
            $this->pendingPaymentsCount = (int) Payment::where('status', 'pending')->count();
        }

        if ($this->notifyOrders) {
            $newOrder = Order::with('customer:id,name')
                ->where('id', '>', $this->lastSeenOrderId)
                ->orderByDesc('id')
                ->first();

            if ($newOrder) {
                $this->lastSeenOrderId = (int) $newOrder->id;
                $orderRef = $newOrder->order_number ?: ('Orden #' . $newOrder->id);
                $customerName = $newOrder->customer?->name ?? 'Cliente';
                $this->dispatch(
                    'portal-alert-event',
                    type: 'order',
                    title: 'Nuevo Pedido Recibido',
                    message: "{$orderRef} — {$customerName}",
                    url: route('sales')
                );
            }
        }

        if ($this->notifyPayments) {
            $newPayment = Payment::with(['sale:id,invoice_number,customer_id', 'sale.customer:id,name'])
                ->where('status', 'pending')
                ->where('id', '>', $this->lastSeenPaymentId)
                ->orderByDesc('id')
                ->first();

            if ($newPayment) {
                $this->lastSeenPaymentId = (int) $newPayment->id;
                $customerName = $newPayment->sale?->customer?->name ?? 'Cliente';
                $methodText = $newPayment->bank ?: strtoupper((string) $newPayment->pay_way);
                $amtText = number_format((float) $newPayment->amount, 2) . ' ' . ($newPayment->currency ?: 'USD');
                $this->dispatch(
                    'portal-alert-event',
                    type: 'payment',
                    title: 'Nuevo Pago en Revisión',
                    message: "{$customerName} • {$methodText} • {$amtText}",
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
