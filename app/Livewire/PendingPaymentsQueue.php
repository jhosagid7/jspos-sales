<?php

namespace App\Livewire;

use App\Models\CashRegister;
use App\Models\CollectionSheet;
use App\Models\Configuration;
use App\Models\Payment;
use App\Models\Sale;
use App\Models\User;
use App\Services\CashRegisterService;
use App\Services\VpsSyncService;
use App\Traits\CollectionSheetTrait;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Component;
use Livewire\WithPagination;

class PendingPaymentsQueue extends Component
{
    use WithPagination, CollectionSheetTrait;

    protected $paginationTheme = 'bootstrap';

    public string $search = '';
    public string $methodFilter = '';
    public string $sellerFilter = '';
    public bool $onlySinRef = false;

    // Receipt preview modal
    public ?string $previewReceiptUrl = null;
    public ?string $previewTitle = null;
    public bool $previewIsPdf = false;

    // Edit payment modal
    public ?int $editingPaymentId = null;
    public $editPaymentRef = '';
    public $editPaymentAmount = '';
    public $editPaymentRate = '';
    public $editPaymentDate = '';
    public $editPaymentComment = '';

    // Reject modal
    public ?int $rejectingPaymentId = null;
    public string $rejectionReason = '';

    public function mount(): void
    {
        session(['map' => 'Pagos en Revisión', 'child' => 'Cola de Aprobación', 'rest' => '', 'pos' => 'Pagos por Aprobar']);
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedMethodFilter(): void
    {
        $this->resetPage();
    }

    public function updatedSellerFilter(): void
    {
        $this->resetPage();
    }

    public function updatedOnlySinRef(): void
    {
        $this->resetPage();
    }

    public function openReceipt(int $paymentId): void
    {
        $payment = Payment::with(['sale', 'bankRecord', 'zelleRecord', 'usdtRecord'])->find($paymentId);
        if (!$payment) {
            return;
        }

        $relPath = $this->resolveReceiptPath($payment);
        if (!$relPath) {
            $this->dispatch('noty', msg: 'Este pago no tiene comprobante adjunto.');
            return;
        }

        $this->previewReceiptUrl = asset('storage/' . ltrim($relPath, '/'));
        $this->previewTitle = 'Comprobante #' . $payment->id . ' — Ref: ' . ($payment->deposit_number ?: 'N/A');
        $this->previewIsPdf = str_ends_with(strtolower($relPath), '.pdf');
    }

    public function closeReceipt(): void
    {
        $this->previewReceiptUrl = null;
        $this->previewTitle = null;
        $this->previewIsPdf = false;
    }

    public function openEditModal(int $paymentId): void
    {
        if (!auth()->user()->can('payments.approve')) {
            $this->dispatch('noty', msg: 'NO TIENES PERMISO PARA EDITAR PAGOS');
            return;
        }

        $payment = Payment::find($paymentId);
        if (!$payment || $payment->status !== 'pending') {
            $this->dispatch('noty', msg: 'El pago ya no está pendiente de revisión.');
            return;
        }

        $this->editingPaymentId = $payment->id;
        $this->editPaymentRef = $payment->deposit_number ?? '';
        $this->editPaymentAmount = number_format((float) $payment->amount, 2, '.', '');
        $rateStr = number_format((float) ($payment->exchange_rate ?: 1), 4, '.', '');
        $this->editPaymentRate = str_contains($rateStr, '.') ? rtrim(rtrim($rateStr, '0'), '.') : $rateStr;
        $this->editPaymentDate = $payment->payment_date
            ? Carbon::parse($payment->payment_date)->format('Y-m-d')
            : date('Y-m-d');
        $this->editPaymentComment = (string) ($payment->modification_comment ?? '');
    }

    public function closeEditModal(): void
    {
        $this->editingPaymentId = null;
        $this->resetValidation();
    }

    public function saveEditPayment(): void
    {
        if (!auth()->user()->can('payments.approve')) {
            $this->dispatch('noty', msg: 'NO TIENES PERMISO PARA EDITAR PAGOS');
            return;
        }

        $this->validate([
            'editPaymentRef' => 'required|string|min:3|max:120',
            'editPaymentAmount' => 'required|numeric|min:0.01',
            'editPaymentRate' => 'required|numeric|min:0.0001',
            'editPaymentDate' => 'required|date',
            'editPaymentComment' => 'nullable|string|max:500',
        ]);

        if (str_starts_with(strtoupper(trim((string) $this->editPaymentRef)), 'SIN-REF-')) {
            $this->dispatch('noty', msg: 'Debes ingresar la referencia real del banco (no se permite guardar SIN-REF-).');
            return;
        }

        try {
            DB::beginTransaction();
            $payment = Payment::with(['bankRecord', 'zelleRecord', 'usdtRecord'])->find($this->editingPaymentId);
            if (!$payment || $payment->status !== 'pending') {
                DB::rollBack();
                $this->dispatch('noty', msg: 'El pago ya no está en estado pendiente.');
                $this->closeEditModal();
                return;
            }

            $cleanRef = trim((string) $this->editPaymentRef);
            $payment->deposit_number = $cleanRef;
            $payment->amount = (float) $this->editPaymentAmount;
            $payment->exchange_rate = (float) $this->editPaymentRate;
            $payment->payment_date = $this->editPaymentDate;
            $payment->modification_comment = trim((string) $this->editPaymentComment) ?: null;
            $payment->save();

            if ($payment->bankRecord) {
                $payment->bankRecord->update(['reference' => $cleanRef]);
            }
            if ($payment->zelleRecord) {
                $payment->zelleRecord->update(['reference' => $cleanRef]);
            }
            if ($payment->usdtRecord) {
                $payment->usdtRecord->update(['reference' => $cleanRef]);
            }

            DB::commit();
            VpsSyncService::pushSingleInvoiceSafe($payment->sale_id);
            $this->closeEditModal();
            $this->dispatch('noty', msg: 'PAGO ACTUALIZADO CORRECTAMENTE');
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->dispatch('noty', msg: 'Error al editar pago: ' . $e->getMessage());
        }
    }

    public function approvePayment(CashRegisterService $cashRegisterService, int $paymentId): void
    {
        if (!auth()->user()->can('payments.approve')) {
            $this->dispatch('noty', msg: 'NO TIENES PERMISO PARA APROBAR PAGOS');
            return;
        }

        try {
            DB::beginTransaction();
            $payment = Payment::with(['sale', 'debitNote'])->find($paymentId);
            if (!$payment || $payment->status !== 'pending') {
                DB::rollBack();
                $this->dispatch('noty', msg: 'El pago ya fue procesado anteriormente.');
                return;
            }

            if (str_starts_with(strtoupper(trim((string) $payment->deposit_number)), 'SIN-REF-')) {
                DB::rollBack();
                $this->dispatch('noty', msg: 'Este pago fue subido sin referencia visible (mismo banco). Edita el pago y coloca la referencia real del banco antes de aprobarlo.');
                return;
            }

            $activeRegister = $cashRegisterService->getActiveCashRegister(auth()->id());
            if (!$activeRegister) {
                $config = Configuration::first();
                if ($config && $config->enable_shared_cash_register) {
                    $activeRegister = CashRegister::where('status', 'open')->latest()->first();
                }
            }

            if (!$activeRegister) {
                throw new \RuntimeException('NO HAY CAJA ABIERTA para recibir este pago. Abra una caja o active el modo compartido.');
            }

            if ($payment->debit_note_id) {
                $cashRegisterService->recordDebitNoteMovement(
                    $activeRegister->id,
                    $payment->debit_note_id,
                    $payment->currency,
                    $payment->amount,
                    "Aprobación de pago #{$payment->id} (Nota Débito)"
                );
            } else {
                $cashRegisterService->recordSaleMovement(
                    $activeRegister->id,
                    $payment->sale_id,
                    'sale_payment',
                    $payment->currency,
                    $payment->amount,
                    "Aprobación de pago #{$payment->id} (Ref: {$payment->deposit_number})"
                );
            }

            $currentSheetId = $this->getOrCreateCollectionSheet();
            $currentSheet = CollectionSheet::find($currentSheetId);

            $payment->update([
                'status' => 'approved',
                'collection_sheet_id' => $currentSheetId,
            ]);

            if ($payment->debit_note_id && $payment->debitNote) {
                $payment->debitNote->checkSettlement();
            }

            if ($payment->sale_id) {
                $sale = Sale::find($payment->sale_id);
                if ($sale) {
                    $sale->checkSettlement();
                }
            }

            if ($currentSheet) {
                $amountUSD = (float) $payment->amount / ((float) $payment->exchange_rate > 0 ? (float) $payment->exchange_rate : 1.0);
                $currentSheet->increment('total_amount', $amountUSD);
            }

            DB::commit();
            VpsSyncService::pushSingleInvoiceSafe($payment->sale_id);
            $this->dispatch('noty', msg: 'PAGO APROBADO Y REGISTRADO EN CAJA');
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->dispatch('noty', msg: 'Error al aprobar: ' . $e->getMessage());
        }
    }

    public function openRejectModal(int $paymentId): void
    {
        if (!auth()->user()->can('payments.approve')) {
            $this->dispatch('noty', msg: 'NO TIENES PERMISO PARA RECHAZAR PAGOS');
            return;
        }

        $this->rejectingPaymentId = $paymentId;
        $this->rejectionReason = '';
    }

    public function closeRejectModal(): void
    {
        $this->rejectingPaymentId = null;
        $this->rejectionReason = '';
    }

    public function confirmRejectPayment(): void
    {
        if (!auth()->user()->can('payments.approve')) {
            $this->dispatch('noty', msg: 'NO TIENES PERMISO PARA RECHAZAR PAGOS');
            return;
        }

        $reason = trim($this->rejectionReason);
        if ($reason === '') {
            $this->dispatch('noty', msg: 'Debes indicar un motivo de rechazo.');
            return;
        }

        try {
            $payment = Payment::find($this->rejectingPaymentId);
            if ($payment && $payment->status === 'pending') {
                $payment->update([
                    'status' => 'rejected',
                    'rejection_reason' => $reason,
                ]);
                VpsSyncService::pushSingleInvoiceSafe($payment->sale_id);
                $this->dispatch('noty', msg: 'PAGO RECHAZADO CORRECTAMENTE');
            }
            $this->closeRejectModal();
        } catch (\Throwable $e) {
            $this->dispatch('noty', msg: 'Error al rechazar: ' . $e->getMessage());
        }
    }

    public function resolveReceiptPath(Payment $payment): ?string
    {
        foreach ([
            $payment->bank_image,
            $payment->zelle_image,
            $payment->bankRecord?->image_path,
            $payment->zelleRecord?->image_path,
            $payment->usdtRecord?->image_path,
        ] as $path) {
            if (!empty(trim((string) $path))) {
                return trim((string) $path);
            }
        }

        return null;
    }

    public function render()
    {
        $baseQuery = Payment::with(['sale.customer', 'user', 'bankRecord', 'zelleRecord', 'usdtRecord'])
            ->where('status', 'pending');

        $allPending = (clone $baseQuery)->get(['id', 'amount', 'exchange_rate', 'deposit_number']);
        $stats = [
            'total_count' => $allPending->count(),
            'total_usd' => round($allPending->sum(function ($p) {
                $rate = (float) ($p->exchange_rate ?? 0) > 0 ? (float) $p->exchange_rate : 1.0;
                return (float) $p->amount / $rate;
            }), 2),
            'sin_ref_count' => $allPending->filter(
                fn ($p) => str_starts_with(strtoupper(trim((string) $p->deposit_number)), 'SIN-REF-')
            )->count(),
        ];

        $query = clone $baseQuery;

        if (trim($this->search) !== '') {
            $term = '%' . trim($this->search) . '%';
            $query->where(function ($q) use ($term) {
                $q->where('deposit_number', 'like', $term)
                    ->orWhere('bank', 'like', $term)
                    ->orWhere('issuer_name', 'like', $term)
                    ->orWhereHas('sale', function ($sq) use ($term) {
                        $sq->where('invoice_number', 'like', $term)
                            ->orWhereHas('customer', fn ($cq) => $cq->where('name', 'like', $term));
                    });
            });
        }

        if ($this->methodFilter !== '') {
            if ($this->methodFilter === 'deposit') {
                $query->whereIn('pay_way', ['deposit', 'bank']);
            } else {
                $query->where('pay_way', $this->methodFilter);
            }
        }

        if ($this->sellerFilter !== '') {
            $query->where('user_id', (int) $this->sellerFilter);
        }

        if ($this->onlySinRef) {
            $query->where('deposit_number', 'like', 'SIN-REF-%');
        }

        $payments = $query->orderByDesc('id')->paginate(20);
        $sellers = User::whereIn('id', Payment::where('status', 'pending')->distinct()->pluck('user_id'))
            ->orderBy('name')
            ->get(['id', 'name']);

        return view('livewire.payments.pending-payments-queue', compact('payments', 'stats', 'sellers'));
    }
}
