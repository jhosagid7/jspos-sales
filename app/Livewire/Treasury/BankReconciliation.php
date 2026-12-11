<?php

namespace App\Livewire\Treasury;

use App\Models\Bank;
use App\Models\BankReconciliationBatch;
use App\Models\BankReconciliationItem;
use App\Services\BankReconciliationService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

class BankReconciliation extends Component
{
    use WithFileUploads, WithPagination;

    protected $paginationTheme = 'bootstrap';

    // Formulario de carga
    public string $selectedAccount = ''; // 'bank:<id>' | 'zelle' | 'usdt'
    public string $forcedParser = 'auto'; // auto | bdv | mercantil | capital_one | binance | gemini_ai
    public $pdfFile = null;

    // Lote activo y filtros
    public ?int $activeBatchId = null;
    public string $activeTab = 'all'; // all | reconciled | pending | unmatched_pos | ignored
    public string $search = '';

    // Modal de vinculación manual (soporta 1 o N pagos divididos)
    public bool $showManualModal = false;
    public ?int $manualItemId = null;
    public string $manualSearch = '';
    public array $manualSelectedIds = [];

    // Reasignación rápida de banco en pestaña "En POS sin PDF" (ej. Mercantil Personal → Jurídica)
    public array $reassignBankTargets = [];

    // Mensajes de feedback
    public ?string $statusMessage = null;
    public string $statusType = 'success';

