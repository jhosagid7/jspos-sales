@if($customer && !empty($trends))
<div wire:key="buying-trends-card-{{ $customer['id'] ?? 'none' }}-{{ $warehouse_id ?? '0' }}"
     x-data="{ expanded: false }"
     class="card card-outline card-success shadow-sm mt-3 animate__animated animate__fadeIn"
     :class="{ 'collapsed-card': !expanded }"
     style="border-radius: 15px; overflow: hidden;">
    <div class="card-header bg-white border-bottom-0">
        <h3 class="card-title text-success font-weight-bold">
            <i class="fas fa-fire mr-2"></i> Sugerencias para {{ explode(' ', $customer['name'])[0] }}
            <span class="badge badge-success badge-pill ml-1" style="font-size: 0.68rem;">{{ count($trends) }}</span>
        </h3>
        <div class="card-tools">
            <button type="button" class="btn btn-tool text-success" @click="expanded = !expanded" style="transition: transform 0.3s ease;">
                <i class="fas" :class="expanded ? 'fa-minus' : 'fa-plus'"></i>
            </button>
        </div>
    </div>
    <div class="card-body p-2" x-show="expanded" style="max-height: 450px; overflow-y: auto; display: none;">
        <div class="list-group list-group-flush">
            @foreach($trends as $trend)
                @php
                    $tId = is_array($trend) ? ($trend['id'] ?? null) : ($trend->id ?? null);
                    $tName = is_array($trend) ? ($trend['name'] ?? '') : ($trend->name ?? '');
                    $tPhoto = is_array($trend) ? ($trend['photo'] ?? null) : ($trend->photo ?? null);
                    $tStock = (float) (is_array($trend) ? ($trend['stock_qty'] ?? 0) : ($trend->stock_qty ?? 0));
                    $tPrice = (float) (is_array($trend) ? ($trend['price'] ?? 0) : ($trend->price ?? 0));
                    $tCount = (int) (is_array($trend) ? ($trend['purchase_count'] ?? 0) : ($trend->purchase_count ?? 0));
                @endphp
                @if($tId)
                <div class="list-group-item list-group-item-action p-2 border-0 mb-2 trend-item" 
                     style="border-radius: 12px; cursor: pointer; transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1); background: #f8fdf8;"
                     wire:click="addToCartFromTrend({{ $tId }})"
                     wire:loading.attr="disabled"
                     wire:key="trend-{{ $customer['id'] ?? 'none' }}-{{ $tId }}">
                    <div class="d-flex align-items-center">
                        <div class="product-thumb-container mr-3 position-relative" style="width: 55px; height: 55px; flex-shrink: 0;">
                            @if($tPhoto)
                                <img src="{{ asset($tPhoto) }}" class="img-fluid rounded shadow-sm h-100 w-100" style="object-fit: cover;" alt="img" 
                                     onerror="this.src='{{ asset('noimage.jpg') }}'; this.onerror=null;">
                            @else
                                <div class="bg-light d-flex align-items-center justify-content-center rounded shadow-sm h-100 w-100">
                                    <i class="fas fa-image text-muted opacity-50"></i>
                                </div>
                            @endif
                            <div class="trend-rank position-absolute" style="top: -5px; left: -5px;">
                                <span class="badge badge-success badge-pill shadow-sm" style="font-size: 0.6rem;">#{{ $loop->iteration }}</span>
                            </div>
                        </div>
                        <div class="flex-grow-1 overflow-hidden">
                            <div class="font-weight-bold text-dark text-truncate" style="font-size: 0.85rem;" title="{{ $tName }}">
                                {{ $tName }}
                            </div>
                            <div class="d-flex justify-content-between align-items-center mt-1 flex-wrap" style="gap: 4px;">
                                <div class="d-flex align-items-center" style="gap: 4px;">
                                    <span class="badge badge-pill {{ $tStock > 0 ? 'badge-success-soft text-success' : 'badge-danger-soft text-danger' }}" style="font-size: 0.7rem;">
                                        {{ rtrim(rtrim(number_format($tStock, 2, '.', ''), '0'), '.') }} en stock
                                    </span>
                                    @if($tCount > 0)
                                        <span class="badge badge-pill badge-light border text-muted" style="font-size: 0.68rem;" title="Facturas en los últimos 3 meses">
                                            {{ $tCount }}x (3m)
                                        </span>
                                    @endif
                                </div>
                                <div class="text-primary font-weight-bold" style="font-size: 0.9rem;">
                                    {{ $primaryCurrency->symbol ?? '$' }}{{ number_format($tPrice, 2) }}
                                </div>
                            </div>
                        </div>
                        <div class="ml-2 trend-action">
                            <div class="btn btn-xs btn-success rounded-circle shadow-sm p-0 d-flex align-items-center justify-content-center" style="width: 28px; height: 28px;">
                                <i class="fas fa-plus" style="font-size: 0.7rem;"></i>
                            </div>
                        </div>
                    </div>
                </div>
                @endif
            @endforeach
        </div>
    </div>
    <div class="card-footer bg-light p-2 text-center" x-show="expanded" style="display: none;">
        <small class="text-muted"><i class="fas fa-magic mr-1"></i> Tendencia de compra — últimos 3 meses</small>
    </div>
</div>

<style>
    .badge-success-soft {
        background-color: #e8f5e9;
        color: #2e7d32;
        border: 1px solid rgba(46, 125, 50, 0.1);
    }
    .badge-danger-soft {
        background-color: #ffebee;
        color: #c62828;
        border: 1px solid rgba(198, 40, 40, 0.1);
    }
    .trend-item:hover {
        background-color: #ffffff !important;
        transform: translateY(-2px);
        box-shadow: 0 4px 12px rgba(40, 167, 69, 0.15);
        border: 1px solid rgba(40, 167, 69, 0.2) !important;
    }
    .trend-item:hover .trend-action .btn {
        transform: scale(1.1);
        background-color: #218838;
    }
    .trend-item:active {
        transform: scale(0.98);
    }
    /* Custom scrollbar for trends */
    .card-body::-webkit-scrollbar {
        width: 4px;
    }
    .card-body::-webkit-scrollbar-track {
        background: transparent;
    }
    .card-body::-webkit-scrollbar-thumb {
        background: rgba(40, 167, 69, 0.2);
        border-radius: 10px;
    }
</style>
@endif
