<?php

namespace App\Livewire;

use Livewire\Component;
use App\Models\Customer;
use Livewire\WithPagination;
use Livewire\Attributes\On;


class Customers extends Component
{
    use WithPagination;

    public Customer $customer;
    public $sellers = [];
    public $search;
    public $editing;
    public $tab = 1; // Active tab (1=General, 2=Commercial, 3=Sales History, 4=Credit Config, 5=Credit Scoring/AI)
    public $customerCommission1Threshold, $customerCommission1Percentage, $customerCommission2Threshold, $customerCommission2Percentage;
    public $commission_percent = 0, $freight_percent = 0, $exchange_diff_percent = 0, $base_markup_percent = 0, $current_batch = '1', $agreement, $showDeleted = false;
    public $password;
    public $discountRules = []; // Array of discount rules for this customer
    public $selectedAllowedBanks = []; // Optional bank IDs restricted for this customer in web portal
    public $creditScoringResult = [];

    // Workshop Addon: Customer Vehicles
    public $customerVehicles = [];
    public $newVehicle = [
        'plate' => '',
        'brand' => '',
        'model' => '',
        'year' => '',
        'color' => '',
        'current_mileage' => '',
    ];

    protected $rules = [
        'customer.name' => 'required|max:200|unique:customers,name',
        'customer.taxpayer_id' => 'nullable|max:45',
        'customer.address' => 'required|max:255',
        'customer.city' => 'required|max:100',
        'customer.phone' => 'nullable|max:15',
        'customer.email' => 'nullable|email|max:65',
        'customer.seller_id' => 'nullable',
        'customer.allow_credit' => 'nullable|boolean',
        'customer.credit_days' => 'nullable|integer|min:1',
        'customer.credit_limit' => 'nullable|numeric|min:0',
        'customer.usd_payment_discount' => 'nullable|numeric|min:0|max:100',
        'customer.usd_payment_discount_tag' => 'nullable|string|max:10',
        'commission_percent' => 'nullable|numeric|min:0|max:100',
        'freight_percent' => 'nullable|numeric|min:0|max:100',
        'exchange_diff_percent' => 'nullable|numeric|min:0|max:1000',
        'base_markup_percent' => 'nullable|numeric|min:0|max:100',
        'customerCommission1Threshold' => 'nullable|numeric',
        'customerCommission1Percentage' => 'nullable|numeric',
        'customerCommission2Threshold' => 'nullable|numeric',
        'customerCommission2Percentage' => 'nullable|numeric',
        'customer.whatsapp_notify_sales' => 'nullable|boolean',
        'customer.whatsapp_notify_payments' => 'nullable|boolean',
        'customer.email_notify_sales' => 'nullable|boolean',
        'customer.email_notify_payments' => 'nullable|boolean',
        'customer.wa_dispatch_mode' => 'nullable|in:auto,manual',
        'customer.email_dispatch_mode' => 'nullable|in:auto,manual',
        'customer.wallet_balance' => 'nullable|numeric|min:0',
        'customer.dispatch_route_id' => 'nullable|integer',
        'customer.can_upload_payments' => 'nullable|boolean',
        'customer.can_place_web_orders' => 'nullable|boolean',
        'customer.portal_overdue_block_days' => 'nullable|integer|min:0|max:365',
        'customer.allow_overdue_web_orders' => 'nullable|boolean',
        'password' => 'nullable|min:6|max:20',
    ];

    protected $messages = [
        'customer.name.required' => 'El nombre del cliente es requerido',
        'customer.name.max' => 'El nombre del cliente no puede tener más de 200 caracteres.',
        'customer.name.unique' => 'El nombre del cliente ya existe',
        'customer.address.max' => 'La dirección solo puede tener máximo 255 caracteres',
        'customer.address.required' => 'La dirección del cliente es requerido',
        'customer.city.max' => 'La ciudad solo puede tener máximo 100 caracteres',
        'customer.city.required' => 'La ciudad del cliente es requerida',
        'customer.phone.max' => 'Ingresa el teléfono en máximo 15 caracteres',
        'customer.taxpayer_id.max' => 'La cc/nit solo puede tener máximo 45 caracteres',
    ];


