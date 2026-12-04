@php
    $theme = auth()->user()->theme ?? [];
    $headerClasses = ['main-header', 'navbar', 'navbar-expand'];
    
    // Navbar Variant (Color/Light/Dark)
    if(!empty($theme['navbar_variant'])) {
        $headerClasses[] = $theme['navbar_variant'];
    } else {
        $headerClasses[] = 'navbar-white';
        $headerClasses[] = 'navbar-light';
    }

    // Options
    if(!empty($theme['navbar_no_border']) && filter_var($theme['navbar_no_border'], FILTER_VALIDATE_BOOLEAN)) $headerClasses[] = 'border-bottom-0';
    if(!empty($theme['navbar_text_sm']) && filter_var($theme['navbar_text_sm'], FILTER_VALIDATE_BOOLEAN)) $headerClasses[] = 'text-sm';

    $headerClassString = implode(' ', $headerClasses);
@endphp
<nav class="{{ $headerClassString }}">
    <!-- Left navbar links -->
    <ul class="navbar-nav">
        <li class="nav-item">
            <a class="nav-link" data-widget="pushmenu" href="#" role="button"><i class="fas fa-bars"></i></a>
        </li>
        <li class="nav-item d-none d-sm-inline-block">
            <a href="{{ route('sales') }}" class="nav-link">Ventas</a>
        </li>
    </ul>

    <!-- Right navbar links -->
    <ul class="navbar-nav ml-auto">
        <!-- Navbar Search -->
        <li class="nav-item">
            <a class="nav-link" data-widget="navbar-search" href="#" role="button">
                <i class="fas fa-search"></i>
            </a>
            <div class="navbar-search-block">
                <form class="form-inline">
                    <div class="input-group input-group-sm">
                        <input class="form-control form-control-navbar" type="search" placeholder="Search" aria-label="Search">
                        <div class="input-group-append">
                            <button class="btn btn-navbar" type="submit">
                                <i class="fas fa-search"></i>
                            </button>
                            <button class="btn btn-navbar" type="button" data-widget="navbar-search">
                                <i class="fas fa-times"></i>
                            </button>
                        </div>
                    </div>
                </form>
            </div>
        </li>

        <!-- Update Available Notification -->
        @if(isset($updateAvailable) && $updateAvailable)
        <li class="nav-item">
            <a class="nav-link text-primary font-weight-bold" href="{{ route('updates') }}" title="Nueva versión disponible">
                <i class="fas fa-gift fa-pulse"></i>
                <span class="d-none d-sm-inline">v{{ $updateAvailable }}</span>
            </a>
        </li>
        @endif

        <!-- License Warning -->
        @if(isset($license_days_remaining) && $license_days_remaining <= 5)
        <li class="nav-item">
            <a class="nav-link text-danger font-weight-bold" href="javascript:void(0)" onclick="Livewire.dispatch('trigger-license-modal')" title="Clic para renovar">
                <i class="fas fa-exclamation-triangle"></i>
                Licencia vence en {{ $license_days_remaining }} días
            </a>
        </li>
        @endif

        <!-- Notifications Dropdown Menu -->
        <!-- Purchases Notifications -->
        @module('module_purchases')
        @if ($noty_purchases->count() > 0)
        <li class="nav-item dropdown" title="Cuentas por Pagar">
            <a class="nav-link" data-toggle="dropdown" href="#">
                <i class="fas fa-shopping-cart"></i>
                <span class="badge badge-danger navbar-badge">{{ $noty_purchases->count() }}</span>
            </a>
            <div class="dropdown-menu dropdown-menu-lg dropdown-menu-right" style="max-height: 300px; overflow-y: auto;">
                <span class="dropdown-item dropdown-header">{{ $noty_purchases->count() }} Cuentas por Pagar</span>
                <div class="dropdown-divider"></div>
                @if(isset($total_payables) && $total_payables > 0)
                <span class="dropdown-item dropdown-header text-danger font-weight-bold">Total Vencido: ${{ number_format($total_payables, 2) }}</span>
                <div class="dropdown-divider"></div>
                @endif
                @foreach ($noty_purchases as $npurchase)
                    <a href="{{ route('reports.accounts.payables', ['s' => $npurchase->supplier_id]) }}" class="dropdown-item">
                        <div class="media">
                            <div class="media-body">
                                <h3 class="dropdown-item-title font-weight-bold">
                                    {{ $npurchase->supplier?->name ?? 'Proveedor Desconocido' }}
                                    <span class="float-right text-sm text-danger"><i class="fas fa-clock"></i> {{ ($npurchase->days_overdue ?? (app('fun')->overdue($npurchase->created_at, now()) - $credit_purchase_days)) }}d</span>
                                </h3>
                                <p class="text-sm">Compra #{{ $npurchase->id }}</p>
                                <p class="text-sm text-muted"><i class="fas fa-money-bill-wave mr-1"></i> Deuda: ${{ number_format($npurchase->debt, 2) }}</p>
                            </div>
                        </div>
                    </a>
                    <div class="dropdown-divider"></div>
                @endforeach
            </div>
        </li>
        @endif
        @endmodule

        <!-- Sales Notifications -->
        @module('module_credits')
        @if ($noty_sales->count() > 0)
        <li class="nav-item dropdown" title="Créditos Vencidos / Cuentas por Cobrar">
            <a class="nav-link" data-toggle="dropdown" href="#">
                <i class="far fa-bell"></i>
                <span class="badge badge-warning navbar-badge">{{ $noty_sales->count() }}</span>
            </a>
            <div class="dropdown-menu dropdown-menu-lg dropdown-menu-right" style="max-height: 300px; overflow-y: auto;">
                            <span class="dropdown-item dropdown-header">{{ $noty_sales->count() }} Créditos Vencidos</span>
                            <div class="dropdown-divider"></div>
                            @if(isset($total_receivables) && $total_receivables > 0)
                            <span class="dropdown-item dropdown-header text-danger font-weight-bold">Total Vencido: ${{ number_format($total_receivables, 2) }}</span>
                            <div class="dropdown-divider"></div>
                            @endif
                @foreach ($noty_sales as $nsale)
                    <a href="{{ route('reports.accounts.receivable', ['c' => $nsale->customer_id]) }}" class="dropdown-item">
                        <div class="media">
                            <div class="media-body">
                                <h3 class="dropdown-item-title font-weight-bold">
                                    {{ $nsale->customer?->name ?? 'Cliente Desconocido' }}
                                    <span class="float-right text-sm text-danger"><i class="fas fa-clock"></i> {{ $nsale->days_overdue > 0 ? $nsale->days_overdue.'d' : 'Hoy' }}</span>
                                </h3>
                                <p class="text-sm">Venta #{{ $nsale->id }} {{ $nsale->invoice_number ? '('.$nsale->invoice_number.')' : '' }}</p>
                                <p class="text-sm text-muted"><i class="fas fa-hand-holding-usd mr-1"></i> Deuda: ${{ number_format($nsale->debt, 2) }}</p>
                            </div>
                        </div>
                    </a>
                    <div class="dropdown-divider"></div>
                @endforeach
            </div>
        </li>
        @endif
        @endmodule

        <!-- Commissions Notifications -->
        @module('module_commissions')
        @if (isset($noty_commissions) && $noty_commissions->count() > 0)
        <li class="nav-item dropdown" title="Comisiones Pendientes">
            <a class="nav-link" data-toggle="dropdown" href="#">
                <i class="fas fa-hand-holding-usd"></i>
                <span class="badge badge-success navbar-badge">{{ $noty_commissions->count() }}</span>
            </a>
            <div class="dropdown-menu dropdown-menu-lg dropdown-menu-right" style="max-height: 300px; overflow-y: auto;">
                <span class="dropdown-item dropdown-header">{{ $noty_commissions->count() }} Comisiones Pendientes</span>
                <div class="dropdown-divider"></div>
                @if(isset($total_commissions) && $total_commissions > 0)
                <span class="dropdown-item dropdown-header text-success font-weight-bold">Total Pendiente: ${{ number_format($total_commissions, 2) }}</span>
                <div class="dropdown-divider"></div>
                @endif
                @foreach ($noty_commissions as $ncomm)
                    <a href="{{ route('commissions') }}" class="dropdown-item">
                        <div class="media">
                            <div class="media-body">
                                <h3 class="dropdown-item-title font-weight-bold">
                                    {{ $ncomm->customer?->name ?? 'Cliente N/A' }}
                                    <span class="float-right text-sm text-success">
                                        ${{ number_format($ncomm->final_commission_amount ?? 0, 2) }}
                                    </span>
                                </h3>
                                <p class="text-sm">Venta #{{ $ncomm->id }}</p>
                                <p class="text-sm text-muted">
                                    <i class="far fa-clock mr-1"></i> 
                                    {{ $ncomm->created_at->diffForHumans() }}
                                </p>
                            </div>
                        </div>
                    </a>
                    <div class="dropdown-divider"></div>
                @endforeach
            </div>
        </li>
        @endif
        @endmodule

        <!-- Portal Live Sound Alerts & Pending Payments Badge -->
        @livewire('header.portal-alerts', key('header-portal-alerts'))

        <!-- Online Devices -->
        <li class="nav-item d-none d-sm-inline-block">
            <a class="nav-link" href="{{ route('devices') }}" title="Dispositivos en línea: {{ $online_devices_count }}">
                <i class="fas fa-plug {{ $online_devices_count > 0 ? 'text-success' : 'text-muted' }}"></i>
                @if($online_devices_count > 0)
                    <span class="badge badge-success navbar-badge">{{ $online_devices_count }}</span>
                @endif
            </a>
        </li>

        <!-- User Dropdown Menu -->
        <li class="nav-item dropdown">
            <a class="nav-link" data-toggle="dropdown" href="#">
                <i class="far fa-user"></i>
            </a>
            <div class="dropdown-menu dropdown-menu-lg dropdown-menu-right">
                <span class="dropdown-item dropdown-header">
                    @guest Invitado @else {{ Auth()->user()->name }} @endguest
                </span>
                <div class="dropdown-divider"></div>
                <a href="{{ route('profile.edit') }}" class="dropdown-item">
                    <i class="fas fa-user mr-2"></i> Perfil
                </a>
                <div class="dropdown-divider"></div>
                <a href="javascript:void(0)" onclick="Livewire.dispatch('trigger-license-modal')" class="dropdown-item">
                    <i class="fas fa-key mr-2"></i> Licencia
                </a>
                <div class="dropdown-divider"></div>
                <a href="{{ route('logout') }}" onclick="event.preventDefault(); document.getElementById('logout-form').submit();" class="dropdown-item">
                    <i class="fas fa-sign-out-alt mr-2"></i> Salir
                </a>
                

                <form id="logout-form" action="{{ route('logout') }}" method="POST" class="d-none">
                    @csrf
                </form>
            </div>
        </li>

        <li class="nav-item">
            <a class="nav-link" data-widget="control-sidebar" data-slide="true" href="#" role="button">
                <i class="fas fa-th-large"></i>
            </a>
        </li>
    </ul>
</nav>

{{-- Permanent License Renewer Component --}}
@livewire('header.license-renewer', key('permanent-license-renewer'))