    public function mount(): void
    {
        $user = Auth::user();
        if (
            !$user
            || (
                !$user->isSuperAdmin()
                && !$user->can('reconciliation.manage')
                && !\App\Services\ShortcutService::isMenuAllowedForUser('reconciliation.index', $user)
            )
        ) {
            abort(403, 'No tienes permiso para acceder a Conciliación Bancaria.');
        }

        $latest = BankReconciliationBatch::query()->latest('id')->first();
        if ($latest) {
            $this->activeBatchId = $latest->id;
        }
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function setTab(string $tab): void
    {
        $this->activeTab = $tab;
        $this->resetPage();
    }

    public function selectBatch(int $batchId): void
    {
        $this->activeBatchId = $batchId;
        $this->activeTab = 'all';
        $this->search = '';
        $this->resetPage();
    }

    public function processUpload(BankReconciliationService $service): void
    {
        $this->statusMessage = null;

        $this->validate([
            'selectedAccount' => 'required|string',
            'pdfFile' => 'required|file|mimes:pdf|max:20480', // Máx 20MB
            'forcedParser' => 'required|in:auto,bdv,mercantil,capital_one,binance,gemini_ai',
        ], [
            'selectedAccount.required' => 'Selecciona la cuenta bancaria, Zelle o Binance USDT a conciliar.',
            'pdfFile.required' => 'Adjunta el archivo PDF de movimientos descargado del banco.',
            'pdfFile.mimes' => 'El archivo debe ser un PDF válido (.pdf).',
            'pdfFile.max' => 'El PDF excede el tamaño máximo permitido de 20 MB.',
        ]);

        try {
            $accountType = 'bank';
            $bankId = null;
            $accountLabel = '';
            $currencyCode = 'VED';

            if ($this->selectedAccount === 'zelle') {
                $accountType = 'zelle';
                $accountLabel = 'Zelle (USD)';
                $currencyCode = 'USD';
            } elseif ($this->selectedAccount === 'usdt') {
                $accountType = 'usdt';
                $accountLabel = 'Binance (USDT)';
                $currencyCode = 'USDT';
            } elseif (str_starts_with($this->selectedAccount, 'bank:')) {
                $bankId = (int) substr($this->selectedAccount, 5);
                $bank = Bank::findOrFail($bankId);
                $accountType = 'bank';
                $accountLabel = $bank->name . ($bank->account_number ? ' (' . substr($bank->account_number, -4) . ')' : '');
                $currencyCode = strtoupper((string) ($bank->currency_code ?: 'VED'));
            } else {
                throw new \RuntimeException('Cuenta seleccionada no válida.');
            }

            $realPath = $this->pdfFile->getRealPath();
            $originalName = $this->pdfFile->getClientOriginalName();

            $batch = $service->reconcilePdf(
                pdfPath: $realPath,
                accountType: $accountType,
                bankId: $bankId,
                accountLabel: $accountLabel,
                currencyCode: $currencyCode,
                fileName: $originalName,
                forcedParser: $this->forcedParser,
                userId: Auth::id()
            );

            $this->activeBatchId = $batch->id;
            $this->activeTab = 'all';
            $this->search = '';
            $this->pdfFile = null;
            $this->resetPage();

            $this->statusType = 'success';
            $this->statusMessage = "Conciliación completada ({$batch->parser_used}): {$batch->credits_count} ingresos leídos · {$batch->reconciled_count} conciliados · {$batch->suggested_count} sugeridos · {$batch->unmatched_count} pendientes por registrar.";
        } catch (\Throwable $e) {
            Log::error('BankReconciliation upload error: ' . $e->getMessage(), [
                'account' => $this->selectedAccount,
                'parser' => $this->forcedParser,
            ]);
            $this->statusType = 'danger';
            $this->statusMessage = 'Error al procesar el PDF: ' . $e->getMessage();
        }
    }

    public function confirmSuggestion(int $itemId, BankReconciliationService $service): void
    {
        try {
            $service->confirmSuggestion($itemId, true, Auth::id());
            $this->statusType = 'success';
            $this->statusMessage = 'Movimiento confirmado y conciliado correctamente.';
        } catch (\Throwable $e) {
            $this->statusType = 'danger';
            $this->statusMessage = 'No se pudo confirmar: ' . $e->getMessage();
        }
    }

    public function confirmAllSuggestions(BankReconciliationService $service): void
    {
        if (!$this->activeBatchId) {
            return;
        }

        try {
            $count = $service->confirmAllSuggestions($this->activeBatchId, true, Auth::id());
            $this->statusType = 'success';
            $this->statusMessage = "Se confirmaron {$count} coincidencias sugeridas en un clic.";
        } catch (\Throwable $e) {
            $this->statusType = 'danger';
            $this->statusMessage = 'Error al confirmar sugerencias: ' . $e->getMessage();
        }
    }

    public function unmatchItem(int $itemId, BankReconciliationService $service): void
    {
        try {
            $service->unmatchItem($itemId);
            $this->statusType = 'info';
            $this->statusMessage = 'Movimiento desvinculado. Quedó como pendiente por registrar.';
        } catch (\Throwable $e) {
            $this->statusType = 'danger';
            $this->statusMessage = $e->getMessage();
        }
    }

    public function ignoreItem(int $itemId, BankReconciliationService $service): void
    {
        try {
            $service->ignoreItem($itemId);
            $this->statusType = 'info';
            $this->statusMessage = 'Movimiento marcado como ignorado (no suma en ingresos de clientes).';
        } catch (\Throwable $e) {
            $this->statusType = 'danger';
            $this->statusMessage = $e->getMessage();
        }
    }

    public function restoreItem(int $itemId, BankReconciliationService $service): void
    {
        try {
            $service->restoreItem($itemId);
            $this->statusType = 'info';
            $this->statusMessage = 'Movimiento restaurado a pendientes.';
        } catch (\Throwable $e) {
            $this->statusType = 'danger';
            $this->statusMessage = $e->getMessage();
        }
    }

    public function openManualModal(int $itemId): void
    {
        $this->manualItemId = $itemId;
        $this->manualSearch = '';
        $this->manualSelectedIds = [];
        $this->showManualModal = true;
    }

    public function closeManualModal(): void
    {
        $this->showManualModal = false;
        $this->manualItemId = null;
        $this->manualSearch = '';
        $this->manualSelectedIds = [];
    }

    public function linkManualRecord(string $recordType, int $recordId, BankReconciliationService $service): void
    {
        if (!$this->manualItemId) {
            return;
        }

        try {
            $service->manualMatch($this->manualItemId, $recordType, $recordId, true, Auth::id());
            $this->closeManualModal();
            $this->statusType = 'success';
            $this->statusMessage = 'Movimiento vinculado manualmente y conciliado.';
        } catch (\Throwable $e) {
            $this->statusType = 'danger';
            $this->statusMessage = 'Error al vincular: ' . $e->getMessage();
        }
    }

    public function linkSelectedManualRecords(string $recordType, BankReconciliationService $service): void
    {
        if (!$this->manualItemId || empty($this->manualSelectedIds)) {
            $this->statusType = 'warning';
            $this->statusMessage = 'Marca al menos un pago del POS para vincular.';
            return;
        }

        try {
            $ids = array_values(array_unique(array_map('intval', $this->manualSelectedIds)));
            $service->manualMatchMultiple($this->manualItemId, $recordType, $ids, true, Auth::id());
            $this->closeManualModal();
            $this->statusType = 'success';
            $this->statusMessage = count($ids) > 1
                ? 'Se vincularon ' . count($ids) . ' pagos del POS (pago dividido) al movimiento bancario.'
                : 'Movimiento vinculado manualmente y conciliado.';
        } catch (\Throwable $e) {
            $this->statusType = 'danger';
            $this->statusMessage = 'Error al vincular: ' . $e->getMessage();
        }
    }

    public function reassignBankRecord(int $recordId, BankReconciliationService $service): void
    {
        $newBankId = (int) ($this->reassignBankTargets[$recordId] ?? 0);
        if ($newBankId <= 0) {
            $this->statusType = 'warning';
            $this->statusMessage = 'Selecciona el banco destino correcto antes de mover el pago.';
            return;
        }

        try {
            $service->reassignBankRecord($recordId, $newBankId);
            unset($this->reassignBankTargets[$recordId]);
            $bank = Bank::find($newBankId);
            $bankName = $bank ? ($bank->name . ($bank->account_number ? ' (***' . substr($bank->account_number, -4) . ')' : '')) : ('#' . $newBankId);
            $this->statusType = 'success';
            $this->statusMessage = "Pago POS #{$recordId} movido a {$bankName} y saldos recalculados.";
        } catch (\Throwable $e) {
            $this->statusType = 'danger';
            $this->statusMessage = 'No se pudo mover el pago de banco: ' . $e->getMessage();
        }
    }

    public function deleteBatch(int $batchId): void
    {
        $batch = BankReconciliationBatch::find($batchId);
        if (!$batch) {
            return;
        }

        $batch->delete();

        if ($this->activeBatchId === $batchId) {
            $next = BankReconciliationBatch::query()->latest('id')->first();
            $this->activeBatchId = $next?->id;
            $this->activeTab = 'all';
            $this->resetPage();
        }

        $this->statusType = 'info';
        $this->statusMessage = 'Lote de conciliación eliminado.';
    }

    public function render(BankReconciliationService $service)
    {
        $banks = Bank::query()
            ->where('state', 1)
            ->orderBy('sort')
            ->orderBy('name')
            ->get(['id', 'name', 'account_number', 'currency_code']);

        $recentBatches = BankReconciliationBatch::query()
            ->with('user:id,name')
            ->latest('id')
            ->limit(15)
            ->get();

        $activeBatch = $this->activeBatchId
            ? BankReconciliationBatch::with('user:id,name')->find($this->activeBatchId)
            : null;

        $items = null;
        $unmatchedPos = collect();
        $unmatchedPosTotal = 0.0;
        $ignoredCount = 0;

        if ($activeBatch) {
            $ignoredCount = BankReconciliationItem::query()
                ->where('batch_id', $activeBatch->id)
                ->where('status', 'ignored')
                ->count();

            $unmatchedPos = $service->getUnmatchedPosRecords($activeBatch);
            $unmatchedPosTotal = round((float) $unmatchedPos->sum('amount'), 2);

            if ($this->activeTab !== 'unmatched_pos') {
                $query = BankReconciliationItem::query()
                    ->where('batch_id', $activeBatch->id);

                if ($this->activeTab === 'reconciled') {
                    $query->where('status', 'reconciled');
                } elseif ($this->activeTab === 'pending') {
                    $query->whereIn('status', ['suggested', 'unmatched']);
                } elseif ($this->activeTab === 'ignored') {
                    $query->where('status', 'ignored');
                } else {
                    $query->where('status', '!=', 'ignored');
                }

                $term = trim($this->search);
                if ($term !== '') {
                    $query->where(function ($q) use ($term) {
                        $q->where('reference', 'like', "%{$term}%")
                            ->orWhere('description', 'like', "%{$term}%")
                            ->orWhere('sender_name', 'like', "%{$term}%")
                            ->orWhere('matched_summary', 'like', "%{$term}%")
                            ->orWhere('amount', 'like', "%{$term}%");
                    });
                }

                $items = $query
                    ->orderByRaw("CASE status WHEN 'suggested' THEN 1 WHEN 'unmatched' THEN 2 WHEN 'reconciled' THEN 3 ELSE 4 END")
                    ->orderByDesc('transaction_date')
                    ->orderByDesc('id')
                    ->paginate(25);
            }
        }

        $manualItem = null;
        $manualCandidates = collect();
        if ($this->showManualModal && $this->manualItemId) {
            $manualItem = BankReconciliationItem::with('batch')->find($this->manualItemId);
            if ($manualItem) {
                $manualCandidates = $service->getCandidatePosRecordsForManualMatch($manualItem, $this->manualSearch);
            }
        }

        return view('livewire.treasury.bank-reconciliation', [
            'banks' => $banks,
            'recentBatches' => $recentBatches,
            'activeBatch' => $activeBatch,
            'items' => $items,
            'unmatchedPos' => $unmatchedPos,
            'unmatchedPosTotal' => $unmatchedPosTotal,
            'ignoredCount' => $ignoredCount,
            'manualItem' => $manualItem,
            'manualCandidates' => $manualCandidates,
        ]);
    }
}