    public function mount()
    {
        $this->customer = new Customer();
        $this->customer->seller_id = 0;
        // Defaults de notificaciones solo si los módulos están activos
        $configSvc = \App\Services\ConfigurationService::getConfig();
        $hasWhatsapp = ($configSvc && method_exists($configSvc, 'hasAddon')) ? $configSvc->hasAddon('module_whatsapp') : false;
        $this->customer->whatsapp_notify_sales = $hasWhatsapp;
        $this->customer->whatsapp_notify_payments = $hasWhatsapp;
        $this->customer->email_notify_sales = $hasWhatsapp;
        $this->customer->email_notify_payments = $hasWhatsapp;
        $this->customer->wa_dispatch_mode = 'auto';
        $this->customer->email_dispatch_mode = 'auto';
        $this->customer->can_upload_payments = false;
        $this->customer->can_place_web_orders = true;
        $this->customer->portal_overdue_block_days = null;
        $this->customer->allow_overdue_web_orders = false;
        $this->commission_percent = 0;
        $this->freight_percent = 0;
        $this->exchange_diff_percent = 0;
        $this->base_markup_percent = 0;
        $this->current_batch = '1';
        $this->resetCommissionFields();
        $this->editing = false;

        session(['map' => '', 'child' => '', 'rest' => '', 'pos' => 'Clientes']);
    }



    public function render()
    {
        // Solo cargar vendedores si el módulo de comisiones está activo
        $config = \App\Services\ConfigurationService::getConfig();
        $hasCommissions = ($config && method_exists($config, 'hasAddon')) ? $config->hasAddon('module_commissions') : false;
        $this->sellers = $hasCommissions ? \App\Models\User::sellers()->get() : collect();
        
        return view('livewire.customers.customers', [
            'customers' => $this->loadCustomers(),
            'dispatchRoutes' => \App\Models\DispatchRoute::where('is_active', true)->orderBy('name')->get(),
            'activeBanks' => \App\Models\Bank::where('state', true)->orderBy('sort')->orderBy('name')->get(),
        ]);
    }

    public function updatedSearch()
    {
        $this->resetPage();
    }

    public function updatedShowDeleted()
    {
        $this->resetPage();
    }

    public function loadCustomers()
    {
            $query = Customer::orderBy('name', 'asc');

            if ($this->showDeleted) {
                $query->onlyTrashed();
            }

            if (strlen($this->search) > 0) {
                $query->where(function($q) {
                    $q->where('name', 'like', "%{$this->search}%")
                      ->orWhere('taxpayer_id', 'like', "%{$this->search}%")
                      ->orWhere('phone', 'like', "%{$this->search}%");
                });
            }

            // Permission Check: View Own vs View All
            if (!auth()->user()->can('customers.view_all') && auth()->user()->can('customers.view_own')) {
                $query->whereIn('seller_id', auth()->user()->getSharedSellerIds());
            }

            return $query->paginate(10);
    }

    // ... (searching and loadCustomers methods remain unchanged)

    public function Add()
    {
        $this->resetValidation();
        $this->resetExcept('customer');
        $this->customer = new Customer();
        $this->customer->seller_id = 0;
        // Defaults de notificaciones solo si los módulos están activos
        $configSvc = \App\Services\ConfigurationService::getConfig();
        $hasWhatsapp = ($configSvc && method_exists($configSvc, 'hasAddon')) ? $configSvc->hasAddon('module_whatsapp') : false;
        $this->customer->whatsapp_notify_sales = $hasWhatsapp;
        $this->customer->whatsapp_notify_payments = $hasWhatsapp;
        $this->customer->email_notify_sales = $hasWhatsapp;
        $this->customer->email_notify_payments = $hasWhatsapp;
        $this->customer->wa_dispatch_mode = 'auto';
        $this->customer->email_dispatch_mode = 'auto';
        $this->customer->can_upload_payments = false;
        $this->customer->can_place_web_orders = true;
        $this->customer->portal_overdue_block_days = null;
        $this->customer->allow_overdue_web_orders = false;
        $this->tab = 1; // Reset to first tab
        $this->resetCommissionFields();
        $this->password = null;
        $this->editing = true;
        
        $this->creditScoringResult = [
            'credit_score' => 100,
            'credit_status' => 'new',
            'credit_limit_recommended' => 0.00,
            'days_since_registration' => 0,
            'cash_purchase_count' => 0,
            'average_cash_purchase' => 0.00,
            'ai_analysis' => 'El cliente es catalogado como **NUEVO**. Por tanto, se sugiere mantener su cupo en $0.00 hasta construir historial.',
        ];

        $this->dispatch('init-new');
    }

