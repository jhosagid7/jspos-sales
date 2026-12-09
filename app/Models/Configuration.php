<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Configuration extends Model
{
    use HasFactory;

    protected $table = 'configurations';

    protected $fillable = [
        'plan_type',
        'addon_modules',
        'enable_workshop',
        'enable_forma_libre',
        'forma_libre_template',
        'business_name',
        'seller_assignment_mode',
        'commission_calculation_mode',
        'default_label_template',
        'address',
        'city',
        'phone',
        'taxpayer_id',
        'vat',
        'decimals',
        'printer_name',
        'leyend',
        'global_commission_1_threshold',
        'global_commission_1_percentage',
        'global_commission_2_threshold',
        'global_commission_2_percentage',
        'website',
        'auto_select_default_customer',
        'credit_days',
        'credit_purchase_days',
        'confirmation_code',
        'invoice_sequence',
        'order_sequence',
        'global_commission_1_threshold',
        'global_commission_1_percentage',
        'global_commission_2_threshold',
        'global_commission_2_threshold',
        'global_commission_2_percentage',
        'logo',
        'default_warehouse_id',
        'multi_branch_warehouse_mode',
        'check_stock_reservation',
        'backup_emails',
        'purchasing_calculation_mode',
        'purchasing_coverage_days',
        'production_email_recipients',
        'bags_admin_email_recipients',
        'production_email_subject',
        'production_email_body',
        'soplados_email_recipients',
        'soplados_email_subject',
        'soplados_email_body',
        'is_network',
        'printer_user',
        'printer_user',
        'printer_password',
        'global_allow_credit',
        'global_credit_days',
        'portal_overdue_block_days',
        'portal_orders_enabled',
        'global_credit_limit',
        'global_usd_payment_discount',
        'global_usd_payment_discount_tag',
        'license_notification_email',
        'license_request_email',
        'license_request_phone',
        'bcv_rate',
        'binance_rate',
        'binance_markup_points',
        'sales_view_mode',
        'enable_shared_cash_register',
        'require_cash_register_open',
        'price_list_show_info_block',
        'catalogue_show_prices',
        'catalogue_show_base_prices',
        'sales_edit_timeout',
        'soplados_warehouse_id',
        'bolsas_warehouse_id',
        'show_sync_bags_button',
        'production_materials_warehouse_id',
        'sequential_cut_off_date',
        'whatsapp_rate_groups',
        'whatsapp_closure_groups',
        'whatsapp_weekly_report_groups',
        'price_list_decimals',
        'email_rate_recipients',
        'email_closure_recipients',
        'email_weekly_report_recipients',
        'whatsapp_rate_users',
        'whatsapp_closure_users',
        'whatsapp_weekly_report_users',
        'whatsapp_soplados_shift_groups',
        'whatsapp_soplados_shift_users',
        'whatsapp_soplados_weekly_groups',
        'whatsapp_soplados_weekly_users',
        'whatsapp_bags_shift_groups',
        'whatsapp_bags_shift_users',
        'whatsapp_bags_admin_groups',
        'whatsapp_bags_admin_users',
        'email_soplados_weekly_recipients',
        'weekly_report_send_day',
        'weekly_report_send_hour',
        'email_credit_auth_recipients',
        'whatsapp_credit_auth_users',
        'email_edit_auth_recipients',
        'whatsapp_edit_auth_users',
        'email_delete_auth_recipients',
        'whatsapp_delete_auth_users',
        'treasury_cutoff_hour',
        'treasury_auto_close',
        'sales_show_rate_badge',
        'sales_show_commissions',
        'sales_show_freight',
        'sales_show_breakdown_freight',
        'sales_show_warehouse',
        'sales_show_driver',
        'sales_show_discount_percentage',
        'ticket_settings',
        'pdf_settings',
        'custom_labels',
        'gemini_api_key',
        'ai_settings',
        'multicurrency_enabled',
        'smtp_enabled',
        'smtp_host',
        'smtp_port',
        'smtp_encryption',
        'smtp_username',
        'smtp_password',
        'smtp_from_address',
        'smtp_from_name',
    ];

    protected $casts = [
        'enable_workshop' => 'boolean',
        'enable_forma_libre' => 'boolean',
        'multicurrency_enabled' => 'boolean',
        'ai_settings' => 'array',
        'custom_labels' => 'array',
        'pdf_settings' => 'array',
        'ticket_settings' => 'array',
        'addon_modules' => 'array',
        'local_overrides' => 'array',
        'backup_emails' => 'array',
        'production_email_recipients' => 'array',
        'bags_admin_email_recipients' => 'array',
        'soplados_email_recipients' => 'array',
        'is_network' => 'boolean',
        'enable_shared_cash_register' => 'boolean',
        'require_cash_register_open' => 'boolean',
        'price_list_show_info_block' => 'boolean',
        'catalogue_show_prices' => 'boolean',
        'catalogue_show_base_prices' => 'boolean',
        'whatsapp_rate_groups' => 'array',
        'whatsapp_closure_groups' => 'array',
        'whatsapp_weekly_report_groups' => 'array',
        'price_list_decimals' => 'integer',
        'email_rate_recipients' => 'array',
        'email_closure_recipients' => 'array',
        'email_weekly_report_recipients' => 'array',
        'whatsapp_rate_users' => 'array',
        'whatsapp_closure_users' => 'array',
        'whatsapp_weekly_report_users' => 'array',
        'whatsapp_soplados_shift_groups' => 'array',
        'whatsapp_soplados_shift_users' => 'array',
        'whatsapp_soplados_weekly_groups' => 'array',
        'whatsapp_soplados_weekly_users' => 'array',
        'whatsapp_bags_shift_groups' => 'array',
        'whatsapp_bags_shift_users' => 'array',
        'whatsapp_bags_admin_groups' => 'array',
        'whatsapp_bags_admin_users' => 'array',
        'email_soplados_weekly_recipients' => 'array',
        'email_credit_auth_recipients' => 'array',
        'whatsapp_credit_auth_users' => 'array',
        'email_edit_auth_recipients' => 'array',
        'whatsapp_edit_auth_users' => 'array',
        'email_delete_auth_recipients' => 'array',
        'whatsapp_delete_auth_users' => 'array',
        'weekly_report_send_day' => 'integer',
        'treasury_auto_close' => 'boolean',
        'sales_show_rate_badge' => 'boolean',
        'sales_show_commissions' => 'boolean',
        'sales_show_freight' => 'boolean',
        'sales_show_breakdown_freight' => 'boolean',
        'sales_show_warehouse' => 'boolean',
        'sales_show_driver' => 'boolean',
        'sales_show_discount_percentage' => 'boolean',
        'show_sync_bags_button' => 'boolean',
        'multi_branch_warehouse_mode' => 'boolean',
        'portal_overdue_block_days' => 'integer',
        'portal_orders_enabled' => 'boolean',
        'smtp_enabled' => 'boolean',
        'smtp_port' => 'integer',
    ];

    public function defaultWarehouse()
    {
        return $this->belongsTo(Warehouse::class, 'default_warehouse_id');
    }

    /**
     * Comprueba si la suscripción actual cumple o supera el plan requerido.
     * Ejemplo: si el plan requerido es 'pro', y la empresa tiene 'premium', retorna true.
     */
    public function hasPlan($plan)
    {
        $hierarchy = ['basic' => 1, 'pro' => 2, 'premium' => 3];
        $currentPlanLevel = $hierarchy[$this->plan_type ?? 'premium'] ?? 3;
        $requiredPlanLevel = $hierarchy[$plan] ?? 1;
        
        return $currentPlanLevel >= $requiredPlanLevel;
    }

    /**
     * Comprueba si un módulo adicional a la carta está activo.
     * Evalúa primero local_overrides.
     */
    public function hasAddon($addon)
    {
        // 1. Verificar si hay un override local que force habilitar o deshabilitar
        if (!empty($this->local_overrides) && isset($this->local_overrides[$addon])) {
            return (bool) $this->local_overrides[$addon];
        }

        // 1.02 Caso especial Taller Automotriz (Workshop)
        if ($addon === 'workshop' || $addon === 'module_workshop') {
            return (bool) ($this->enable_workshop ?? false);
        }

        // 1.05 Verificar si está en el array addon_modules
        if (is_array($this->addon_modules) && in_array($addon, $this->addon_modules)) {
            return true;
        }

        // 1.1 Verificar si existe como columna directa en la tabla configurations
        if (array_key_exists($addon, $this->attributes) && $this->attributes[$addon] !== null) {
            return (bool) $this->attributes[$addon];
        }

        // 2. Si no hay override, validar lo que diga la licencia
        // Los modulos estan dentro de la data de la licencia, no en addon_modules de DB
        $licenseModules = config('tenant.modules');
        if ($licenseModules === null) {
            // Si por alguna razón no pasó por el middleware, lo leemos directo
            $status = app(\App\Services\LicenseService::class)->checkLicense();
            $licenseModules = $status['modules'] ?? [];
        }
        
        return in_array($addon, $licenseModules);
    }

    /**
     * Retorna la estructura de configuración por defecto para todos los tickets térmicos.
     */
    public static function getDefaultTicketSettings(): array
    {
        return [
            'sales' => [
                'auto_print' => true,
                'show_company_data' => true,
                'show_sale_condition' => true,
                'show_items_header' => true,
                'show_customer' => true,
                'show_subtotal' => true,
                'show_tax' => true,
                'show_cash_change' => true,
                'show_footer_message' => true,
                'show_website' => true,
                'show_qr' => true,
            ],
            'orders' => [
                'show_company_data' => true,
                'show_items_header' => true,
                'show_customer' => true,
                'show_subtotal' => true,
                'show_tax' => true,
                'show_cash_change' => true,
                'show_footer_message' => true,
                'show_website' => true,
                'show_qr' => true,
            ],
            'payments' => [
                'show_company_data' => true,
                'show_debt' => true,
                'show_footer_message' => true,
            ],
            'payables' => [
                'show_company_data' => true,
                'show_debt' => true,
            ],
            'cash_count' => [
                'show_company_data' => true,
                'show_sales_breakdown' => true,
                'show_payments_breakdown' => true,
                'show_wallet' => true,
            ],
            'payment_history' => [
                'show_company_data' => true,
                'show_returns' => true,
                'show_due_alert' => true,
            ],
            'internal' => [
                'show_header' => true,
                'show_charges_breakdown' => true,
            ],
            'seller_grouped' => [
                'show_company_data' => true,
            ],
        ];
    }

    /**
     * Obtiene el valor booleano de una opción de ticket específica.
     */
    public function getTicketSetting(string $ticketType, string $key, bool $default = true): bool
    {
        $settings = $this->ticket_settings;
        if (is_string($settings)) {
            $settings = json_decode($settings, true);
        }
        if (is_array($settings) && isset($settings[$ticketType][$key])) {
            return (bool) $settings[$ticketType][$key];
        }
        return $default;
    }

    /**
     * Retorna la estructura de configuración por defecto para todos los documentos PDF.
     */
    public static function getDefaultPdfSettings(): array
    {
        return [
            'sales_paid' => [
                'show_logo' => true,
                'show_company_data' => true,
                'show_seller_data' => true,
                'show_seller_banks' => true,
                'show_subtotal' => true,
                'show_tax' => true,
                'show_signature_box' => true,
                'show_amount_in_words' => true,
                'show_notes' => true,
                'show_qr' => true,
                'show_footer_code' => true,
            ],
            'sales_credit' => [
                'show_logo' => true,
                'show_company_data' => true,
                'show_seller_data' => true,
                'show_seller_banks' => true,
                'show_subtotal' => true,
                'show_tax' => true,
                'show_signature_box' => true,
                'show_amount_in_words' => true,
                'show_notes' => true,
                'show_qr' => true,
                'show_footer_code' => true,
            ],
            'orders' => [
                'show_logo' => true,
                'show_company_data' => true,
                'show_seller_data' => true,
                'show_seller_banks' => true,
                'show_subtotal' => true,
                'show_tax' => true,
                'show_signature_box' => true,
                'show_amount_in_words' => true,
                'show_notes' => true,
                'show_qr' => true,
                'show_footer_code' => true,
            ],
            'purchase_orders' => [
                'show_logo' => true,
                'show_company_data' => true,
                'show_subtotal' => true,
                'show_tax' => true,
                'show_signature_box' => true,
                'show_amount_in_words' => true,
                'show_notes' => true,
                'show_footer_code' => true,
            ],
            'debit_notes' => [
                'show_logo' => true,
                'show_company_data' => true,
                'show_subtotal' => true,
                'show_tax' => true,
                'show_signature_box' => true,
                'show_amount_in_words' => true,
                'show_notes' => true,
                'show_footer_code' => true,
            ],
            'reports' => [
                'show_logo' => true,
                'show_company_data' => true,
                'show_footer_timestamp' => true,
            ],
        ];
    }

    /**
     * Obtiene el valor booleano de una opción de PDF específica.
     */
    public function getPdfSetting(string $pdfType, string $key, bool $default = true): bool
    {
        $settings = $this->pdf_settings;
        if (is_string($settings)) {
            $settings = json_decode($settings, true);
        }
        if (is_array($settings) && isset($settings[$pdfType][$key])) {
            return (bool) $settings[$pdfType][$key];
        }
        return $default;
    }

    /**
     * Obtiene una etiqueta de terminología personalizada según la configuración regional.
     */
    public function getCustomLabel(string $key, ?string $default = null): string
    {
        $labels = is_array($this->custom_labels) ? $this->custom_labels : (json_decode($this->custom_labels, true) ?? []);

        // Presets: warehouse_term ('deposito' [default], 'bodega', 'almacen')
        $warehousePreset = $labels['warehouse_term'] ?? 'deposito';
        // Presets: partner_term ('socio' [default], 'proveedor', 'aliado')
        $partnerPreset = $labels['partner_term'] ?? 'socio';

        $terms = [
            'deposito' => [
                'warehouse' => 'Depósito',
                'warehouses' => 'Depósitos',
                'warehouse_lower' => 'depósito',
                'warehouses_lower' => 'depósitos',
                'warehouse_of' => 'del depósito',
                'warehouses_of' => 'de los depósitos',
            ],
            'bodega' => [
                'warehouse' => 'Bodega',
                'warehouses' => 'Bodegas',
                'warehouse_lower' => 'bodega',
                'warehouses_lower' => 'bodegas',
                'warehouse_of' => 'de la bodega',
                'warehouses_of' => 'de las bodegas',
            ],
            'almacen' => [
                'warehouse' => 'Almacén',
                'warehouses' => 'Almacenes',
                'warehouse_lower' => 'almacén',
                'warehouses_lower' => 'almacenes',
                'warehouse_of' => 'del almacén',
                'warehouses_of' => 'de los almacenes',
            ],
            'socio' => [
                'partner' => 'Socio',
                'partners' => 'Socios',
                'partner_lower' => 'socio',
                'partners_lower' => 'socios',
                'partner_of' => 'del socio',
                'partners_of' => 'de los socios',
            ],
            'proveedor' => [
                'partner' => 'Proveedor',
                'partners' => 'Proveedores',
                'partner_lower' => 'proveedor',
                'partners_lower' => 'proveedores',
                'partner_of' => 'del proveedor',
                'partners_of' => 'de los proveedores',
            ],
            'aliado' => [
                'partner' => 'Aliado',
                'partners' => 'Aliados',
                'partner_lower' => 'aliado',
                'partners_lower' => 'aliados',
                'partner_of' => 'del aliado',
                'partners_of' => 'de los aliados',
            ],
        ];

        // Specific custom overrides take precedence if defined
        if (!empty($labels[$key])) {
            return (string)$labels[$key];
        }

        // Check configured warehouse preset
        if (isset($terms[$warehousePreset][$key])) {
            return $terms[$warehousePreset][$key];
        }

        // Check configured partner preset
        if (isset($terms[$partnerPreset][$key])) {
            return $terms[$partnerPreset][$key];
        }

        // Fallback to default presets
        if (isset($terms['deposito'][$key])) {
            return $terms['deposito'][$key];
        }
        if (isset($terms['socio'][$key])) {
            return $terms['socio'][$key];
        }

        return $default ?? $key;
    }

    public function isMulticurrency(): bool
    {
        return (bool) ($this->multicurrency_enabled ?? true);
    }
}
