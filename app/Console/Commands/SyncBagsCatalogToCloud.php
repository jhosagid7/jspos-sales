<?php

namespace App\Console\Commands;

use App\Services\BagCatalogSyncService;
use Illuminate\Console\Command;

class SyncBagsCatalogToCloud extends Command
{
    protected $signature = 'bolsas:sync-catalog
        {--push : Enviar productos de fábrica desde JSPOS hacia JSBolsas Pro}
        {--pull : Descargar productos nuevos o modificados desde JSBolsas Pro hacia JSPOS}
        {--full : Forzar descarga completa sin cursor incremental al hacer pull}';

    protected $description = 'Sincroniza bidireccionalmente identidad y etiquetado de productos entre JSPOS y JSBolsas Pro';

    public function handle(): int
    {
        if (!BagCatalogSyncService::isEnabled()) {
            $this->line('Sincronización con JSBolsas Pro desactivada (BOLSAS_SYNC_URL / BOLSAS_SYNC_TOKEN no configurados).');
            return self::SUCCESS;
        }

        $doPush = (bool) $this->option('push');
        $doPull = (bool) $this->option('pull');
        $fullPull = (bool) $this->option('full');

        if (!$doPush && !$doPull) {
            $doPush = true;
            $doPull = true;
        }

        $hasError = false;

        if ($doPush) {
            $this->info('Enviando productos de fábrica hacia JSBolsas Pro...');
            $pushRes = BagCatalogSyncService::pushAll();
            if ($pushRes['success'] ?? false) {
                $this->info("✓ {$pushRes['message']}");
            } else {
                $this->error("✗ {$pushRes['message']}");
                $hasError = true;
            }
        }

        if ($doPull) {
            $this->info('Consultando productos nuevos o actualizados en JSBolsas Pro...');
            $pullRes = BagCatalogSyncService::pullProducts($fullPull);
            if ($pullRes['success'] ?? false) {
                $this->info("✓ {$pullRes['message']}");
            } else {
                $this->error("✗ {$pullRes['message']}");
                $hasError = true;
            }
        }

        return $hasError ? self::FAILURE : self::SUCCESS;
    }
}