    public function Edit(Customer $customer)
    {
        $this->resetValidation();
        $this->customer = $customer;
        $this->selectedAllowedBanks = is_array($customer->allowed_bank_ids)
            ? array_values(array_map('strval', $customer->allowed_bank_ids))
            : [];
        
        $this->customerCommission1Threshold = $customer->customer_commission_1_threshold;
        $this->customerCommission1Percentage = $customer->customer_commission_1_percentage;
        $this->customerCommission2Threshold = $customer->customer_commission_2_threshold;
        $this->customerCommission2Percentage = $customer->customer_commission_2_percentage;

        $latestConfig = $customer->latestCustomerConfig;
        if($latestConfig) {
            $this->commission_percent = $latestConfig->commission_percent;
            $this->freight_percent = $latestConfig->freight_percent;
            $this->exchange_diff_percent = $latestConfig->exchange_diff_percent;
            $this->base_markup_percent = $latestConfig->base_markup_percent ?? 0;
            $this->current_batch = $latestConfig->current_batch;
            $this->agreement = $latestConfig->agreement;
        } else {
            $this->commission_percent = 0;
            $this->freight_percent = 0;
            $this->exchange_diff_percent = 0;
            $this->base_markup_percent = 0;
            $this->current_batch = '1';
            $this->agreement = '';
        }

        // Load discount rules
        $this->loadDiscountRules();

        // Load vehicles if workshop addon active
        $this->loadVehicles();

        // Run credit scoring evaluation
        try {
            $this->creditScoringResult = \App\Services\CustomerCreditScoringService::evaluate($this->customer);
            $this->customer->refresh();
        } catch (\Exception $e) {
            $this->creditScoringResult = [];
            \Illuminate\Support\Facades\Log::error("Failed to run credit scoring evaluation for customer ID {$this->customer->id}: " . $e->getMessage());
        }

        $this->tab = 1; // Reset to first tab
        $this->password = null;
        $this->editing = true;
    }

    public function applyRecommendedCreditLimit()
    {
        if (isset($this->creditScoringResult['credit_limit_recommended'])) {
            $this->customer->credit_limit = $this->creditScoringResult['credit_limit_recommended'];
            $this->customer->allow_credit = $this->creditScoringResult['credit_limit_recommended'] > 0;
            $this->dispatch('noty', msg: 'Límite de crédito sugerido aplicado');
        }
    }

    public function cancelEdit()
    {
        $this->resetValidation();
        $this->customer = new Customer();
        $this->selectedAllowedBanks = [];
        $this->editing = false;
        $this->search = null;
        $this->commission_percent = 0;
        $this->freight_percent = 0;
        $this->exchange_diff_percent = 0;
        $this->base_markup_percent = 0;
        $this->current_batch = '1';
        $this->resetCommissionFields();
        $this->dispatch('init-new');
    }



