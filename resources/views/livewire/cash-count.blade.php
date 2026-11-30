<div>
    <div class="row">
        <div class="col-sm-12">
            <div class="card">
                <div class="card-header bg-primary p-1">
                    <h5 class="txt-light text-center">Corte de Caja</h5>
                </div>

                <div class="card-body">
                    <div class="row">
                        <div class="col-sm-12 col-md-3">
                            <div class="card border-l-primary border-3">

                                <div class="card-body">

                                    <span class="f-14"><b>Usuario</b></span>
                                    <select wire:model="user_id" class="form-select form-control-sm">
                                        <option value="0">Todos los usuarios</option>
                                        @foreach ($users as $user)
                                            <option value="{{ $user->id }}">
                                                {{ $user->name }}
                                            </option>
                                        @endforeach
                                    </select>


                                    <div class="mt-3">
                                        <span class="f-14"><b>Fecha desde</b></span>
                                        <div class="input-group datepicker">
                                            <input class="form-control flatpickr-input active" id="dateFrom"
                                                type="text" autocomplete="off">
                                        </div>
                                    </div>

                                    <div class="mt-2">
                                        <span class="f-14"><b>Hasta</b></span>
                                        <div class="input-group datepicker">
                                            <input class="form-control flatpickr-input active" id="dateTo"
                                                type="text" autocomplete="off">
                                        </div>
                                    </div>

                                    <div class="mt-4 border-top pt-3">
                                        <span class="f-14"><b>Configuración de Impresión</b></span>
                                        
                                        <div class="form-check form-switch mt-2">
                                            <input class="form-check-input" type="checkbox" id="showDetailedReport" wire:model.live="showDetailedReport" style="cursor: pointer;">
                                            <label class="form-check-label f-14 fw-bold" for="showDetailedReport" style="cursor: pointer; user-select: none;">Ver Reporte Detallado</label>
                                        </div>

                                        @if($showDetailedReport)
                                            <div class="form-check form-switch mt-2 ms-2">
                                                <input class="form-check-input" type="checkbox" id="includeCash" wire:model.live="includeCash" style="cursor: pointer;">
                                                <label class="form-check-label f-12" for="includeCash" style="cursor: pointer; user-select: none;">Mostrar Efectivo (CASH)</label>
                                            </div>

                                            <div class="form-check form-switch mt-2 ms-2">
                                                <input class="form-check-input" type="checkbox" id="unifySalesAndCredits" wire:model.live="unifySalesAndCredits" style="cursor: pointer;">
                                                <label class="form-check-label f-12" for="unifySalesAndCredits" style="cursor: pointer; user-select: none;">Unificar Ventas y Créditos</label>
                                            </div>
                                        @endif
                                    </div>



                                    <div class="mt-5">
                                        <button wire:click.prevent="getSalesBetweenDates"
                                            class="btn btn-outline-primary w-100" wire:loading.attr="disabled">
                                            <span wire:loading.remove wire:target="getSalesBetweenDates">
                                                Ventas por Fecha
                                            </span>
                                            <span wire:loading wire:target="getSalesBetweenDates">
                                                Consultando...
                                            </span>
                                        </button>
                                        <button wire:click.prevent="getDailySales"
                                            class="btn btn-outline-primary w-100 mt-3" wire:loading.attr="disabled">
                                            <span wire:loading.remove wire:target="getDailySales">
                                                Ventas del Día
                                            </span>
                                            <span wire:loading wire:target="getDailySales">
                                                Consultando...
                                            </span>

                                        </button>
                                    </div>
                                </div>
                            </div>

                        </div>
                        <div class="col-sm-12 col-md-9">
                            @php
                                $primaryCurrency = collect($currencies)->firstWhere('is_primary', 1);
                                $symbol = $primaryCurrency ? $primaryCurrency->symbol : '$';
                            @endphp

                            {{-- VENTAS DEL DÍA SECTION --}}
                            <div class="card border-info border-2 mb-3">
                                <div class="card-header bg-info p-2">
                                    <h5 class="m-0 text-white">
                                        <i class="icofont icofont-money"></i> VENTAS DEL DÍA
                                    </h5>
                                </div>
                                <div class="card-body">
                                    @php
                                        $topColClassSales = ($isMulticurrency || !empty($salesByCurrency['zelle']) || !empty($salesByCurrency['usdt']) || !empty($salesByCurrency['nequi'])) ? 'col-md-3' : 'col-md-6';
                                    @endphp
                                    <div class="row">
                                        {{-- Efectivo --}}
                                        <div class="{{ $topColClassSales }} mb-3">
                                            <div class="card h-100 border-primary">
                                                <div class="card-header bg-light-primary p-2">
                                                    <h6 class="mb-0 text-primary">
                                                        <i class="icofont icofont-bill"></i> Efectivo
                                                    </h6>
                                                </div>
                                                <div class="card-body p-2">
                                                    @if (!empty($salesByCurrency['cash']))
                                                        <table class="table table-sm table-borderless mb-0">
                                                            @foreach ($salesByCurrency['cash'] as $currencyCode => $amount)
                                                                @php
                                                                    if ($currencyCode === '_CUSTODIA_') {
                                                                        $label = 'BILLETERA (CUSTODIA)';
                                                                        $currSymbol = $symbol ?? '$';
                                                                    } else {
                                                                        $curr = collect($currencies)->firstWhere('code', $currencyCode);
                                                                        $currSymbol = $curr ? $curr->symbol : $currencyCode;
                                                                        $label = $curr ? $curr->label . ' (' . $currencyCode . ')' : $currencyCode;
                                                                    }
                                                                @endphp
                                                                <tr>
                                                                    <td class="text-muted">{{ $label }}:</td>
                                                                    <td class="text-end fw-bold">{{ $currSymbol }}{{ number_format($amount, 2) }}</td>
                                                                </tr>
                                                            @endforeach
                                                        </table>
                                                    @else
                                                        <p class="text-muted mb-0 text-center">Sin movimientos</p>
                                                    @endif
                                                </div>
                                            </div>
                                        </div>



                                        {{-- Banco --}}
                                        <div class="{{ $topColClassSales }} mb-3">
                                            <div class="card h-100 border-primary">
                                                <div class="card-header bg-light-primary p-2">
                                                    <h6 class="mb-0 text-primary">
                                                        <i class="icofont icofont-bank-alt"></i> Banco
                                                    </h6>
                                                </div>
                                                <div class="card-body p-2">
                                                    @if (!empty($salesByCurrency['deposit']))
                                                        @foreach ($salesByCurrency['deposit'] as $key => $value)
                                                            @if(is_array($value))
                                                                {{-- Breakdown by Bank Name --}}
                                                                <div class="mb-2 border-bottom pb-1">
                                                                    <small class="fw-bold text-dark">{{ $key }}</small>
                                                                    <table class="table table-sm table-borderless mb-0">
                                                                        @foreach ($value as $currencyCode => $amount)
                                                                            @php
                                                                                $curr = collect($currencies)->firstWhere('code', $currencyCode);
                                                                                $currSymbol = $curr ? $curr->symbol : $currencyCode;
                                                                                $label = $curr ? $curr->label . ' (' . $currencyCode . ')' : $currencyCode;
                                                                            @endphp
                                                                            <tr>
                                                                                <td class="text-muted ps-2">{{ $label }}:</td>
                                                                                <td class="text-end fw-bold">{{ $currSymbol }}{{ number_format($amount, 2) }}</td>
                                                                            </tr>
                                                                        @endforeach
                                                                    </table>
                                                                </div>
                                                            @else
                                                                {{-- Fallback for old data without bank name --}}
                                                                @php
                                                                    $currencyCode = $key;
                                                                    $amount = $value;
                                                                    $curr = collect($currencies)->firstWhere('code', $currencyCode);
                                                                    $currSymbol = $curr ? $curr->symbol : $currencyCode;
                                                                    $label = $curr ? $curr->label . ' (' . $currencyCode . ')' : $currencyCode;
                                                                @endphp
                                                                <table class="table table-sm table-borderless mb-0">
                                                                    <tr>
                                                                        <td class="text-muted">{{ $label }}:</td>
                                                                        <td class="text-end fw-bold">{{ $currSymbol }}{{ number_format($amount, 2) }}</td>
                                                                    </tr>
                                                                </table>
                                                            @endif
                                                        @endforeach
                                                    @else
                                                        <p class="text-muted mb-0 text-center">Sin movimientos</p>
                                                    @endif
                                                </div>
                                            </div>
                                        </div>

                                        {{-- Nequi --}}
                                        @if (!empty($salesByCurrency['nequi']))
                                        <div class="{{ $topColClassSales }} mb-3">
                                            <div class="card h-100" style="border-color: #ff007a;">
                                                <div class="card-header p-2" style="background-color: rgba(255, 0, 122, 0.1);">
                                                    <h6 class="mb-0 fw-bold" style="color: #ff007a;">
                                                        <i class="icofont icofont-mobile-phone"></i> Nequi
                                                    </h6>
                                                </div>
                                                <div class="card-body p-2">
                                                    <table class="table table-sm table-borderless mb-0">
                                                        @foreach ($salesByCurrency['nequi'] as $currencyCode => $amount)
                                                            @php
                                                                $curr = collect($currencies)->firstWhere('code', $currencyCode);
                                                                $currSymbol = $curr ? $curr->symbol : $currencyCode;
                                                                $label = $curr ? $curr->label . ' (' . $currencyCode . ')' : $currencyCode;
                                                            @endphp
                                                            <tr>
                                                                <td class="text-muted">{{ $label }}:</td>
                                                                <td class="text-end fw-bold">{{ $currSymbol }}{{ number_format($amount, 2) }}</td>
                                                            </tr>
                                                        @endforeach
                                                    </table>
                                                </div>
                                            </div>
                                        </div>
                                        @endif

                                        @if($isMulticurrency || !empty($salesByCurrency['zelle']))
                                        {{-- Zelle --}}
                                        <div class="{{ $topColClassSales }} mb-3">
                                            <div class="card h-100 border-primary">
                                                <div class="card-header bg-light-primary p-2">
                                                    <h6 class="mb-0 text-primary">
                                                        <i class="icofont icofont-brand-zelle"></i> Zelle
                                                    </h6>
                                                </div>
                                                <div class="card-body p-2">
                                                    @if (!empty($salesByCurrency['zelle']))
                                                        @foreach ($salesByCurrency['zelle'] as $sender => $amount)
                                                            <div class="d-flex justify-content-between border-bottom pb-1 mb-1">
                                                                <span class="text-muted small text-truncate" style="max-width: 65%;" title="{{ $sender }}">{{ $sender }}</span>
                                                                <span class="fw-bold text-end" style="min-width: 30%;">${{ number_format($amount, 2) }}</span>
                                                            </div>
                                                        @endforeach
                                                    @else
                                                        <p class="text-muted mb-0 text-center">Sin movimientos</p>
                                                    @endif
                                                </div>
                                            </div>
                                        </div>
                                        @endif

                                        @if($isMulticurrency || !empty($salesByCurrency['usdt']))
                                        {{-- USDT Binance --}}
                                        @php $usdtLabel = \App\Helpers\CurrencyHelper::getUsdtLabel(); @endphp
                                        <div class="{{ $topColClassSales }} mb-3">
                                            <div class="card h-100 border-success">
                                                <div class="card-header bg-light-success p-2">
                                                    <h6 class="mb-0 text-success">
                                                        <i class="icofont icofont-coins"></i> {{ $usdtLabel }}
                                                    </h6>
                                                </div>
                                                <div class="card-body p-2">
                                                    @if (!empty($salesByCurrency['usdt']))
                                                        @foreach ($salesByCurrency['usdt'] as $sender => $amount)
                                                            <div class="d-flex justify-content-between border-bottom pb-1 mb-1">
                                                                <span class="text-muted small text-truncate" style="max-width: 65%;" title="{{ $sender }}">{{ $sender }}</span>
                                                                <span class="fw-bold text-end" style="min-width: 30%;">${{ number_format($amount, 2) }}</span>
                                                            </div>
                                                        @endforeach
                                                    @else
                                                        <p class="text-muted mb-0 text-center">Sin movimientos</p>
                                                    @endif
                                                </div>
                                            </div>
                                        </div>
                                        @endif
                                    </div>

                                    {{-- Sales Totals --}}
                                    <div class="row mt-2">
                                        <div class="col-md-6">
                                            <div class="alert alert-info mb-0 py-2">
                                                <strong>Total Ventas:</strong>
                                                <span class="float-end">{{ $symbol }}{{ number_format($totalSales, 2) }}</span>
                                            </div>
                                        </div>
                                        <div class="col-md-6">
                                            <div class="alert alert-secondary mb-0 py-2">
                                                <strong>Ventas a Crédito:</strong>
                                                <span class="float-end">{{ $symbol }}{{ number_format($totalCreditSales, 2) }}</span>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            {{-- PAGOS DE CRÉDITOS SECTION --}}
                            <div class="card border-warning border-2 mb-3">
                                <div class="card-header bg-warning p-2">
                                    <h5 class="m-0 text-dark">
                                        <i class="icofont icofont-money-bag"></i> PAGOS DE CRÉDITOS RECIBIDOS
                                    </h5>
                                </div>
                                <div class="card-body">
                                    @php
                                        $topColClass = ($isMulticurrency || !empty($paymentsByCurrency['zelle']) || !empty($paymentsByCurrency['usdt']) || !empty($paymentsByCurrency['nequi'])) ? 'col-md-3' : 'col-md-6';
                                    @endphp
                                    <div class="row">
                                        {{-- Efectivo --}}
                                        <div class="{{ $topColClass }} mb-3">
                                            <div class="card h-100 border-warning">
                                                <div class="card-header bg-light-warning p-2">
                                                    <h6 class="mb-0 text-warning">
                                                        <i class="icofont icofont-bill"></i> Efectivo
                                                    </h6>
                                                </div>
                                                <div class="card-body p-2">
                                                    @if (!empty($paymentsByCurrency['cash']))
                                                        @foreach ($paymentsByCurrency['cash'] as $currency => $amount)
                                                            @php
                                                                $currObj = collect($currencies)->firstWhere('code', $currency);
                                                                $label = $currObj ? $currObj->label . ' (' . $currency . ')' : $currency;
                                                            @endphp
                                                            <div class="row">
                                                                <div class="col-6">
                                                                    <span class="f-12">{{ $label }}</span>
                                                                </div>
                                                                <div class="col-6 text-end">
                                                                    <span class="f-12">${{ number_format($amount, 2) }}</span>
                                                                </div>
                                                            </div>
                                                        @endforeach
                                                    @else
                                                        <p class="text-muted mb-0 text-center">Sin movimientos</p>
                                                    @endif
                                                </div>
                                            </div>
                                        </div>

                                        {{-- Banco --}}
                                        <div class="{{ $topColClass }} mb-3">
                                            <div class="card h-100 border-warning">
                                                <div class="card-header bg-light-warning p-2">
                                                    <h6 class="mb-0 text-warning">
                                                        <i class="icofont icofont-bank-alt"></i> Banco
                                                    </h6>
                                                </div>
                                                <div class="card-body p-2">
                                                    @if (isset($paymentsByCurrency['deposit']) && count($paymentsByCurrency['deposit']) > 0)
                                                        @foreach ($paymentsByCurrency['deposit'] as $bankName => $currenciesInBank)
                                                            <div class="mb-1 ms-2">
                                                                <span class="f-w-600 f-12">{{ $bankName }}</span>
                                                                @foreach ($currenciesInBank as $currency => $amount)
                                                                    @php
                                                                        $currObj = collect($currencies)->firstWhere('code', $currency);
                                                                        $label = $currObj ? $currObj->label . ' (' . $currency . ')' : $currency;
                                                                    @endphp
                                                                    <div class="row ms-2">
                                                                        <div class="col-6">
                                                                            <span class="f-12">{{ $label }}</span>
                                                                        </div>
                                                                        <div class="col-6 text-end">
                                                                            <span
                                                                                class="f-12">${{ number_format($amount, 2) }}</span>
                                                                        </div>
                                                                    </div>
                                                                @endforeach
                                                            </div>
                                                        @endforeach
                                                    @else
                                                        <p class="text-muted mb-0 text-center">Sin movimientos</p>
                                                    @endif
                                                </div>
                                            </div>
                                        </div>

                                        @if (!empty($paymentsByCurrency['nequi']))
                                        {{-- Nequi --}}
                                        <div class="{{ $topColClass }} mb-3">
                                            <div class="card h-100" style="border-color: #ff007a;">
                                                <div class="card-header p-2" style="background-color: rgba(255, 0, 122, 0.1);">
                                                    <h6 class="mb-0 fw-bold" style="color: #ff007a;">
                                                        <i class="icofont icofont-mobile-phone"></i> Nequi
                                                    </h6>
                                                </div>
                                                <div class="card-body p-2">
                                                    @foreach ($paymentsByCurrency['nequi'] as $currency => $amount)
                                                        @php
                                                            $currObj = collect($currencies)->firstWhere('code', $currency);
                                                            $label = $currObj ? $currObj->label . ' (' . $currency . ')' : $currency;
                                                            $currSymbol = $currObj ? $currObj->symbol : $currency;
                                                        @endphp
                                                        <div class="row">
                                                            <div class="col-6">
                                                                <span class="f-12">{{ $label }}</span>
                                                            </div>
                                                            <div class="col-6 text-end">
                                                                <span class="f-12">{{ $currSymbol }}{{ number_format($amount, 2) }}</span>
                                                            </div>
                                                        </div>
                                                    @endforeach
                                                </div>
                                            </div>
                                        </div>
                                        @endif

                                        @if($isMulticurrency || !empty($paymentsByCurrency['zelle']))
                                        {{-- Zelle --}}
                                        <div class="{{ $topColClass }} mb-3">
                                            <div class="card h-100 border-warning">
                                                <div class="card-header bg-light-warning p-2">
                                                    <h6 class="mb-0 text-warning">
                                                        <i class="icofont icofont-brand-zelle"></i> Zelle
                                                    </h6>
                                                </div>
                                                <div class="card-body p-2">
                                                    @if (!empty($paymentsByCurrency['zelle']))
                                                        @foreach ($paymentsByCurrency['zelle'] as $sender => $amount)
                                                            <div class="d-flex justify-content-between border-bottom pb-1 mb-1">
                                                                <span class="text-muted small text-truncate" style="max-width: 65%;" title="{{ $sender }}">{{ $sender }}</span>
                                                                <span class="fw-bold text-end" style="min-width: 30%;">${{ number_format($amount, 2) }}</span>
                                                            </div>
                                                        @endforeach
                                                    @else
                                                        <p class="text-muted mb-0 text-center">Sin movimientos</p>
                                                    @endif
                                                </div>
                                            </div>
                                        </div>
                                        @endif

                                        @if($isMulticurrency || !empty($paymentsByCurrency['usdt']))
                                        {{-- USDT Binance --}}
                                        <div class="{{ $topColClass }} mb-3">
                                            <div class="card h-100 border-warning">
                                                <div class="card-header bg-light-warning p-2">
                                                    <h6 class="mb-0 text-warning">
                                                        <i class="icofont icofont-coins"></i> {{ $usdtLabel }}
                                                    </h6>
                                                </div>
                                                <div class="card-body p-2">
                                                    @if (!empty($paymentsByCurrency['usdt']))
                                                        @foreach ($paymentsByCurrency['usdt'] as $sender => $amount)
                                                            <div class="d-flex justify-content-between border-bottom pb-1 mb-1">
                                                                <span class="text-muted small text-truncate" style="max-width: 65%;" title="{{ $sender }}">{{ $sender }}</span>
                                                                <span class="fw-bold text-end" style="min-width: 30%;">${{ number_format($amount, 2) }}</span>
                                                            </div>
                                                        @endforeach
                                                    @else
                                                        <p class="text-muted mb-0 text-center">Sin movimientos</p>
                                                    @endif
                                                </div>
                                            </div>
                                        </div>
                                        @endif
                                    </div>


                                    {{-- Payment Total --}}
                                    <div class="row mt-2">
                                        <div class="col-12">
                                            <div class="alert alert-warning mb-0 py-2">
                                                <strong>Total Pagos Recibidos:</strong>
                                                <span class="float-end">{{ $symbol }}{{ number_format($totalPayments, 2) }}</span>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                            </div>
                            {{-- RESUMEN GENERAL --}}
                            <div class="card border-success border-2 mb-3">
                                <div class="card-header bg-success p-2">
                                    <h5 class="m-0 text-white">
                                        <i class="icofont icofont-calculator-alt-2"></i> RESUMEN TOTAL
                                    </h5>
                                </div>
                                <div class="card-body">
                                    @php
                                        $sumColClass = ($isMulticurrency || !empty($totalZelleDetails) || !empty($totalUsdtDetails) || !empty($totalNequiDetails)) ? 'col-md-3' : 'col-md-6';
                                    @endphp
                                    <div class="row">
                                        <div class="{{ $sumColClass }}">
                                            <div class="text-center p-3 bg-light rounded h-100">
                                                <h6 class="text-muted mb-2">Total en Efectivo</h6>
                                                @if (!empty($totalCashDetails))
                                                    @foreach ($totalCashDetails as $currency => $amount)
                                                        @php
                                                            if ($currency === '_CUSTODIA_') {
                                                                $label = 'BILLETERA (CUSTODIA)';
                                                                $currSymbol = $symbol ?? '$';
                                                            } else {
                                                                $curr = collect($currencies)->firstWhere('code', $currency);
                                                                $currSymbol = $curr ? $curr->symbol : $currency;
                                                                $label = $curr ? $curr->label : $currency;
                                                            }
                                                        @endphp
                                                        <h4 class="text-success mb-0">{{ $currSymbol }}{{ number_format($amount, 2) }}</h4>
                                                        <small class="text-muted">{{ $label }}</small><br>
                                                    @endforeach
                                                @else
                                                     <h4 class="text-success mb-0">{{ $symbol }}0.00</h4>
                                                @endif
                                            </div>
                                        </div>
                                        <div class="{{ $sumColClass }}">
                                            <div class="text-center p-3 bg-light rounded h-100">
                                                <h6 class="text-muted mb-2">Total en Banco</h6>
                                                @if (!empty($totalBankDetails))
                                                    @foreach ($totalBankDetails as $bankName => $currenciesInBank)
                                                        <div class="mb-2 border-bottom pb-1">
                                                            <strong class="text-dark f-14">{{ $bankName }}</strong>
                                                            @foreach ($currenciesInBank as $currency => $amount)
                                                                @php
                                                                    $curr = collect($currencies)->firstWhere('code', $currency);
                                                                    $currSymbol = $curr ? $curr->symbol : $currency;
                                                                @endphp
                                                                <div class="d-flex justify-content-between px-4">
                                                                    <span class="text-muted f-12">{{ $currency }}</span>
                                                                    <span class="text-success fw-bold f-12">{{ $currSymbol }}{{ number_format($amount, 2) }}</span>
                                                                </div>
                                                            @endforeach
                                                        </div>
                                                    @endforeach
                                                @else
                                                    <h4 class="text-success mb-0">{{ $symbol }}0.00</h4>
                                                @endif
                                            </div>
                                        </div>

                                        @if(!empty($totalNequiDetails))
                                        <div class="{{ $sumColClass }} mb-3">
                                            <div class="text-center p-3 bg-light rounded h-100" style="border-top: 3px solid #ff007a;">
                                                <h6 class="text-muted mb-2">Total en Nequi</h6>
                                                @foreach ($totalNequiDetails as $currency => $amount)
                                                    @php
                                                        $curr = collect($currencies)->firstWhere('code', $currency);
                                                        $currSymbol = $curr ? $curr->symbol : $currency;
                                                        $label = $curr ? $curr->label : $currency;
                                                    @endphp
                                                    <h4 class="mb-0" style="color: #ff007a;">{{ $currSymbol }}{{ number_format($amount, 2) }}</h4>
                                                    <small class="text-muted">{{ $label }}</small><br>
                                                @endforeach
                                            </div>
                                        </div>
                                        @endif

                                        @if($isMulticurrency || !empty($totalZelleDetails))
                                        <div class="{{ $sumColClass }}">
                                            <div class="text-center p-3 bg-light rounded h-100">
                                                <h6 class="text-muted mb-2">Total en Zelle</h6>
                                                @if (!empty($totalZelleDetails))
                                                    @foreach ($totalZelleDetails as $sender => $amount)
                                                        <div class="d-flex justify-content-between px-3">
                                                            <span class="text-muted small text-truncate" style="max-width: 60%;" title="{{ $sender }}">{{ $sender }}</span>
                                                            <span class="text-success fw-bold small">${{ number_format($amount, 2) }}</span>
                                                        </div>
                                                    @endforeach
                                                    <div class="border-top mt-2 pt-1">
                                                        <h5 class="text-success mb-0">${{ number_format(array_sum($totalZelleDetails), 2) }}</h5>
                                                    </div>
                                                @else
                                                    <h4 class="text-success mb-0">{{ $symbol }}0.00</h4>
                                                @endif
                                            </div>
                                        </div>
                                        @endif

                                        @if($isMulticurrency || !empty($totalUsdtDetails))
                                        <div class="{{ $sumColClass }}">
                                            <div class="text-center p-3 bg-light rounded h-100">
                                                <h6 class="text-muted mb-2">Total en {{ $usdtLabel }}</h6>
                                                @if (!empty($totalUsdtDetails))
                                                    @foreach ($totalUsdtDetails as $sender => $amount)
                                                        <div class="d-flex justify-content-between px-3">
                                                            <span class="text-muted small text-truncate" style="max-width: 60%;" title="{{ $sender }}">{{ $sender }}</span>
                                                            <span class="text-success fw-bold small">${{ number_format($amount, 2) }}</span>
                                                        </div>
                                                    @endforeach
                                                    <div class="border-top mt-2 pt-1">
                                                        <h5 class="text-success mb-0">${{ number_format(array_sum($totalUsdtDetails), 2) }}</h5>
                                                    </div>
                                                @else
                                                    <h4 class="text-success mb-0">{{ $symbol }}0.00</h4>
                                                @endif
                                            </div>
                                        </div>
                                        @endif
                                    </div>
                                </div>

                    {{-- Wallet Breakdown (if applicable) --}}
                    @if($totalWalletAddedToday > 0 || $totalWalletUsedToday > 0)
                        <div class="row mt-3">
                            <div class="col-12">
                                <div class="card p-2 bg-light">
                                    <h6 class="text-dark border-bottom pb-1"><i class="icofont icofont-wallet"></i> Movimientos Billetera (Virtual)</h6>
                                    <div class="d-flex justify-content-between">
                                        <span class="text-muted">Custodia Generada HOY (+)</span>
                                        <span class="fw-bold text-success">{{ $symbol }}{{ number_format($totalWalletAddedToday, 2) }}</span>
                                    </div>
                                    <div class="d-flex justify-content-between">
                                        <span class="text-muted">Saldos Anteriores Consumidos (-)</span>
                                        <span class="fw-bold text-danger">- {{ $symbol }}{{ number_format($totalWalletUsedToday, 2) }}</span>
                                    </div>
                                </div>
                            </div>
                        </div>
                    @endif

                    <div class="row mt-4">
                        <div class="col-12">
                            <div class="alert alert-success mb-0 py-3">
                                <h5 class="mb-0 text-center">
                                    <strong>TOTAL EN CAJA (A ENTREGAR):</strong>
                                    <span class="float-end">{{ $symbol }}{{ number_format($grandTotalIncomeUSD, 2) }}</span>
                                </h5>
                                <div class="text-center mt-2 small opacity-75">
                                    <small>* Este monto incluye efectivo, bancos y custodia hoy.</small>
                                </div>
                            </div>
                        </div>
                    </div>

                </div>
                <div class="card-footer text-center">
                    <button title="Imprimir corte de caja" wire:click.prevent="printCC"
                        class="btn btn-outline-dark btn-lg {{ ($totalSales > 0 || $totalPayments > 0 || $grandTotalIncomeUSD != 0) ? '' : 'd-none' }}">
                        <i class="icofont icofont-printer"></i> Imprimir Corte
                    </button>
                    <button title="Generar PDF" wire:click.prevent="openPdfPreview"
                        class="btn btn-outline-danger btn-lg {{ ($totalSales > 0 || $totalPayments > 0 || $grandTotalIncomeUSD != 0) ? '' : 'd-none' }}">
                        <i class="icofont icofont-file-pdf"></i> Ver PDF
                    </button>
                    @if($showDetailedReport)
                        <button title="Previsualizar Corte Detallado" wire:click.prevent="openDetailedPdfPreview"
                            class="btn btn-info btn-lg {{ ($totalSales > 0 || $totalPayments > 0 || $grandTotalIncomeUSD != 0) ? '' : 'd-none' }}" style="background-color: #0284c7; color: white; border-color: #0284c7; font-weight: bold;">
                            <i class="icofont icofont-eye"></i> Previsualizar
                        </button>
                    @endif
                </div>
            </div>

            {{-- PDF Preview Modal --}}
            @if($showPdfModal)
            <div class="modal fade show" style="display: block; background: rgba(0,0,0,0.7); z-index: 9999;" tabindex="-1" role="dialog">
                <div class="modal-dialog modal-xl" role="document" style="height: 90vh; max-width: 95vw; margin-top: 5vh;">
                    <div class="modal-content" style="height: 100%;">
                        <div class="modal-header bg-dark text-white">
                            <h5 class="modal-title text-white">Vista Previa: Corte de Caja</h5>
                            <button type="button" class="btn-close btn-close-white" wire:click="closePdfPreview" aria-label="Close"></button>
                        </div>
                        <div class="modal-body p-0" style="height: calc(100% - 60px);">
                            @if($pdfUrl)
                                <iframe src="{{ $pdfUrl }}" style="width: 100%; height: 100%; border: none;"></iframe>
                            @else
                                <div class="d-flex justify-content-center align-items-center" style="height: 100%;">
                                    <div class="spinner-border text-primary" role="status">
                                        <span class="sr-only">Cargando...</span>
                                    </div>
                                </div>
                            @endif
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" wire:click="closePdfPreview">Cerrar</button>
                        </div>
                    </div>
                </div>
            </div>
            <script>
                document.body.style.overflow = 'hidden';
            </script>
            @else
            <script>
                document.body.style.overflow = 'auto';
            </script>
            @endif
                                </div>
                            </div>
                        </div>
                    </div>


                </div>
            </div>



        </div>
    </div>

    <script>
        document.onkeydown = function(e) {

            // f3
            if (e.keyCode == '113') {
                e.preventDefault()
                var input = document.getElementById('inputCustomer');
                var tomselect = input.tomselect
                tomselect.clear()
                tomselect.focus()
            }
        }

        document.addEventListener('livewire:init', () => {
            flatpickr("#dateFrom", {
                dateFormat: "Y/m/d",
                locale: "es",
                theme: "confetti",
                onChange: function(selectedDates, dateStr, instance) {
                    console.log(dateStr);
                    @this.set('dateFrom', dateStr)
                }
            })
            flatpickr("#dateTo", {
                dateFormat: "Y/m/d",
                locale: "es",
                theme: "confetti",
                onChange: function(selectedDates, dateStr, instance) {
                    @this.set('dateTo', dateStr)
                }
            })







            Livewire.on('show-modal-payment', event => {
                $('#modalPartialPay').modal('show')
            })

            Livewire.on('close-modal', event => {
                $('#modalPartialPay').modal('hide')
            })

            Livewire.on('show-payhistory', event => {
                $('#modalPayHistory').modal('show')
            })

        })
    </script>
</div>
