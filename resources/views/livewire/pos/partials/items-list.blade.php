<div class="card">
    <div class="card-header">
        <div class="row">
            <div class="col-sm-12 col-md-6">
                <!-- Search Input with AlpineJS List Logic -->
                <div x-data="{
                    selectedIndex: -1,
                    itemCount: 0,
                    
                    init() {
                         Livewire.on('refresh', () => {
                             this.$nextTick(() => {
                                 this.itemCount = this.$refs.resultsList ? this.$refs.resultsList.children.length : 0;
                                 this.selectedIndex = -1;
                             });
                         });

                         Livewire.on('clear-search', () => {
                             this.reset();
                             const el = document.getElementById('inputSearch');
                             if (el) el.value = '';
                         });

                         $watch('itemCount', value => {
                             if(value === 0) this.selectedIndex = -1;
                         });
                    },

                    checkScroll() {
                        this.$nextTick(() => {
                            if (!this.$refs.resultsList) return;
                            const activeItem = this.$refs.resultsList.children[this.selectedIndex];
                            if (activeItem) {
                                activeItem.scrollIntoView({ block: 'nearest' });
                            }
                        });
                    },

                    navigate(direction) {
                        if (this.$refs.resultsList) {
                            this.itemCount = this.$refs.resultsList.children.length;
                        } else {
                            this.itemCount = 0;
                        }

                        if (this.itemCount === 0) return;
                        
                        if (direction === 'down') {
                            this.selectedIndex = this.selectedIndex < this.itemCount - 1 ? this.selectedIndex + 1 : this.selectedIndex;
                        } else {
                            this.selectedIndex = this.selectedIndex > 0 ? this.selectedIndex - 1 : 0;
                        }
                        this.checkScroll();
                    },

                    selectItem() {
                         const searchEl = document.getElementById('inputSearch');
                         const val = searchEl.value.toUpperCase().trim();
                         
                         // Robust Regex matching (Ignores corrupted separators like ', :, spaces)
                         const match = val.match(/^(SALE|ORD)[^0-9]*([0-9]+)$/i);
                         
                         if (match) {
                             const type = match[1].toUpperCase();
                             const id = match[2];
                             const finalCode = type + ':' + id;
                             
                             console.log('Detected Scan via Regex:', finalCode);
                             $wire.set('search3', '', false); 
                             @this.processCloningCode(finalCode);
                             this.selectedIndex = -1;
                             $wire.dispatch('hideResults');
                             searchEl.value = ''; 
                             return;
                         }

                         if (this.selectedIndex >= 0 && this.$refs.resultsList) {
                            const activeItem = this.$refs.resultsList.children[this.selectedIndex];
                            if (activeItem && activeItem.dataset.id) {
                                @this.AddProduct(activeItem.dataset.id);
                                this.reset();
                            }
                         }
                    },

                    reset() {
                        this.selectedIndex = -1;
                        $wire.dispatch('hideResults');
                        // Don't clear search3 here, let Livewire handle it if needed
                        // or clear it manually if you really want to force no search results
                    }
                }" 
                @click.away="reset()" 
                class="relative">
                    <div class="d-flex align-items-center gap-2">
                        <div class="faq-form w-100">
                            <div class="form-control form-control-lg">
                                <input type="text" 
                                    wire:model.live.debounce.500ms="search3" 
                                    class="form-control"
                                    placeholder="[ F1 ] Ingresa nombre o código del producto o ESCANEA QR"
                                    style="text-transform: capitalize" 
                                    autocomplete="off" 
                                    id="inputSearch"
                                    @keydown.escape="reset()"
                                    @keydown.arrow-down.prevent="navigate('down')"
                                    @keydown.arrow-up.prevent="navigate('up')"
                                    @keydown.enter.prevent="selectItem()">
                                <i class="search-icon" data-feather="search"></i>
                            </div>
                        </div>
                        <button type="button" class="btn btn-primary d-md-none ml-2" data-toggle="modal" data-target="#modalScanner">
                            <i class="fas fa-camera"></i>
                        </button>
                    </div>

                    @if (!empty($products))
                        @php
                            // Use displayCurrency if available (for Invoice Currency view), otherwise Primary
                            $targetCurrency = $displayCurrency ?? $currencies->firstWhere('is_primary', true);
                            $targetRate = ($targetCurrency && $targetCurrency->exchange_rate > 0) ? $targetCurrency->exchange_rate : 1;
                            $targetSymbol = $targetCurrency ? $targetCurrency->symbol : '$';
                            
                            // Conversion Factor from Base (USD) to Target
                            // Product Price is in USD.
                            // If Target is VED (Rate 50), Price * 50.
                            // If Target is USD (Rate 1), Price * 1.
                            
                            // NOTE: $invoiceExchangeRate in Sales.php roughly tracks the selected currency rate (or primary).
                            // But here we might be in a separate scope. 
                            // Fortunately, $displayCurrency is passed from the component.
                        @endphp
                        <div x-init="itemCount = {{ count($products) }}"></div>

                        <ul x-ref="resultsList" 
                            class="mt-0 bg-white border-0 list-group position-absolute w-100 shadow-sm"
                            style="z-index: 1000; max-height: 300px; overflow-y: auto;">
                            @foreach ($products as $index => $product)
                                @php
                                    $priceInTarget = $product->price * $targetRate;
                                    $localStock = $product->productWarehouses->where('warehouse_id', $this->warehouse_id)->sum('stock_qty');
                                    $stockStatusClass = $localStock <= 0 ? 'danger' : ($localStock <= $product->low_stock ? 'warning' : 'success');
                                @endphp
                                <li class="p-1 list-group-item list-group-item-action d-flex justify-content-between align-items-center"
                                    data-id="{{ $product->id }}"
                                    :class="{ 'bg-light': selectedIndex === {{ $index }} }"
                                    @if($canManageAdjustments || $customer)
                                        @click="@this.AddProduct({{ $product->id }}); reset()"
                                        style="cursor: pointer; border-bottom: 1px solid #f0f0f0;"
                                    @else
                                        style="cursor: not-allowed; border-bottom: 1px solid #f0f0f0; opacity: 0.8;"
                                    @endif
                                    @mouseenter="selectedIndex = {{ $index }}">
                                    <div class="w-100">
                                        <div class="d-flex justify-content-between align-items-center">
                                            <div class="d-flex align-items-center w-100">
                                                <img src="{{ asset($product->photo) }}" alt="img" class="rounded mr-2" onerror="this.src='{{ asset('noimage.jpg') }}'; this.onerror=null;" style="width: 40px; height: 40px; object-fit: cover;">
                                                <div class="d-flex flex-column flex-grow-1">
                                                    <div class="d-flex justify-content-between align-items-center">
                                                        <div>
                                                            <h6 class="mb-0 font-weight-bold text-{{ $stockStatusClass }}" style="font-size: 1rem;">
                                                                <small class="text-muted">{{ $product->sku }}</small> - {{ Str::limit($product->name, 40) }}
                                                            </h6>
                                                            @php
                                                                $cleanDescList = trim(preg_replace('/\s+/', ' ', strip_tags((string) ($product->description ?? ''))));
                                                            @endphp
                                                            @if($cleanDescList !== '')
                                                                <small class="text-info d-block" title="{{ $cleanDescList }}" style="font-size: 0.75rem; line-height: 1.2;">
                                                                    <i class="fas fa-info-circle mr-1"></i>{{ Str::limit($cleanDescList, 110) }}
                                                                </small>
                                                            @endif
                                                        </div>
                                                        <span class="badge badge-light text-dark border" style="font-size: 0.85rem;">
                                                            @if($canManageAdjustments || $customer)
                                                                @if($canManageAdjustments)
                                                                    {{ $targetSymbol }}{{ formatMoney($priceInTarget) }} 
                                                                    
                                                                    @php
                                                                        $bcvPriceList = 0;
                                                                        $bsCurrencyList = $currencies->first(function($curr) {
                                                                            return in_array($curr->code, ['VES', 'VED']) || Str::contains($curr->symbol, 'Bs');
                                                                        });

                                                                        if($bsCurrencyList && isset($config->bcv_rate) && $config->bcv_rate > 0) {
                                                                            $priceInBsList = $product->price * $bsCurrencyList->exchange_rate;
                                                                            $bcvPriceList = $priceInBsList / $config->bcv_rate;
                                                                        }
                                                                    @endphp

                                                                    @if($canShowExchangeRate)
                                                                    @if($bcvPriceList > 0)
                                                                        <span class="d-block text-danger font-weight-bold" style="font-size: 0.75rem;">
                                                                            ${{ formatMoney($bcvPriceList) }} USD/BCV
                                                                        </span>
                                                                    @endif 
                                                                    @endif 
                                                                    
                                                                    @if(isset($currencies) && $currencies->count() > 1 && $targetCurrency)
                                                                        <div class="text-muted mt-1 d-flex flex-wrap" style="font-size: 0.75rem; gap: 8px;">
                                                                            @foreach($currencies as $currency)
                                                                                @if($currency->id !== $targetCurrency->id)
                                                                                    @php
                                                                                        $refPrice = $product->price * $currency->exchange_rate;
                                                                                    @endphp
                                                                                    <span>{{ $currency->symbol }}{{ formatMoney($refPrice) }} <span style="font-size: 0.65rem;">{{ $currency->code }}</span></span>
                                                                                @endif
                                                                            @endforeach
                                                                        </div>
                                                                    @endif 
                                                                @else
                                                                    {{-- Vendedor Foráneo: Mostrar precio calculado --}}
                                                                    @php
                                                                         $activeComm = $customerConfig ? floatval($customerConfig->commission_percent) : 0;
                                                                         $activeFreight = $customerConfig ? floatval($customerConfig->freight_percent) : 0;
                                                                         $activeDiff = $customerConfig ? floatval($customerConfig->exchange_diff_percent) : 0;
                                                                         $activeMarkup = $customerConfig ? floatval($customerConfig->base_markup_percent) : 0;
                                                                         
                                                                         $intermediate = $priceInTarget * (1 + ($activeComm + $activeFreight + $activeMarkup) / 100);
                                                                         $finalPrice = $intermediate * (1 + $activeDiff / 100);
                                                                    @endphp
                                                                    {{ $targetSymbol }}{{ formatMoney($finalPrice) }}

                                                                    @php
                                                                        $bcvPriceList = 0;
                                                                        $bsCurrencyList = $currencies->first(function($curr) {
                                                                            return in_array($curr->code, ['VES', 'VED']) || Str::contains($curr->symbol, 'Bs');
                                                                        });

                                                                        if($bsCurrencyList && isset($config->bcv_rate) && $config->bcv_rate > 0) {
                                                                            // Calculate Price in Bs from Final Price
                                                                            $priceInBsList = 0;
                                                                            if($targetRate > 0) {
                                                                                $priceInBsList = ($finalPrice / $targetRate) * $bsCurrencyList->exchange_rate;
                                                                            }
                                                                            $bcvPriceList = $priceInBsList / $config->bcv_rate;
                                                                        }
                                                                    @endphp

                                                                    @if($canShowExchangeRate)
                                                                    @if($bcvPriceList > 0)
                                                                        <span class="d-block text-danger font-weight-bold" style="font-size: 0.75rem;">
                                                                            ${{ formatMoney($bcvPriceList) }} USD/BCV
                                                                        </span>
                                                                    @endif
                                                                    @endif
                                                                    
                                                                    @if(isset($currencies) && $currencies->count() > 1 && $targetCurrency)
                                                                        <div class="text-muted mt-1 d-flex flex-wrap" style="font-size: 0.75rem; gap: 8px;">
                                                                            @foreach($currencies as $currency)
                                                                                @if($currency->id !== $targetCurrency->id)
                                                                                    @php
                                                                                        // Derived from finalPrice
                                                                                        $refPrice = 0;
                                                                                        if($targetRate > 0) {
                                                                                            $refPrice = ($finalPrice / $targetRate) * $currency->exchange_rate;
                                                                                        }
                                                                                    @endphp
                                                                                    <span>{{ $currency->symbol }}{{ formatMoney($refPrice) }} <span style="font-size: 0.65rem;">{{ $currency->code }}</span></span>
                                                                                @endif
                                                                            @endforeach
                                                                        </div>
                                                                    @endif
                                                                @endif
                                                                <span class="text-muted ml-1">| Stock: {{ $localStock }}</span>
                                                            @else
                                                                <span class="text-warning"><i class="fas fa-exclamation-circle"></i> Seleccione Cliente</span>
                                                            @endif
                                                        </span>
                                                    </div>
                                                    
                                                    @if($product->productWarehouses->count() > 0)
                                                        @module('module_multi_warehouse')
                                                        @if($canSwitchWarehouse)
                                                            @if($canManageAdjustments || $customer)
                                                                <div class="d-flex flex-wrap mt-1 align-items-center">
                                                                    @foreach($product->productWarehouses as $pw)
                                                                        @if($pw->stock_qty > 0)
                                                                            <button type="button" class="btn btn-xs btn-outline-secondary mr-1 p-0 px-1" style="font-size: 0.75rem;"
                                                                                wire:click.stop="AddProduct({{ $product->id }}, 1, {{ $pw->warehouse_id }})">
                                                                                {{ $pw->warehouse->name }}: {{ $pw->stock_qty }}
                                                                            </button>
                                                                        @endif
                                                                    @endforeach
                                                                </div>
                                                            @endif
                                                        @endif
                                                        @endmodule
                                                    @endif
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            </div>
            
            <div class="col-sm-12 col-md-6 d-flex justify-content-end">
                <div class="btn-group btn-group-pill " role="group" aria-label="Basic example">
                    <livewire:partial-payment key="partial-payment-component" />
                    <button onclick="processOrder()" type="button" class="btn btn-outline-light-2x txt-dark"><i class="icofont icofont-listine-dots text-primary me-1"></i> Ordenes</button>
                    <button @if ($totalCart > 0) onclick="cancelSale()" @endif type="button" class="btn btn-outline-light-2x txt-dark"><i class="icofont icofont-ui-delete text-danger me-1"></i> Cancelar</button>
                    @module('module_credits')
                    <button onclick="initPartialPay()" type="button" class="btn btn-outline-light-2x txt-dark"><i class="icofont icofont-money-bag text-success me-1"></i> Abonos</button>
                    @endmodule
                    <button wire:click.prevent="printLast" type="button" class="btn btn-outline-light-2x txt-dark" title="Imprimir Ticket Térmico 80mm"><i class="icofont icofont-ticket text-info me-1"></i> Ticket</button>
                    <button wire:click.prevent="printLastPdf" type="button" class="btn btn-outline-light-2x txt-dark" title="Imprimir Factura Carta PDF"><i class="icofont icofont-file-pdf text-danger me-1"></i> Factura</button>
                    @if($enableFormaLibre)
                    <button wire:click.prevent="printLastFormaLibre" type="button" class="btn btn-outline-light-2x txt-dark" title="Imprimir en Hoja Membretada Forma Libre"><i class="icofont icofont-print text-warning me-1"></i> Forma Libre</button>
                    @endif
                </div>
            </div>
        </div>
    </div>
    
    <div class="card-body">
        <div class="row">
            <div class="order-history table-responsive wishlist">
                <table class="table table-bordered table-sm table-striped align-middle table-mobile-cards">
                    <thead>
                        <tr>
                            <th class="p-1" width="100">Código</th>
                            <th class="p-1">Descripción</th>
                            <th class="p-1" width="130">Precio Vta</th>
                            <th class="p-1" width="140">Cantidad</th>
                            <th class="p-1" width="100">Importe</th>
                            <th class="p-1" width="60">Acciones</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($cart as $item)
                            @php
                                $primaryCurrency = $currencies->firstWhere('is_primary', true);
                                $primaryRate = ($primaryCurrency && $primaryCurrency->exchange_rate > 0) ? $primaryCurrency->exchange_rate : 1;
                                $primarySymbol = $primaryCurrency ? $primaryCurrency->symbol : '$';
                            @endphp
                            <tr wire:key="cart-item-{{ $item['id'] }}">
                                <td><span class="badge badge-light text-dark">{{ $item['sku'] }}</span></td>
                                <td>
                                    <div class="product-name txt-info font-weight-bold" style="font-size: 0.9rem;">{{ strtoupper($item['name']) }}</div>
                                </td>
                                <td>
                                    @if (count($item['pricelist']) <= 1)
                                        <div class="mb-0">
                                            <div class="input-group input-group-sm">
                                                <input class="form-control form-control-sm"
                                                    wire:keydown.enter.prevent="setCustomPrice('{{ $item['id'] }}', $event.target.value )"
                                                    type="text" oninput="justNumber(this)" 
                                                    value="{{ number_format($item['sale_price'], $decimalPlaces, '.', '') }}"
                                                    @if(!$canManageAdjustments) readonly @endif>
                                                
                                                @if($canManageAdjustments)
                                                <div class="input-group-append">
                                                    <button class="btn btn-warning btn-sm dropdown-toggle" type="button" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false">
                                                        <i class="fa fa-info"></i>
                                                    </button>
                                                    <div class="dropdown-menu dropdown-menu-right" style="min-width: 250px; z-index: 10000;">
                                                        <a class="dropdown-item" href="javascript:void(0)">
                                                            <div class="d-flex flex-column">
                                                                <span class="font-weight-bold">{{ $primarySymbol }}{{ number_format($item['sale_price'], $decimalPlaces) }}</span>
                                                                @if(isset($currencies) && $currencies->count() > 1)
                                                                    <div class="text-muted small">
                                                                        @foreach($currencies as $currency)
                                                                            @if(!$currency->is_primary)
                                                                                @php $convertedPrice = ($item['sale_price'] / $primaryRate) * $currency->exchange_rate; @endphp
                                                                                <div>{{ $currency->symbol }}{{ formatMoney($convertedPrice) }} {{ $currency->code }}</div>
                                                                            @endif
                                                                        @endforeach
                                                                    </div>
                                                                @endif
                                                            </div>
                                                        </a>
                                                    </div>
                                                </div>
                                                @endcan
                                            </div>
                                        </div>
                                    @else
                                        <div class="mb-0">
                                            <div class="input-group input-group-sm">
                                                <input class="form-control form-control-sm" id="inputPrice{{ $item['id'] }}"
                                                    wire:keydown.enter.prevent="setCustomPrice('{{ $item['id'] }}', $event.target.value )"
                                                    oninput="justNumber(this)" type="text"
                                                    placeholder="{{ $item['sale_price'] }}"
                                                    value="{{ number_format($item['sale_price'], $decimalPlaces, '.', '') }}"
                                                    @if(!$canManageAdjustments) readonly @endif>
                                                
                                                @if($canManageAdjustments)
                                                <div class="input-group-append">
                                                    <button class="btn btn-warning btn-sm dropdown-toggle" type="button" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false">
                                                        <i class="fa fa-list"></i>
                                                    </button>
                                                    <div class="dropdown-menu dropdown-menu-right" style="min-width: 250px; max-height: 300px; overflow-y: auto; z-index: 10000;">
                                                        @foreach ($item['pricelist'] as $price)
                                                            <a class="dropdown-item" href="javascript:void(0)" 
                                                               wire:click.prevent="setCustomPrice('{{ $item['id'] }}', '{{ $price['price'] }}')">
                                                                <div class="d-flex flex-column">
                                                                    <span class="font-weight-bold">{{ $primarySymbol }}{{ number_format($price['price'], $decimalPlaces) }}</span>
                                                                </div>
                                                            </a>
                                                            @if(!$loop->last) <div class="dropdown-divider"></div> @endif
                                                        @endforeach
                                                    </div>
                                                </div>
                                                @endcan
                                            </div>
                                        </div>
                                    @endif
                                </td>
                                <td>
                                    <div class="input-group input-group-sm" style="width: 120px;">
                                        <div class="input-group-prepend">
                                            <button class="btn btn-dark btn-sm" type="button" onclick="updateQty('{{ $item['id'] }}','decrement')"><i class="fas fa-minus"></i></button>
                                        </div>
                                        <input type="number" wire:blur="updateQty('{{ $item['id'] }}', $event.target.value )"
                                            wire:keydown.enter.prevent="updateQty('{{ $item['id'] }}', $event.target.value )"
                                            class="form-control form-control-sm text-center" value="{{ $item['qty'] }}" id="qty-{{ $item['id'] }}">
                                        <div class="input-group-append">
                                            <button class="btn btn-dark btn-sm" type="button" onclick="updateQty('{{ $item['id'] }}','increment')"><i class="fas fa-plus"></i></button>
                                        </div>
                                    </div>
                                </td>
                                <td>{{ $primarySymbol }}{{ formatMoney($item['total']) }}</td>
                                <td>
                                    <button wire:click.prevent="removeItem('{{ $item['id'] ?? $item['pid'] }}', {{ $loop->index }})" class="btn btn-danger btn-sm" title="Eliminar"><i class="fas fa-trash"></i></button>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="text-center">Agrega productos al carrito</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    
    @include('livewire.pos.partials.items-common-modals')
</div>
