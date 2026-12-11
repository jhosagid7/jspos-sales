<div class="container-fluid py-3">
    {{-- Encabezado --}}
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3">
        <div>
            <h4 class="mb-0 font-weight-bold text-dark">
                <i class="fas fa-balance-scale text-info mr-2"></i>Conciliación Bancaria (PDF vs. POS)
            </h4>
            <small class="text-muted">
                Sube el PDF de movimientos del día o del mes (BDV, Mercantil, Capital One Zelle, Binance USDT u otro banco vía Gemini IA) y crúzalo automáticamente contra los pagos registrados.
            </small>
        </div>
    </div>

    {{-- Alerta de estado --}}
    @if ($statusMessage)
        <div class="alert alert-{{ $statusType }} alert-dismissible fade show shadow-sm" role="alert">
            <i class="fas {{ $statusType === 'danger' ? 'fa-exclamation-triangle' : ($statusType === 'success' ? 'fa-check-circle' : 'fa-info-circle') }} mr-1"></i>
            {{ $statusMessage }}
            <button type="button" class="close" wire:click="$set('statusMessage', null)"><span>&times;</span></button>
        </div>
    @endif

    {{-- Panel de Carga de PDF --}}
    <div class="card shadow-sm border-0 mb-3">
        <div class="card-header bg-white border-bottom py-2">
            <h6 class="mb-0 font-weight-bold text-primary">
                <i class="fas fa-file-pdf mr-1 text-danger"></i> Nueva Conciliación
            </h6>
        </div>
        <div class="card-body py-3">
            <form wire:submit.prevent="processUpload">
                <div class="row align-items-end">
                    <div class="col-md-4 mb-2 mb-md-0">
                        <label class="small font-weight-bold text-muted mb-1">1. Cuenta / Método de Pago</label>
                        <select wire:model="selectedAccount" class="form-control form-control-sm">
                            <option value="">-- Selecciona una cuenta --</option>
                            <optgroup label="Bancos Nacionales / Cuentas Activas">
                                @foreach ($banks as $bank)
                                    <option value="bank:{{ $bank->id }}">
                                        {{ $bank->name }}
                                        @if ($bank->account_number)
                                            (***{{ substr($bank->account_number, -4) }})
                                        @endif
                                        [{{ strtoupper($bank->currency_code ?: 'VED') }}]
                                    </option>
                                @endforeach
                            </optgroup>
                            <optgroup label="Divisas / Cripto">
                                <option value="zelle">Zelle (USD) — Capital One / BofA / Otros</option>
                                <option value="usdt">Binance Pay (USDT)</option>
                            </optgroup>
                        </select>
                        @error('selectedAccount')
                            <span class="text-danger small">{{ $message }}</span>
                        @enderror
                    </div>

                    <div class="col-md-4 mb-2 mb-md-0">
                        <label class="small font-weight-bold text-muted mb-1">2. Archivo PDF del Banco</label>
                        <input type="file" wire:model="pdfFile" accept="application/pdf,.pdf" class="form-control-file form-control-sm border rounded p-1 bg-light">
                        @error('pdfFile')
                            <span class="text-danger small d-block">{{ $message }}</span>
                        @enderror
                    </div>

                    <div class="col-md-2 mb-2 mb-md-0">
                        <label class="small font-weight-bold text-muted mb-1">3. Lector PDF</label>
                        <select wire:model="forcedParser" class="form-control form-control-sm">
                            <option value="auto">Automático (Recomendado)</option>
                            <option value="bdv">Banco de Venezuela (BDV)</option>
                            <option value="mercantil">Banco Mercantil</option>
                            <option value="capital_one">Capital One (Zelle)</option>
                            <option value="binance">Binance (USDT)</option>
                            <option value="gemini_ai">Gemini IA (Cualquier Banco)</option>
                        </select>
                    </div>

                    <div class="col-md-2">
                        <button type="submit" class="btn btn-primary btn-sm btn-block font-weight-bold" wire:loading.attr="disabled" wire:target="processUpload,pdfFile">
                            <span wire:loading.remove wire:target="processUpload,pdfFile">
                                <i class="fas fa-sync-alt mr-1"></i> Conciliar PDF
                            </span>
                            <span wire:loading wire:target="pdfFile">
                                <i class="fas fa-spinner fa-spin mr-1"></i> Subiendo...
                            </span>
                            <span wire:loading wire:target="processUpload">
                                <i class="fas fa-spinner fa-spin mr-1"></i> Procesando...
                            </span>
                        </button>
                    </div>
                </div>
            </form>
        </div>
    </div>

    {{-- Resultado del Lote Activo --}}
    @if ($activeBatch)
        @php
            $cur = $activeBatch->currency_code ?: 'VED';
            $parserBadge = match ($activeBatch->parser_used) {
                'bdv' => 'BDV Nativo',
                'mercantil' => 'Mercantil Nativo',
                'capital_one' => 'Capital One Nativo',
                'binance' => 'Binance Nativo',
                'gemini_ai' => 'Gemini IA',
                default => strtoupper((string) $activeBatch->parser_used),
            };
        @endphp

        {{-- Cabecera del lote --}}
        <div class="d-flex flex-wrap justify-content-between align-items-center mb-2">
            <div>
                <span class="badge badge-dark px-2 py-1 mr-1">Lote #{{ $activeBatch->id }}</span>
                <strong class="text-dark">{{ $activeBatch->account_label }}</strong>
                <span class="badge badge-info ml-1">{{ $parserBadge }}</span>
                <span class="text-muted small ml-2">
                    <i class="far fa-calendar-alt mr-1"></i>
                    {{ optional($activeBatch->period_start)->format('d/m/Y') }} — {{ optional($activeBatch->period_end)->format('d/m/Y') }}
                    · <i class="far fa-file-pdf mr-1"></i>{{ $activeBatch->file_name }}
                </span>
            </div>
            <div class="mt-2 mt-md-0">
                @if ($activeBatch->suggested_count > 0)
                    <button type="button" wire:click="confirmAllSuggestions" wire:confirm="¿Confirmar las {{ $activeBatch->suggested_count }} coincidencias sugeridas? Las referencias SIN-REF en el POS se completarán automáticamente." class="btn btn-success btn-sm mr-1">
                        <i class="fas fa-check-double mr-1"></i> Confirmar {{ $activeBatch->suggested_count }} Sugeridos
                    </button>
                @endif
                <button type="button" wire:click="deleteBatch({{ $activeBatch->id }})" wire:confirm="¿Eliminar este lote de conciliación?" class="btn btn-outline-danger btn-sm">
                    <i class="fas fa-trash-alt"></i>
                </button>
            </div>
        </div>

        {{-- 4 Tarjetas KPI --}}
        <div class="row mb-3">
            <div class="col-md-3 col-sm-6 mb-2">
                <div class="card border-left-primary shadow-sm h-100 py-2">
                    <div class="card-body py-2 px-3">
                        <div class="text-xs font-weight-bold text-primary text-uppercase mb-1">Total Ingresos PDF</div>
                        <div class="h5 mb-0 font-weight-bold text-dark">
                            {{ number_format((float) $activeBatch->total_pdf_credits, 2, ',', '.') }} <small class="text-muted">{{ $cur }}</small>
                        </div>
                        <small class="text-muted">{{ $activeBatch->credits_count }} abonos activos</small>
                    </div>
                </div>
            </div>

            <div class="col-md-3 col-sm-6 mb-2">
                <div class="card border-left-success shadow-sm h-100 py-2">
                    <div class="card-body py-2 px-3">
                        <div class="text-xs font-weight-bold text-success text-uppercase mb-1">🟢 Total Conciliado</div>
                        <div class="h5 mb-0 font-weight-bold text-success">
                            {{ number_format((float) $activeBatch->total_reconciled, 2, ',', '.') }} <small>{{ $cur }}</small>
                        </div>
                        <small class="text-muted">{{ $activeBatch->reconciled_count }} pagos verificados en POS</small>
                    </div>
                </div>
            </div>

            <div class="col-md-3 col-sm-6 mb-2">
                <div class="card border-left-warning shadow-sm h-100 py-2">
                    <div class="card-body py-2 px-3">
                        <div class="text-xs font-weight-bold text-warning text-uppercase mb-1">🟡 Pendiente en POS</div>
                        <div class="h5 mb-0 font-weight-bold text-warning">
                            {{ number_format((float) $activeBatch->total_pending_pos, 2, ',', '.') }} <small>{{ $cur }}</small>
                        </div>
                        <small class="text-muted">{{ $activeBatch->suggested_count }} sugeridos · {{ $activeBatch->unmatched_count }} sin registrar</small>
                    </div>
                </div>
            </div>

            <div class="col-md-3 col-sm-6 mb-2">
                <div class="card border-left-danger shadow-sm h-100 py-2">
                    <div class="card-body py-2 px-3">
                        <div class="text-xs font-weight-bold text-danger text-uppercase mb-1">🔴 En POS pero NO en PDF</div>
                        <div class="h5 mb-0 font-weight-bold text-danger">
                            {{ number_format((float) $unmatchedPosTotal, 2, ',', '.') }} <small>{{ $cur }}</small>
                        </div>
                        <small class="text-muted">{{ $unmatchedPos->count() }} registros del período sin respaldo PDF</small>
                    </div>
                </div>
            </div>
        </div>

        {{-- Tabla principal con Pestañas --}}
        <div class="card shadow-sm border-0 mb-4">
            <div class="card-header bg-white border-bottom d-flex flex-wrap justify-content-between align-items-center py-2">
                <ul class="nav nav-pills nav-sm">
                    <li class="nav-item">
                        <a href="#" wire:click.prevent="setTab('all')" class="nav-link py-1 px-2 {{ $activeTab === 'all' ? 'active' : '' }}">
                            Todos ({{ $activeBatch->credits_count }})
                        </a>
                    </li>
                    <li class="nav-item">
                        <a href="#" wire:click.prevent="setTab('reconciled')" class="nav-link py-1 px-2 {{ $activeTab === 'reconciled' ? 'active bg-success text-white' : 'text-success' }}">
                            🟢 Conciliados ({{ $activeBatch->reconciled_count }})
                        </a>
                    </li>
                    <li class="nav-item">
                        <a href="#" wire:click.prevent="setTab('pending')" class="nav-link py-1 px-2 {{ $activeTab === 'pending' ? 'active bg-warning text-dark' : 'text-warning' }}">
                            🟡 Sugeridos / Por Registrar ({{ $activeBatch->suggested_count + $activeBatch->unmatched_count }})
                        </a>
                    </li>
                    <li class="nav-item">
                        <a href="#" wire:click.prevent="setTab('unmatched_pos')" class="nav-link py-1 px-2 {{ $activeTab === 'unmatched_pos' ? 'active bg-danger text-white' : 'text-danger' }}">
                            🔴 En POS sin PDF ({{ $unmatchedPos->count() }})
                        </a>
                    </li>
                    @if ($ignoredCount > 0)
                        <li class="nav-item">
                            <a href="#" wire:click.prevent="setTab('ignored')" class="nav-link py-1 px-2 {{ $activeTab === 'ignored' ? 'active bg-secondary text-white' : 'text-muted' }}">
                                Ignorados ({{ $ignoredCount }})
                            </a>
                        </li>
                    @endif
                </ul>

                @if ($activeTab !== 'unmatched_pos')
                    <div class="mt-2 mt-md-0" style="min-width: 240px;">
                        <input type="text" wire:model.live.debounce.350ms="search" class="form-control form-control-sm" placeholder="Buscar ref, cliente, monto...">
                    </div>
                @endif
            </div>

            <div class="card-body p-0">
                @if ($activeTab === 'unmatched_pos')
                    {{-- TAB: Auditoría Inversa (En POS pero NO en PDF) --}}
                    <div class="table-responsive">
                        <table class="table table-sm table-hover mb-0">
                            <thead class="thead-light">
                                <tr>
                                    <th>Fecha POS</th>
                                    <th>Referencia</th>
                                    <th>Cliente / Remitente</th>
                                    <th>Factura / Nota</th>
                                    <th class="text-right">Monto ({{ $cur }})</th>
                                    <th>Estado POS</th>
                                    @if ($activeBatch->account_type === 'bank')
                                        <th style="min-width: 240px;">¿Banco Equivocado? Mover a:</th>
                                    @endif
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($unmatchedPos as $pos)
                                    <tr>
                                        <td class="text-nowrap align-middle">{{ \Carbon\Carbon::parse($pos['date'])->format('d/m/Y') }}</td>
                                        <td class="align-middle">
                                            <code>{{ $pos['reference'] ?: 'SIN REF' }}</code>
                                        </td>
                                        <td class="align-middle">
                                            <strong>{{ $pos['customer_name'] ?: ($pos['sender_name'] ?: 'Sin cliente asignado') }}</strong>
                                            @if ($pos['sender_name'] && $pos['customer_name'] && strcasecmp($pos['sender_name'], $pos['customer_name']) !== 0)
                                                <div class="small text-muted">Remitente: {{ $pos['sender_name'] }}</div>
                                            @endif
                                        </td>
                                        <td class="small align-middle">
                                            {{ $pos['sale_ref'] ?: '—' }}
                                            @if ($pos['note'])
                                                <div class="text-muted">{{ \Illuminate\Support\Str::limit($pos['note'], 60) }}</div>
                                            @endif
                                        </td>
                                        <td class="text-right font-weight-bold text-danger text-nowrap align-middle">
                                            {{ number_format((float) $pos['amount'], 2, ',', '.') }}
                                        </td>
                                        <td class="align-middle">
                                            <span class="badge badge-danger">{{ strtoupper($pos['status'] ?: 'REGISTRADO') }}</span>
                                        </td>
                                        @if ($activeBatch->account_type === 'bank')
                                            <td class="align-middle">
                                                <div class="input-group input-group-sm">
                                                    <select wire:model="reassignBankTargets.{{ $pos['id'] }}" class="form-control form-control-sm">
                                                        <option value="">-- Elegir banco correcto --</option>
                                                        @foreach ($banks as $targetBank)
                                                            @if ((int) $targetBank->id !== (int) $activeBatch->bank_id)
                                                                <option value="{{ $targetBank->id }}">
                                                                    {{ $targetBank->name }}
                                                                    @if ($targetBank->account_number)
                                                                        (***{{ substr($targetBank->account_number, -4) }})
                                                                    @endif
                                                                </option>
                                                            @endif
                                                        @endforeach
                                                    </select>
                                                    <div class="input-group-append">
                                                        <button type="button" wire:click="reassignBankRecord({{ $pos['id'] }})" wire:confirm="¿Mover este pago al banco seleccionado? Se recalculará el saldo de ambos bancos." class="btn btn-outline-warning btn-sm" title="Mover al banco correcto">
                                                            <i class="fas fa-exchange-alt"></i>
                                                        </button>
                                                    </div>
                                                </div>
                                            </td>
                                        @endif
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="{{ $activeBatch->account_type === 'bank' ? 7 : 6 }}" class="text-center py-4 text-success">
                                            <i class="fas fa-check-circle fa-lg mr-1"></i>
                                            ¡Excelente! Todos los pagos registrados en el POS durante este período aparecen respaldados en el PDF bancario.
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                @else
                    {{-- TAB: Movimientos del PDF --}}
                    <div class="table-responsive">
                        <table class="table table-sm table-hover mb-0">
                            <thead class="thead-light">
                                <tr>
                                    <th>Fecha</th>
                                    <th>Referencia</th>
                                    <th>Descripción / Remitente (PDF)</th>
                                    <th class="text-right">Monto ({{ $cur }})</th>
                                    <th>Estado</th>
                                    <th>Coincidencia en POS</th>
                                    <th class="text-right">Acciones</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($items as $item)
                                    <tr class="{{ $item->status === 'suggested' ? 'table-warning' : ($item->status === 'unmatched' ? 'bg-white' : '') }}">
                                        <td class="text-nowrap align-middle">{{ optional($item->transaction_date)->format('d/m/Y') }}</td>
                                        <td class="align-middle text-nowrap">
                                            <code>{{ $item->reference ?: '—' }}</code>
                                        </td>
                                        <td class="align-middle" style="max-width: 280px;">
                                            @if ($item->sender_name)
                                                <div class="font-weight-bold text-dark">{{ $item->sender_name }}</div>
                                            @endif
                                            <div class="small text-muted text-truncate" title="{{ $item->description }}">
                                                {{ $item->description ?: '—' }}
                                            </div>
                                        </td>
                                        <td class="text-right font-weight-bold text-nowrap align-middle">
                                            {{ number_format((float) $item->amount, 2, ',', '.') }}
                                        </td>
                                        <td class="align-middle text-nowrap">
                                            @if ($item->status === 'reconciled')
                                                <span class="badge badge-success">🟢 Conciliado</span>
                                            @elseif ($item->status === 'suggested')
                                                @if (str_starts_with((string) $item->matched_summary, '⚠️'))
                                                    <span class="badge badge-warning text-dark">🟡 Dif. Monto</span>
                                                @else
                                                    <span class="badge badge-warning text-dark">🟡 Sugerido</span>
                                                @endif
                                            @elseif ($item->status === 'ignored')
                                                <span class="badge badge-secondary">Ignorado</span>
                                            @else
                                                <span class="badge badge-danger">Sin registrar</span>
                                            @endif
                                        </td>
                                        <td class="align-middle small" style="max-width: 260px;">
                                            @if ($item->matched_summary)
                                                <span class="{{ $item->status === 'reconciled' ? 'text-success font-weight-bold' : 'text-dark' }}">
                                                    {{ $item->matched_summary }}
                                                </span>
                                            @else
                                                <span class="text-muted">No encontrado en POS</span>
                                            @endif
                                        </td>
                                        <td class="text-right text-nowrap align-middle">
                                            @if ($item->status === 'suggested')
                                                <button type="button" wire:click="confirmSuggestion({{ $item->id }})" class="btn btn-success btn-xs" title="Confirmar coincidencia">
                                                    <i class="fas fa-check"></i> Confirmar
                                                </button>
                                                <button type="button" wire:click="openManualModal({{ $item->id }})" class="btn btn-outline-primary btn-xs" title="Buscar otro pago en POS">
                                                    <i class="fas fa-link"></i>
                                                </button>
                                                <button type="button" wire:click="unmatchItem({{ $item->id }})" class="btn btn-outline-secondary btn-xs" title="Descartar sugerencia">
                                                    <i class="fas fa-times"></i>
                                                </button>
                                            @elseif ($item->status === 'unmatched')
                                                <button type="button" wire:click="openManualModal({{ $item->id }})" class="btn btn-outline-primary btn-xs" title="Vincular con un pago del POS">
                                                    <i class="fas fa-link"></i> Vincular
                                                </button>
                                                <button type="button" wire:click="ignoreItem({{ $item->id }})" class="btn btn-outline-secondary btn-xs" title="Ignorar (no es pago de cliente)">
                                                    <i class="fas fa-eye-slash"></i>
                                                </button>
                                            @elseif ($item->status === 'reconciled')
                                                <button type="button" wire:click="unmatchItem({{ $item->id }})" wire:confirm="¿Desvincular este movimiento?" class="btn btn-outline-secondary btn-xs" title="Desvincular">
                                                    <i class="fas fa-unlink"></i>
                                                </button>
                                            @elseif ($item->status === 'ignored')
                                                <button type="button" wire:click="restoreItem({{ $item->id }})" class="btn btn-outline-info btn-xs" title="Restaurar">
                                                    <i class="fas fa-undo"></i> Restaurar
                                                </button>
                                            @endif
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="7" class="text-center py-4 text-muted">
                                            No hay movimientos en esta pestaña con el filtro actual.
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>

                    @if ($items && $items->hasPages())
                        <div class="px-3 py-2 border-top">
                            {{ $items->links() }}
                        </div>
                    @endif
                @endif
            </div>
        </div>
    @else
        <div class="card shadow-sm border-0 mb-4">
            <div class="card-body text-center py-5 text-muted">
                <i class="fas fa-file-invoice-dollar fa-3x mb-3 text-info"></i>
                <h5>Aún no has cargado ninguna conciliación bancaria</h5>
                <p class="mb-0">Selecciona una cuenta arriba, sube el PDF de movimientos del banco y haz clic en <strong>Conciliar PDF</strong>.</p>
            </div>
        </div>
    @endif

    {{-- Historial de Lotes Recientes --}}
    @if ($recentBatches->isNotEmpty())
        <div class="card shadow-sm border-0">
            <div class="card-header bg-white border-bottom py-2">
                <h6 class="mb-0 font-weight-bold text-secondary">
                    <i class="fas fa-history mr-1"></i> Historial de Conciliaciones Recientes
                </h6>
            </div>
            <div class="table-responsive">
                <table class="table table-sm table-hover mb-0">
                    <thead class="thead-light">
                        <tr>
                            <th>#</th>
                            <th>Cuenta</th>
                            <th>Período PDF</th>
                            <th>Archivo</th>
                            <th>Motor</th>
                            <th class="text-right">Total PDF</th>
                            <th class="text-right">Conciliado</th>
                            <th class="text-right">Pendiente</th>
                            <th>Fecha Carga</th>
                            <th class="text-right">Acción</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($recentBatches as $b)
                            <tr class="{{ $activeBatchId === $b->id ? 'table-info' : '' }}">
                                <td class="align-middle">{{ $b->id }}</td>
                                <td class="align-middle font-weight-bold">{{ $b->account_label }}</td>
                                <td class="align-middle text-nowrap small">
                                    {{ optional($b->period_start)->format('d/m/Y') }} - {{ optional($b->period_end)->format('d/m/Y') }}
                                </td>
                                <td class="align-middle small text-truncate" style="max-width: 180px;" title="{{ $b->file_name }}">{{ $b->file_name }}</td>
                                <td class="align-middle"><span class="badge badge-light border">{{ $b->parser_used }}</span></td>
                                <td class="align-middle text-right text-nowrap">{{ number_format((float) $b->total_pdf_credits, 2, ',', '.') }} {{ $b->currency_code }}</td>
                                <td class="align-middle text-right text-success font-weight-bold text-nowrap">{{ number_format((float) $b->total_reconciled, 2, ',', '.') }}</td>
                                <td class="align-middle text-right text-warning font-weight-bold text-nowrap">{{ number_format((float) $b->total_pending_pos, 2, ',', '.') }}</td>
                                <td class="align-middle small text-muted text-nowrap">{{ $b->created_at->format('d/m/Y H:i') }}</td>
                                <td class="align-middle text-right text-nowrap">
                                    <button type="button" wire:click="selectBatch({{ $b->id }})" class="btn btn-outline-primary btn-xs">
                                        <i class="fas fa-eye"></i> Ver
                                    </button>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    {{-- Modal de Vinculación Manual --}}
    @if ($showManualModal && $manualItem)
        <div class="modal fade show d-block" tabindex="-1" style="background: rgba(0,0,0,0.5);">
            <div class="modal-dialog modal-lg modal-dialog-scrollable">
                <div class="modal-content">
                    <div class="modal-header bg-primary text-white py-2">
                        <h6 class="modal-title font-weight-bold">
                            <i class="fas fa-link mr-1"></i> Vincular Movimiento PDF con Pago en POS
                        </h6>
                        <button type="button" class="close text-white" wire:click="closeManualModal"><span>&times;</span></button>
                    </div>
                    <div class="modal-body">
                        <div class="alert alert-light border mb-3 py-2 small">
                            <strong>Movimiento PDF:</strong>
                            {{ optional($manualItem->transaction_date)->format('d/m/Y') }} ·
                            Ref: <code>{{ $manualItem->reference ?: '—' }}</code> ·
                            Monto: <strong>{{ number_format((float) $manualItem->amount, 2, ',', '.') }} {{ $manualItem->batch->currency_code }}</strong>
                            @if ($manualItem->sender_name)
                                · Remitente: <strong>{{ $manualItem->sender_name }}</strong>
                            @endif
                        </div>

                        <div class="mb-2">
                            <input type="text" wire:model.live.debounce.300ms="manualSearch" class="form-control form-control-sm" placeholder="Buscar pago en POS por referencia, cliente o monto...">
                        </div>

                        @php
                            $selectedSum = 0.0;
                            foreach ($manualCandidates as $c) {
                                if (in_array((string) $c['id'], array_map('strval', $manualSelectedIds), true)) {
                                    $selectedSum += (float) $c['amount'];
                                }
                            }
                            $modalRecordType = $manualCandidates->first()['record_type'] ?? ($manualItem->batch->account_type === 'bank' ? 'bank_record' : ($manualItem->batch->account_type === 'zelle' ? 'zelle_record' : 'usdt_record'));
                        @endphp

                        @if (count($manualSelectedIds) > 0)
                            <div class="alert {{ abs($selectedSum - (float) $manualItem->amount) <= 0.025 ? 'alert-success' : 'alert-warning' }} py-2 px-3 mb-2 d-flex justify-content-between align-items-center small">
                                <div>
                                    <strong>{{ count($manualSelectedIds) }} pago(s) marcados</strong> ·
                                    Suma: <strong>{{ number_format($selectedSum, 2, ',', '.') }}</strong> vs. PDF: <strong>{{ number_format((float) $manualItem->amount, 2, ',', '.') }}</strong>
                                </div>
                                <button type="button" wire:click="linkSelectedManualRecords('{{ $modalRecordType }}')" class="btn btn-success btn-xs font-weight-bold">
                                    <i class="fas fa-check-double mr-1"></i> Vincular {{ count($manualSelectedIds) }} Seleccionados
                                </button>
                            </div>
                        @endif

                        <div class="table-responsive" style="max-height: 320px;">
                            <table class="table table-sm table-hover mb-0">
                                <thead class="thead-light">
                                    <tr>
                                        <th style="width: 30px;" title="Marca varios si fue un pago dividido en múltiples facturas">✓</th>
                                        <th>Fecha</th>
                                        <th>Referencia</th>
                                        <th>Detalle POS</th>
                                        <th class="text-right">Monto</th>
                                        <th class="text-right">Vincular</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @forelse ($manualCandidates as $cand)
                                        <tr>
                                            <td class="align-middle">
                                                <input type="checkbox" wire:model.live="manualSelectedIds" value="{{ $cand['id'] }}">
                                            </td>
                                            <td class="text-nowrap align-middle">{{ \Carbon\Carbon::parse($cand['date'])->format('d/m/Y') }}</td>
                                            <td class="align-middle"><code>{{ $cand['reference'] ?: 'SIN REF' }}</code></td>
                                            <td class="small align-middle">{{ $cand['summary'] }}</td>
                                            <td class="text-right font-weight-bold text-nowrap align-middle">
                                                {{ number_format((float) $cand['amount'], 2, ',', '.') }}
                                            </td>
                                            <td class="text-right align-middle">
                                                <button type="button" wire:click="linkManualRecord('{{ $cand['record_type'] }}', {{ $cand['id'] }})" class="btn btn-success btn-xs">
                                                    <i class="fas fa-check"></i> Elegir
                                                </button>
                                            </td>
                                        </tr>
                                    @empty
                                        <tr>
                                            <td colspan="6" class="text-center py-3 text-muted">
                                                No se encontraron pagos disponibles sin conciliar para esta cuenta.
                                            </td>
                                        </tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                    </div>
                    <div class="modal-footer py-2">
                        <button type="button" class="btn btn-secondary btn-sm" wire:click="closeManualModal">Cerrar</button>
                    </div>
                </div>
            </div>
        </div>
    @endif
</div>
