<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Services\VpsSyncService;

class SyncVpsOrdersCommand extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected $signature = 'vps:sync {--push-catalog : Subir catálogo al VPS} {--push-images : Subir imágenes de productos al VPS} {--push-customers : Subir clientes al VPS} {--push-admins : Subir administradores al VPS} {--push-sellers : Subir vendedores (foráneos y de oficina) al VPS} {--push-invoices : Subir facturas, productos facturados y deudas al VPS} {--full-invoices : Forzar sincronización completa de facturas al VPS} {--pull-orders : Descargar pedidos pendientes}';

    /**
     * The console command description.
     */
    protected $description = 'Sincronizar catálogo, clientes, administradores, facturas y órdenes con el servidor VPS de pedidos';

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
        $pullOrders = $this->option('pull-orders');

        $runAll = !$pushCatalog && !$pushImages && !$pushCustomers && !$pushAdmins && !$pushSellers && !$pushInvoices && !$fullInvoices && !$pullOrders;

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

        if ($runAll || $pullOrders) {
            $this->line("4. Descargando pedidos pendientes del VPS...");
            $res = $syncService->pullPendingOrders();
            if ($res['success']) {
                $this->info("✓ Pedidos descargados e ingresados: " . ($res['ingested_orders'] ?? 0));
            } else {
                $this->error("✗ Error descargando pedidos: " . ($res['message'] ?? 'Desconocido'));
            }
        }

        $this->info("Sincronización finalizada.");
        return 0;
    }
}
