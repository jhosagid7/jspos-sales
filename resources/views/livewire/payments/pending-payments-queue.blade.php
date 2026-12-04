<div class="container-fluid py-3" wire:poll.15s>
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3">
        <div>
            <h4 class="mb-0 font-weight-bold text-dark">
                <i class="fas fa-receipt text-warning mr-2"></i>Pagos en Revisión / Por Aprobar
            </h4>
            <small class="text-muted">Cola centralizada en tiempo real (Portal Web y Apps). Se actualiza automáticamente cada 15 segundos.</small>
        </div>
        <a href="{{ route('reports.accounts.receivable') }}" class="btn btn-sm btn-outline-secondary mt-2 mt-sm-0">
            <i class="fas fa-file-invoice-dollar mr-1"></i> Ir a Cuentas por Cobrar
        </a>
    </div>

    {{-- Summary KPIs --}}
    <div class="row mb-3">
        <div class="col-md-4 mb-2">
            <div class="card border-left-warning shadow-sm mb-0">
                <div class="card-body py-2 px-3">
                    <div class="text-xs font-weight-bold text-uppercase text-muted">Pagos Pendientes</div>
                    <div class="h4 mb-0 font-weight-bold text-dark">{{ $stats['total_count'] }}</div>
                </div>
            </div>
        </div>
        <div class="col-md-4 mb-2">
            <div class="card border-left-info shadow-sm mb-0">
                <div class="card-body py-2 px-3">
                    <div class="text-xs font-weight-bold text-uppercase text-muted">Total en Revisión (USD)</div>
                    <div class="h4 mb-0 font-weight-bold text-info">${{ number_format($stats['total_usd'], 2) }}</div>
                </div>
            </div>
        </div>
        <div class="col-md-4 mb-2">
            <div class="card border-left-danger shadow-sm mb-0">
                <div class="card-body py-2 px-3">
                    <div class="text-xs font-weight-bold text-uppercase text-muted">Esperando Referencia Real (SIN-REF)</div>
                    <div class="h4 mb-0 font-weight-bold {{ $stats['sin_ref_count'] > 0 ? 'text-danger' : 'text-success' }}">
                        {{ $stats['sin_ref_count'] }}
                    </div>
                </div>
            </div>
        </div>
    </div>

    {{-- Filters --}}
    <div class="card shadow-sm mb-3">
        <div class="card-body py-2 px-3">
            <div class="row align-items-center">
                <div class="col-md-4 mb-2 mb-md-0">
                    <input wire:model.live.debounce.300ms="search" type="text" class="form-control form-control-sm"
                           placeholder="Buscar cliente, factura, referencia, banco...">
                </div>
                <div class="col-md-3 mb-2 mb-md-0">
                    <select wire:model.live="methodFilter" class="form-control form-control-sm">
                        <option value="">Todos los medios</option>
                        <option value="deposit">Banco / Transferencia</option>
                        <option value="zelle">Zelle</option>
                        <option value="usdt">USDT</option>
                    </select>
                </div>
                <div class="col-md-3 mb-2 mb-md-0">
                    <select wire:model.live="sellerFilter" class="form-control form-control-sm">
                        <option value="">Todos los vendedores</option>
                        @foreach($sellers as $s)
                            <option value="{{ $s->id }}">{{ $s->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2">
                    <div class="custom-control custom-checkbox">
                        <input wire:model.live="onlySinRef" type="checkbox" class="custom-control-input" id="onlySinRefCheck">
                        <label class="custom-control-label small font-weight-bold text-danger" for="onlySinRefCheck">
                            Solo SIN-REF
                        </label>
                    </div>
                </div>
            </div>
        </div>
    </div>

    {{-- Payments Queue Table --}}
    <div class="card shadow-sm">
        <div class="table-responsive">
            <table class="table table-hover table-sm mb-0 align-middle">
                <thead class="thead-light">
                    <tr>
                        <th>Fecha / Hora</th>
                        <th>Cliente / Factura</th>
                        <th>Medio / Banco</th>
                        <th>Referencia</th>
                        <th class="text-right">Monto</th>
                        <th class="text-center">Capture</th>
                        <th class="text-right">Acciones</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($payments as $p)
                        @php
                            $rate = (float) ($p->exchange_rate ?? 0) > 0 ? (float) $p->exchange_rate : 1.0;
                            $amountUsd = (float) $p->amount / $rate;
                            $isSinRef = str_starts_with(strtoupper(trim((string) $p->deposit_number)), 'SIN-REF-');
                            $hasReceipt = $this->resolveReceiptPath($p) !== null;
                        @endphp
                        <tr class="{{ $isSinRef ? 'table-warning' : '' }}">
                            <td class="small">
                                <div class="font-weight-bold">{{ $p->payment_date ? \Carbon\Carbon::parse($p->payment_date)->format('d/m/Y') : '-' }}</div>
                                <div class="text-muted">{{ $p->created_at?->diffForHumans() }}</div>
                            </td>
                            <td>
                                <div class="font-weight-bold text-dark">{{ $p->sale?->customer?->name ?? 'Cliente' }}</div>
                                <div class="small text-muted">
                                    Factura: <span class="font-weight-bold text-primary">{{ $p->sale?->invoice_number ?? ('#' . $p->sale_id) }}</span>
                                    @if($p->user)
                                        &bull; Subido por: {{ $p->user->name }}
                                    @endif
                                </div>
                            </td>
                            <td class="small">
                                <span class="badge badge-info text-uppercase">{{ $p->pay_way === 'deposit' ? 'BANCO' : strtoupper((string) $p->pay_way) }}</span>
                                <div class="font-weight-bold mt-1">{{ $p->bank ?: '-' }}</div>
                                @if($p->issuer_name)
                                    <div class="text-muted">Titular: {{ $p->issuer_name }}</div>
                                @endif
                            </td>
                            <td class="small">
                                <div class="font-weight-bold font-monospace">{{ $p->deposit_number ?: 'N/A' }}</div>
                                @if($isSinRef)
                                    <span class="badge badge-danger mt-1">⚠️ Editar ref. real antes de aprobar</span>
                                @endif
                            </td>
                            <td class="text-right">
                                <div class="font-weight-bold text-success">${{ number_format($amountUsd, 2) }}</div>
                                @if(strtoupper((string) $p->currency) !== 'USD')
                                    <div class="small text-muted">
                                        {{ number_format((float) $p->amount, 2) }} {{ $p->currency }}
                                        (Tasa: {{ rtrim(rtrim(number_format($rate, 4, '.', ''), '0'), '.') }})
                                    </div>
                                @endif
                            </td>
                            <td class="text-center">
                                @if($hasReceipt)
                                    <button type="button" wire:click="openReceipt({{ $p->id }})" class="btn btn-xs btn-outline-primary">
                                        <i class="fas fa-image mr-1"></i> Ver Capture
                                    </button>
                                @else
                                    <span class="text-muted small">Sin adjunto</span>
                                @endif
                            </td>
                            <td class="text-right text-nowrap">
                                <button type="button" wire:click="openEditModal({{ $p->id }})"
                                        class="btn btn-xs btn-outline-secondary" title="Editar referencia, monto o tasa">
                                    <i class="fas fa-edit"></i> Editar
                                </button>
                                <button type="button"
                                        wire:click="approvePayment({{ $p->id }})"
                                        wire:confirm="¿Confirmas que verificaste los fondos y deseas APROBAR este pago?"
                                        class="btn btn-xs {{ $isSinRef ? 'btn-secondary' : 'btn-success' }}"
                                        title="{{ $isSinRef ? 'Edita la referencia real antes de aprobar' : 'Aprobar pago y registrar en caja' }}">
                                    <i class="fas fa-check"></i> Aprobar
                                </button>
                                <button type="button" wire:click="openRejectModal({{ $p->id }})"
                                        class="btn btn-xs btn-outline-danger" title="Rechazar pago">
                                    <i class="fas fa-times"></i>
                                </button>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="text-center py-5 text-muted">
                                <i class="fas fa-check-circle fa-2x text-success mb-2 d-block"></i>
                                No hay pagos pendientes por aprobar en este momento.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($payments->hasPages())
            <div class="card-footer py-2">
                {{ $payments->links() }}
            </div>
        @endif
    </div>

    {{-- Receipt Preview Modal --}}
    @if($previewReceiptUrl)
        <div class="modal fade show d-block" tabindex="-1" style="background: rgba(0,0,0,0.65);">
            <div class="modal-dialog modal-lg modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header py-2">
                        <h6 class="modal-title font-weight-bold">{{ $previewTitle }}</h6>
                        <button type="button" class="close" wire:click="closeReceipt">&times;</button>
                    </div>
                    <div class="modal-body text-center bg-light">
                        @if($previewIsPdf)
                            <iframe src="{{ $previewReceiptUrl }}" style="width:100%; height:70vh; border:0;"></iframe>
                        @else
                            <img src="{{ $previewReceiptUrl }}" alt="Comprobante" class="img-fluid rounded shadow-sm" style="max-height:75vh;">
                        @endif
                    </div>
                    <div class="modal-footer py-2">
                        <a href="{{ $previewReceiptUrl }}" target="_blank" class="btn btn-sm btn-outline-primary">
                            <i class="fas fa-external-link-alt mr-1"></i> Abrir en pestaña nueva
                        </a>
                        <button type="button" class="btn btn-sm btn-secondary" wire:click="closeReceipt">Cerrar</button>
                    </div>
                </div>
            </div>
        </div>
    @endif

    {{-- Edit Payment Modal --}}
    @if($editingPaymentId)
        <div class="modal fade show d-block" tabindex="-1" style="background: rgba(0,0,0,0.55);">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header py-2">
                        <h6 class="modal-title font-weight-bold">Editar Pago #{{ $editingPaymentId }}</h6>
                        <button type="button" class="close" wire:click="closeEditModal">&times;</button>
                    </div>
                    <div class="modal-body">
                        <div class="form-group mb-2">
                            <label class="small font-weight-bold">Referencia Bancaria Real *</label>
                            <input wire:model="editPaymentRef" type="text" class="form-control form-control-sm" placeholder="Ingresa la referencia real del banco">
                            @error('editPaymentRef') <small class="text-danger">{{ $message }}</small> @enderror
                        </div>
                        <div class="row">
                            <div class="col-6 form-group mb-2">
                                <label class="small font-weight-bold">Monto *</label>
                                <input wire:model="editPaymentAmount" type="number" step="0.01" class="form-control form-control-sm">
                                @error('editPaymentAmount') <small class="text-danger">{{ $message }}</small> @enderror
                            </div>
                            <div class="col-6 form-group mb-2">
                                <label class="small font-weight-bold">Tasa *</label>
                                <input wire:model="editPaymentRate" type="number" step="0.0001" class="form-control form-control-sm">
                                @error('editPaymentRate') <small class="text-danger">{{ $message }}</small> @enderror
                            </div>
                        </div>
                        <div class="form-group mb-2">
                            <label class="small font-weight-bold">Fecha del Pago *</label>
                            <input wire:model="editPaymentDate" type="date" class="form-control form-control-sm">
                            @error('editPaymentDate') <small class="text-danger">{{ $message }}</small> @enderror
                        </div>
                        <div class="form-group mb-0">
                            <label class="small font-weight-bold">Observación (Opcional)</label>
                            <input wire:model="editPaymentComment" type="text" class="form-control form-control-sm" placeholder="Nota administrativa">
                        </div>
                    </div>
                    <div class="modal-footer py-2">
                        <button type="button" class="btn btn-sm btn-secondary" wire:click="closeEditModal">Cancelar</button>
                        <button type="button" class="btn btn-sm btn-primary" wire:click="saveEditPayment">
                            <i class="fas fa-save mr-1"></i> Guardar Cambios
                        </button>
                    </div>
                </div>
            </div>
        </div>
    @endif

    {{-- Reject Payment Modal --}}
    @if($rejectingPaymentId)
        <div class="modal fade show d-block" tabindex="-1" style="background: rgba(0,0,0,0.55);">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header py-2 bg-danger text-white">
                        <h6 class="modal-title font-weight-bold">Rechazar Pago #{{ $rejectingPaymentId }}</h6>
                        <button type="button" class="close text-white" wire:click="closeRejectModal">&times;</button>
                    </div>
                    <div class="modal-body">
                        <label class="small font-weight-bold">Motivo del rechazo *</label>
                        <textarea wire:model="rejectionReason" rows="3" class="form-control form-control-sm"
                                  placeholder="Ej: Fondos no recibidos en cuenta / comprobante ilegible..."></textarea>
                    </div>
                    <div class="modal-footer py-2">
                        <button type="button" class="btn btn-sm btn-secondary" wire:click="closeRejectModal">Cancelar</button>
                        <button type="button" class="btn btn-sm btn-danger" wire:click="confirmRejectPayment">
                            <i class="fas fa-times mr-1"></i> Confirmar Rechazo
                        </button>
                    </div>
                </div>
            </div>
        </div>
    @endif
</div>
