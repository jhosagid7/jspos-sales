<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Services\VpsSyncService;

class SyncVpsOrdersCommand extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected $signature = 'vps:sync {--push-catalog : Subir catálogo al VPS} {--push-images : Subir imágenes de productos al VPS} {--push-customers : Subir clientes al VPS} {--push-admins : Subir administradores al VPS} {--push-sellers : Subir vendedores (foráneos y de oficina) al VPS} {--push-invoices : Subir facturas, productos facturados y deudas al VPS} {--full-invoices : Forzar sincronización completa de facturas al VPS} {--push-payment-methods : Subir bancos, monedas y tasas al VPS} {--push-receipts : Subir comprobantes/captures de pagos al VPS} {--full-receipts : Forzar re-subida completa de captures de pagos al VPS} {--pull-payments : Descargar pagos en revisión enviados desde el portal web} {--pull-orders : Descargar pedidos pendientes}';

    /**
     * The console command description.
     */
    protected $description = 'Sincronizar catálogo, clientes, administradores, facturas, pagos y órdenes con el servidor VPS de pedidos';

    /**
     * Execute the console command.
     */
    public function handle(VpsSyncService $syncService): int
    {
        if (!$syncService->isConfigured()) {
            $this->line("Sincronización con portal web desactivada (VPS_SYNC_URL / VPS_SYNC_TOKEN no configurados).");
            return 0;
        }

        $this->info("Iniciando sincronización con VPS...");

        $pushCatalog = $this->option('push-catalog');
        $pushImages = $this->option('push-images');
        $pushCustomers = $this->option('push-customers');
        $pushAdmins = $this->option('push-admins');
        $pushSellers = $this->option('push-sellers');
        $pushInvoices = $this->option('push-invoices');
        $fullInvoices = (bool) $this->option('full-invoices');
        $pushPaymentMethods = $this->option('push-payment-methods');
        $pushReceipts = $this->option('push-receipts');
        $fullReceipts = (bool) $this->option('full-receipts');
        $pullPayments = $this->option('pull-payments');
        $pullOrders = $this->option('pull-orders');

        $runAll = !$pushCatalog
            && !$pushImages
            && !$pushCustomers
            && !$pushAdmins
            && !$pushSellers
            && !$pushInvoices
            && !$fullInvoices
            && !$pushPaymentMethods
            && !$pushReceipts
            && !$fullReceipts
            && !$pullPayments
            && !$pullOrders;

        if ($runAll || $pushCatalog) {
            $this->line("1. Subiendo catálogo de productos...");
            $res = $syncService->pushCatalog();
            if ($res['success']) {
                $this->info("✓ Catálogo sincronizado (" . ($res['count'] ?? 0) . " productos).");
            } else {
                $this->error("✗ Error en catálogo: " . ($res['message'] ?? 'Desconocido'));
            }
        }

        if ($pushImages) {
            $this->line("1.1 Subiendo imágenes físicas de productos...");
            $res = $syncService->pushProductImages();
            if ($res['success']) {
                $this->info("✓ Imágenes subidas: " . ($res['uploaded'] ?? 0) . " (Omitidas: " . ($res['skipped'] ?? 0) . ", Fallidas: " . ($res['failed'] ?? 0) . ")");
            } else {
                $this->error("✗ Error en imágenes: " . ($res['message'] ?? 'Desconocido'));
            }
        }

        if ($runAll || $pushCustomers) {
            $this->line("2. Subiendo clientes y listas de precios...");
            $res = $syncService->pushCustomers();
            if ($res['success']) {
                $this->info("✓ Clientes sincronizados (" . ($res['count'] ?? 0) . " clientes).");
            } else {
                $this->error("✗ Error en clientes: " . ($res['message'] ?? 'Desconocido'));
            }
        }

        if ($runAll || $pushAdmins) {
            $this->line("3. Subiendo administradores de jspos-sales...");
            $res = $syncService->pushAdmins();
            if ($res['success']) {
                $this->info("✓ Administradores sincronizados (" . ($res['count'] ?? 0) . " usuarios).");
            } else {
                $this->error("✗ Error en administradores: " . ($res['message'] ?? 'Desconocido'));
            }
        }

        if ($runAll || $pushSellers) {
            $this->line("3.0.1 Subiendo vendedores (foráneos y de oficina)...");
            $res = $syncService->pushSellers();
            if ($res['success']) {
                $this->info("✓ Vendedores sincronizados (" . ($res['count'] ?? 0) . " usuarios).");
            } else {
                $this->error("✗ Error en vendedores: " . ($res['message'] ?? 'Desconocido'));
            }
        }

        if ($runAll || $pushInvoices || $fullInvoices) {
            $this->line("3.1 Subiendo facturas y estado de cuenta de clientes...");
            $res = $syncService->pushInvoices($fullInvoices);
            if ($res['success']) {
                $this->info("✓ Facturas sincronizadas (" . ($res['count'] ?? 0) . " facturas).");
            } else {
                $this->error("✗ Error en facturas: " . ($res['message'] ?? 'Desconocido'));
            }
        }

        if ($runAll || $pushPaymentMethods) {
            $this->line("3.2 Subiendo bancos, monedas y tasas al VPS...");
            $res = $syncService->pushPaymentMethods();
            if ($res['success']) {
                $this->info("✓ Métodos de pago sincronizados (" . ($res['banks'] ?? 0) . " bancos, " . ($res['currencies'] ?? 0) . " monedas).");
            } else {
                $this->error("✗ Error en métodos de pago: " . ($res['message'] ?? 'Desconocido'));
            }
        }

        if ($pushReceipts || $fullReceipts) {
            $this->line("3.3 Subiendo comprobantes/captures de pagos al VPS...");
            $res = $syncService->pushPaymentReceipts($fullReceipts);
            if ($res['success']) {
                $this->info("✓ Captures subidos: " . ($res['uploaded'] ?? 0) . " (Omitidos: " . ($res['skipped'] ?? 0) . ", Fallidos: " . ($res['failed'] ?? 0) . ")");
            } else {
                $this->error("✗ Error subiendo captures: " . ($res['message'] ?? 'Desconocido'));
            }
        }

        if ($runAll || $pullOrders) {
            $this->line("4. Descargando pedidos pendientes del VPS...");
            $res = $syncService->pullPendingOrders();
            if ($res['success']) {
                $this->info("✓ Pedidos descargados e ingresados: " . ($res['ingested_orders'] ?? 0));
            } else {
                $this->error("✗ Error descargando pedidos: " . ($res['message'] ?? 'Desconocido'));
            }
        }

        if ($runAll || $pullPayments) {
            $this->line("4.1 Descargando pagos en revisión del VPS...");
            $res = $syncService->pullPendingPayments();
            if ($res['success']) {
                $this->info("✓ Pagos en revisión descargados: " . ($res['ingested_payments'] ?? 0) . " (Rechazados: " . ($res['rejected_payments'] ?? 0) . ")");
            } else {
                $this->error("✗ Error descargando pagos: " . ($res['message'] ?? 'Desconocido'));
            }
        }

        $this->info("Sincronización finalizada.");
        return 0;
    }
}