    public function Store()
    {
        $this->rules['customer.name'] = $this->customer->id > 0 ? "required|max:200|unique:customers,name,{$this->customer->id}" : 'required|max:200|unique:customers,name';

        $this->validate($this->rules, $this->messages);

        // Assign default seller if not selected or invalid
        if (empty($this->customer->seller_id) || $this->customer->seller_id == 0 || $this->customer->seller_id === '' || !\App\Models\User::where('id', $this->customer->seller_id)->exists()) {
            $defaultSeller = \App\Models\User::where('name', 'OFICINA')->first()
                ?? auth()->user()
                ?? \App\Models\User::first();

            if ($defaultSeller) {
                $this->customer->seller_id = $defaultSeller->id;
            } else {
                $this->customer->seller_id = null;
            }
        }

        if (!empty(trim((string) $this->password))) {
            $this->customer->password = trim((string) $this->password);
        }

        $this->customer->customer_commission_1_threshold = $this->customerCommission1Threshold === '' ? null : $this->customerCommission1Threshold;
        $this->customer->customer_commission_1_percentage = $this->customerCommission1Percentage === '' ? null : $this->customerCommission1Percentage;
        $this->customer->customer_commission_2_threshold = $this->customerCommission2Threshold === '' ? null : $this->customerCommission2Threshold;
        $this->customer->customer_commission_2_percentage = $this->customerCommission2Percentage === '' ? null : $this->customerCommission2Percentage;

        // Ensure credit fields are saved (checkboxes need explicit handling)
        // Ensure boolean fields are saved correctly (checkboxes send false if unchecked or omit if disabled)
        if (!isset($this->customer->allow_credit)) {
            $this->customer->allow_credit = false;
        }
        if (!isset($this->customer->whatsapp_notify_sales)) {
            $this->customer->whatsapp_notify_sales = false;
        }
        if (!isset($this->customer->whatsapp_notify_payments)) {
            $this->customer->whatsapp_notify_payments = false;
        }
        if (!isset($this->customer->email_notify_sales)) {
            $this->customer->email_notify_sales = false;
        }
        if (!isset($this->customer->email_notify_payments)) {
            $this->customer->email_notify_payments = false;
        }
        if (!isset($this->customer->wa_dispatch_mode)) {
            $this->customer->wa_dispatch_mode = 'auto';
        }
        if (!isset($this->customer->email_dispatch_mode)) {
            $this->customer->email_dispatch_mode = 'auto';
        }
        if (!isset($this->customer->can_upload_payments)) {
            $this->customer->can_upload_payments = false;
        }
        if (!isset($this->customer->can_place_web_orders)) {
            $this->customer->can_place_web_orders = true;
        }
        if (!isset($this->customer->allow_overdue_web_orders)) {
            $this->customer->allow_overdue_web_orders = false;
        }
        if ($this->customer->portal_overdue_block_days === '' || $this->customer->portal_overdue_block_days === null) {
            $this->customer->portal_overdue_block_days = null;
        } else {
            $this->customer->portal_overdue_block_days = max(0, min(365, (int) $this->customer->portal_overdue_block_days));
        }

        $cleanBankIds = is_array($this->selectedAllowedBanks)
            ? array_values(array_unique(array_filter(array_map('intval', $this->selectedAllowedBanks), fn ($id) => $id > 0)))
            : [];
        $this->customer->allowed_bank_ids = empty($cleanBankIds) ? null : $cleanBankIds;

        // Convert empty strings to null for nullable integer/decimal fields
        if ($this->customer->credit_limit === '') {
            $this->customer->credit_limit = null;
        }
        if ($this->customer->credit_days === '') {
            $this->customer->credit_days = null;
        }
        if ($this->customer->usd_payment_discount === '') {
            $this->customer->usd_payment_discount = null;
        }
        if ($this->customer->dispatch_route_id === '' || $this->customer->dispatch_route_id === '0' || $this->customer->dispatch_route_id === 0) {
            $this->customer->dispatch_route_id = null;
        }

        // Handle defaults for optional fields if empty/null
        if (empty($this->customer->wallet_balance)) {
            $this->customer->wallet_balance = 0;
        }
        if (empty(trim($this->customer->usd_payment_discount_tag))) {
            $this->customer->usd_payment_discount_tag = 'PD';
        }

        // save model
        $this->customer->save();

        // Handle Customer Config History
        $latestConfig = $this->customer->latestCustomerConfig;
        
        $hasConfigChanges = !$latestConfig || 
            $latestConfig->commission_percent != $this->commission_percent ||
            $latestConfig->freight_percent != $this->freight_percent ||
            $latestConfig->exchange_diff_percent != $this->exchange_diff_percent ||
            $latestConfig->base_markup_percent != $this->base_markup_percent ||
            $latestConfig->current_batch != $this->current_batch ||
            $latestConfig->agreement != $this->agreement;

        if ($hasConfigChanges) {
            \App\Models\CustomerConfig::create([
                'customer_id' => $this->customer->id,
                'commission_percent' => is_numeric($this->commission_percent) ? floatval($this->commission_percent) : 0,
                'freight_percent' => is_numeric($this->freight_percent) ? floatval($this->freight_percent) : 0,
                'exchange_diff_percent' => is_numeric($this->exchange_diff_percent) ? floatval($this->exchange_diff_percent) : 0,
                'base_markup_percent' => is_numeric($this->base_markup_percent) ? floatval($this->base_markup_percent) : 0,
                'current_batch' => $this->current_batch ?? '1',
                'agreement' => $this->agreement,
            ]);
        }

        // Save discount rules
        $this->saveDiscountRules();

        // Sincronizar de inmediato al portal web para reflejar precios y ruta al instante
        try {
            $freshCustomer = Customer::with(['latestCustomerConfig', 'dispatchRoute'])->find($this->customer->id);
            if ($freshCustomer) {
                app(\App\Services\VpsSyncService::class)->pushSingleCustomer($freshCustomer);
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning("Instant customer VPS sync failed: " . $e->getMessage());
        }

        $this->dispatch('noty', msg: 'CLIENTE SE GUARDO CORRECTAMENTE');
        
        // If editing, keep the customer loaded and preserve the tab
        if ($this->customer->id > 0) {
            $currentTab = $this->tab;
            $customerId = $this->customer->id;
            
            // Reload the customer to get fresh data
            $this->customer = Customer::find($customerId);
            
            // Reload commission fields
            $this->customerCommission1Threshold = $this->customer->customer_commission_1_threshold;
            $this->customerCommission1Percentage = $this->customer->customer_commission_1_percentage;
            $this->customerCommission2Threshold = $this->customer->customer_commission_2_threshold;
            $this->customerCommission2Percentage = $this->customer->customer_commission_2_percentage;
            
            // Reload discount rules
            $this->loadDiscountRules();
            
            // Preserve the tab
            $this->tab = $currentTab;
            $this->editing = true;
        } else {
            // If creating new, reset everything
            $this->resetExcept('customer');
            $this->customer = new Customer();
            $this->customer->seller_id = 0;
            $this->customer->whatsapp_notify_sales = true;
            $this->customer->whatsapp_notify_payments = true;
            $this->customer->email_notify_sales = true;
            $this->customer->email_notify_payments = true;
            $this->customer->wa_dispatch_mode = 'auto';
            $this->customer->email_dispatch_mode = 'auto';
            $this->resetCommissionFields();
            $this->tab = 1;
        }
    }

    public function resetCommissionFields()
    {
        $this->customerCommission1Threshold = null;
        $this->customerCommission1Percentage = null;
        $this->customerCommission2Threshold = null;
        $this->customerCommission2Percentage = null;
    }

    public $history = [];
    public $viewingCustomerId;

    public function viewHistory($customerId)
    {
        $this->viewingCustomerId = $customerId;
        $this->history = \App\Models\CustomerConfig::where('customer_id', $customerId)
            ->orderBy('created_at', 'desc')
            ->get();
        
        $this->dispatch('show-history-modal');
    }

    public function closeHistory()
    {
        $this->history = [];
        $this->dispatch('close-history-modal');
    }

    // Discount Rules Management
    public function addDiscountRule()
    {
        $this->discountRules[] = [
            'days_from' => 0,
            'days_to' => null,
            'discount_percentage' => 0,
            'rule_type' => 'early_payment',
            'tag' => '',
            'description' => ''
        ];
    }

    public function removeDiscountRule($index)
    {
        unset($this->discountRules[$index]);
        $this->discountRules = array_values($this->discountRules); // Re-index array
    }

    public function loadDiscountRules()
    {
        if ($this->customer->id) {
            $rules = \App\Models\CreditDiscountRule::where('entity_type', 'customer')
                ->where('entity_id', $this->customer->id)
                ->orderBy('days_from')
                ->get();

            $this->discountRules = $rules->map(function($rule) {
                return [
                    'id' => $rule->id,
                    'days_from' => $rule->days_from,
                    'days_to' => $rule->days_to,
                    'discount_percentage' => $rule->discount_percentage,
                    'rule_type' => $rule->rule_type,
                    'tag' => $rule->tag,
                    'description' => $rule->description
                ];
            })->toArray();
        } else {
            $this->discountRules = [];
        }
    }

    public function saveDiscountRules()
    {
        if (!$this->customer->id) {
            return;
        }

        // Delete existing rules for this customer
        \App\Models\CreditDiscountRule::where('entity_type', 'customer')
            ->where('entity_id', $this->customer->id)
            ->delete();

        // Save new rules
        foreach ($this->discountRules as $rule) {
            if (isset($rule['days_from']) && isset($rule['discount_percentage'])) {
                \App\Models\CreditDiscountRule::create([
                    'entity_type' => 'customer',
                    'entity_id' => $this->customer->id,
                    'days_from' => $rule['days_from'],
                    'days_to' => $rule['days_to'],
                    'discount_percentage' => $rule['discount_percentage'],
                    'rule_type' => $rule['rule_type'],
                    'tag' => $rule['tag'] ?? null,
                    'description' => $rule['description'] ?? ''
                ]);
            }
        }
    }

    // Workshop Addon: Vehicle Management
    public function loadVehicles()
    {
        if ($this->customer->id) {
            $this->customerVehicles = \App\Models\Vehicle::where('customer_id', $this->customer->id)
                ->orderBy('created_at', 'desc')
                ->get();
        } else {
            $this->customerVehicles = [];
        }
    }

    public function addVehicle()
    {
        if (!$this->customer->id) {
            $this->dispatch('noty', msg: 'Debe guardar el cliente primero antes de asignarle vehículos');
            return;
        }

        $this->validate([
            'newVehicle.plate' => 'required|string|min:3|max:20|unique:vehicles,plate',
            'newVehicle.brand' => 'required|string|min:2|max:100',
            'newVehicle.model' => 'required|string|min:2|max:100',
            'newVehicle.year' => 'nullable|integer|min:1950|max:' . (date('Y') + 1),
            'newVehicle.color' => 'nullable|string|max:50',
            'newVehicle.current_mileage' => 'nullable|integer|min:0',
        ], [
            'newVehicle.plate.required' => 'La placa es obligatoria',
            'newVehicle.plate.unique' => 'Esta placa ya se encuentra registrada',
            'newVehicle.brand.required' => 'La marca es obligatoria',
            'newVehicle.model.required' => 'El modelo es obligatorio',
        ]);

        \App\Models\Vehicle::create([
            'customer_id' => $this->customer->id,
            'plate' => $this->newVehicle['plate'],
            'brand' => mb_strtoupper($this->newVehicle['brand'], 'UTF-8'),
            'model' => mb_strtoupper($this->newVehicle['model'], 'UTF-8'),
            'year' => !empty($this->newVehicle['year']) ? (int)$this->newVehicle['year'] : null,
            'color' => !empty($this->newVehicle['color']) ? mb_strtoupper($this->newVehicle['color'], 'UTF-8') : null,
            'current_mileage' => !empty($this->newVehicle['current_mileage']) ? (int)$this->newVehicle['current_mileage'] : 0,
        ]);

        $this->newVehicle = [
            'plate' => '',
            'brand' => '',
            'model' => '',
            'year' => '',
            'color' => '',
            'current_mileage' => '',
        ];

        $this->loadVehicles();
        $this->dispatch('noty', msg: 'VEHÍCULO REGISTRADO Y ASIGNADO CON ÉXITO');
    }

    public function deleteVehicle($vehicleId)
    {
        $vehicle = \App\Models\Vehicle::where('customer_id', $this->customer->id)->find($vehicleId);
        if ($vehicle) {
            $vehicle->delete();
            $this->loadVehicles();
            $this->dispatch('noty', msg: 'VEHÍCULO ELIMINADO CON ÉXITO');
        }
    }


    #[On('Destroy')]
    public function Destroy($id)
    {
        $customer = Customer::find($id);
        if ($customer) {
            $customer->delete();
            $this->resetPage();
            $this->dispatch('noty', msg: 'CLIENTE ELIMINADO CON ÉXITO');
        }
    }

    public function Restore($id)
    {
        try {
            $customer = Customer::withTrashed()->find($id);
            if ($customer) {
                $customer->restore();
                $this->dispatch('noty', msg: 'CLIENTE RESTAURADO CORRECTAMENTE');
            }
        } catch (\Exception $th) {
            $this->dispatch('noty', msg: "Error al intentar restaurar el cliente \n {$th->getMessage()}");
        }
    }
}
