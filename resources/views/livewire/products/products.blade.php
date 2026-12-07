<div>
    @push('my-styles')
        <link rel="stylesheet" type="text/css" href="{{ asset('assets/css/vendors/quill.snow.css') }}">
    @endpush

    @include('livewire.products.modal')

    <div class="row">

        <div class="col-sm-12 {{ !$editing ? 'd-none' : 'd-block' }}">

            @include('livewire.products.form')

        </div>


        <div class="col-sm-12 {{ $editing ? 'd-none' : 'd-block' }}">
            <div class="card right-sidebar-chat">

                <div class="right-sidebar-title">
                    <div class="common-space">
                        <div class="chat-time group-chat">
                            <h4 class="mb-0">Productos</h4>
                        </div>


                        <div class="d-flex align-items-center gap-3">
                            {{-- search --}}
                            <div class="job-filter mb-0">
                                <div class="faq-form">
                                    <input wire:model.live='search' class="form-control" type="text"
                                        placeholder="Buscar.."><i class="search-icon" data-feather="search"></i>
                                </div>
                            </div>

                            <div class="d-flex align-items-center bg-light-warning px-3 py-1 rounded-pill" style="border: 1px solid #ffc10745;">
                                <div class="form-check form-switch mb-0">
                                    <input class="form-check-input" type="checkbox" id="showDeleted" wire:model.live="showDeleted" style="cursor:pointer;">
                                    <label class="form-check-label text-dark mb-0 ms-1" for="showDeleted" style="cursor:pointer; font-weight: 500; font-size: 13px;">
                                        Ver Eliminados
                                    </label>
                                </div>
                            </div>

                            <div class="d-flex align-items-center gap-2">
                                @can('products.create')
                                <button class="btn btn-primary" wire:click='addNew'>
                                    <i class="fa fa-plus"></i> Nuevo
                                </button>
                                @endcan

                                @can('products.import')
                                <a href="{{ route('products.import') }}" class="btn btn-success" title="Importar desde Excel">
                                    <i class="fa fa-file-excel-o"></i> Importar
                                </a>
                                @endcan

                                @can('products.index')
                                <a href="{{ route('products.export') }}" class="btn btn-outline-success" title="Exportar productos a Excel">
                                    <i class="fa fa-download"></i> Exportar
                                </a>

                                @if(\App\Services\BagCatalogSyncService::isEnabled())
                                <button class="btn btn-outline-primary" wire:click="syncToJsBolsas" wire:loading.attr="disabled" title="Sincronizar catálogo de bolsas con JSBolsas Pro">
                                    <span wire:loading.remove wire:target="syncToJsBolsas">
                                        <i class="fa fa-refresh me-1"></i> Sincronizar JSBolsas
                                    </span>
                                    <span wire:loading wire:target="syncToJsBolsas">
                                        <i class="fa fa-spinner fa-spin me-1"></i> Sincronizando...
                                    </span>
                                </button>
                                @endif
                                @endcan
                            </div>
                        </div>

                            {{-- <button class="btn btn-info" type="button" data-bs-toggle="modal"
                                data-bs-target="#modalProduct">Tooltips and popovers</button> --}}

                            {{-- <div class="contact-edit chat-alert">
                                <svg class="dropdown-toggle" role="menu" data-bs-toggle="dropdown"
                                    aria-expanded="false">
                                    <use href="../assets/svg/icon-sprite.svg#menubar"></use>
                                </svg>
                                <div class="dropdown-menu dropdown-menu-end"><a class="dropdown-item" href="#!">View
                                        details</a><a class="dropdown-item" href="#!">
                                        Send messages</a><a class="dropdown-item" href="#!">
                                        Add to favorites</a></div>
                            </div> --}}
                        </div>
                    </div>
                </div>
                {{-- <div class="card-header border-l-primary border-2 d-flex">
                    <h4 class="mb-0">Productos</h4>
                </div> --}}
                <div class="card-body">
                    <div class="table-responsive">
                        <table class="table table-responsive-md table-hover ">
                            <thead class="thead-primary">
                                <tr>
                                    <th class="text-center" width="100"></th>
                                    <th class="text-left">Descripción</th>
                                    <th class="text-center">Costo</th>
                                    <th class="text-center">Inc. / Margen</th>
                                    <th class="text-center">Precios</th>
                                    <th class="text-center">Tipo</th>
                                    <th class="text-center">Estado</th>
                                    <th class="text-center">Existencia</th>
                                    <th class="text-center">Categoría</th>
                                    <th class="text-center">Proveedor</th>
                                    <th class="text-center">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($products as $product)
                                    <tr>
                                        <td>
                                            <div class="product-box">
                                                <div class="product-img">
                                                    <img alt="photo" class="img-fluid rounded img-40"
                                                        src="{{ asset($product->photo) }}"
                                                        onerror="this.src='{{ asset('noimage.jpg') }}'; this.onerror=null;">
                                                </div>
                                            </div>
                                        </td>
                                        <td class="text-left">
                                            <div class="txt-primary">
                                                {{ $product->name }}
                                            </div>
                                            @if ($product->sku)
                                                <small class="text-info">sku:{{ $product->sku }}</small>
                                            @endif
                                        </td>
                                        <td class="text-center">
                                            <span class="text-dark font-weight-bold">${{ number_format($product->cost, 2) }}</span>
                                        </td>
                                        <td class="text-center" style="font-size: 0.85rem;">
                                            @php
                                                $markup = $product->cost > 0 ? (($product->price - $product->cost) / $product->cost) * 100 : 0;
                                                $margin = $product->price > 0 ? (($product->price - $product->cost) / $product->price) * 100 : 0;
                                            @endphp
                                            <div class="text-success mb-1" title="Incremento sobre costo"><i class="fa fa-arrow-up"></i> {{ number_format($markup, 2) }}%</div>
                                            <div class="text-secondary" title="Margen de ganancia"><i class="fa fa-chart-pie"></i> {{ number_format($margin, 2) }}%</div>
                                        </td>
                                        <td class="text-center">
                                            @if ($product->priceList->count() > 0)
                                                [{{ '$' . implode(', ', $product->priceList->pluck('price')->toArray()) }}]
                                            @else
                                                ${{ number_format($product->price, 2) }}
                                            @endif
                                        </td>
                                        <td class="text-center">
                                            {{ $product->type == 'service' ? 'SERVICIO' : 'PRODUCTO' }}
                                        </td>
                                        <td class="text-center">
                                            {{ $product->status == 'available'
                                                ? 'DISPONIBLE'
                                                : 'SIN
                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                    STOCK' }}
                                        </td>
                                        <td class="text-center">
                                            @php
                                                $displayStock = isset($branchWarehouse) && $branchWarehouse
                                                    ? (float) ($product->warehouses->first()?->pivot?->stock_qty ?? 0)
                                                    : $product->stock_qty;
                                            @endphp
                                            <div>
                                                <span
                                                    class="badge {{ $displayStock > $product->low_stock ? 'badge-light-success' : 'badge-light-danger' }} ">Stock:{{ $displayStock }}</span>
                                            </div>
                                            @if(isset($branchWarehouse) && $branchWarehouse)
                                                <small class="text-info d-block">{{ $branchWarehouse->name }}</small>
                                            @endif
                                            <small>Mínimo:{{ $product->low_stock }}</small>
                                        </td>
                                        <td class="text-center">{{ $product->category->name }}</td>
                                        <td class="text-center">{{ $product->supplier->name }}</td>

                                        @if (app('fun')->getCurrentRole() != 'TECNICO')
                                            <td class="text-center">
                                                <div class="btn-group btn-group-pill" role="group"
                                                    aria-label="Basic example">
                                                    @if($product->deleted_at)
                                                        @can('products.edit')
                                                        <button class="btn btn-warning btn-sm"
                                                            wire:click="Restore({{ $product->id }})" title="Restaurar">
                                                            <i class="fa fa-undo fa-2x"></i>
                                                        </button>
                                                        @endcan
                                                    @else
                                                        @can('products.edit')
                                                        <button class="btn btn-light btn-sm"
                                                            wire:click="Edit({{ $product->id }})"><i
                                                                class="fa fa-edit fa-2x"></i>

                                                        </button>
                                                        @endcan
                                                         @can('products.delete')
                                                             <button class="btn btn-light btn-sm"
                                                                 onclick="Confirm({{ $product->id }})">
                                                                 <i class="fa fa-trash fa-2x"></i>
                                                             </button>
                                                         @endcan
                                                    @endif
                                                </div>

                                            </td>
                                        @endif

                                    </tr>
                                @empty

                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
                <div class="card-footer p-1">
                    {{ $products->links() }}
                </div>
            </div>
        </div>


    </div>

    @push('my-scripts')
    @endpush

    <script>
        let editor4
        document.addEventListener('livewire:init', () => {

            Livewire.on('modalCatalogue', (event) => {
                $('#modalProduct').modal('show')
            })

            Livewire.on('update-quill-content', (event) => {

                var content = editor4.clipboard.convert(event.content)

                editor4.setContents(content)

            })

            Livewire.on('close-modal', (event) => {
                $('#modalProduct').modal('hide')
                // $('#supplier').val($('#supplier option:last').val());

                setTimeout(() => {

                }, 500);

            })


            //  Livewire.hook('morph.updated', ({ el, component }) => {
            //     prepareEditor()
            //  })



            prepareEditor()

        })

        function prepareEditor() {
            if (document.getElementById('toolbar2') != null && !editor4) {
                console.log('si');
                editor4 = new Quill("#editor2", {
                    modules: {
                        toolbar: "#toolbar2"
                    },
                    theme: "snow",
                    placeholder: "Ingresa la descripción completa del producto",
                })

                // escuchat evento 'text-change' del editor
                editor4.on('selection-change', function(range, oldRange, source) {
                    if (range === null && oldRange !== null) {
                        // Obtiene el contenido del editor
                        var content = editor4.root.innerHTML;

                        // Pasa el contenido a una propiedad de Livewire
                        Livewire.dispatch('quilContent', {
                            content: content
                        })
                        console.log('updateContent', content)
                    }
                });


            }
        }


        function validateInput(input) {
            // Expresión regular que coincide con números enteros positivos,
            // con hasta cuatro decimales y un solo punto decimal
            var regex = /^\d*[.]?\d{0,4}$/;

            // Comprueba si la entrada del usuario coincide con la expresión regular
            if (!regex.test(input.value)) {
                input.value = ''
            }
        }

        // Selecciona todos los elementos input con la clase numerico
        var inputs = document.querySelectorAll('input.numerico')

        // Aplica la función de validación a cada input
        inputs.forEach(function(input) {
            input.addEventListener('input', function() {
                validateInput(input)
            })
        })

        function Confirm(rowId) {
            swal({
                title: '¿CONFIRMAS ELIMINAR EL REGISTRO?',
                text: "",
                icon: "warning",
                buttons: true,
                dangerMode: true,
                buttons: {
                    cancel: "Cancelar",
                    catch: {
                        text: "Aceptar"
                    }
                },
            }).then((willDestroy) => {
                if (willDestroy) {
                    Livewire.dispatch('Destroy', {
                        id: rowId
                    })
                }
            });

        }
    </script>

</div>
