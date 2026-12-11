<?php

namespace App\Services;

use App\Models\BankReconciliationBatch;
use App\Models\BankReconciliationItem;
use App\Models\BankRecord;
use App\Models\Customer;
use App\Models\Sale;
use App\Models\UsdtRecord;
use App\Models\ZelleRecord;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class BankReconciliationService
{
    public function __construct(
        protected BankStatementParserService $parser
    ) {}

    /**
     * Procesa un PDF bancario, extrae los créditos (abonos) y los concilia 1-a-1 contra el POS.
     */
    public function reconcilePdf(
        string $pdfPath,
        string $accountType,
        ?int $bankId,
        string $accountLabel,
        string $currencyCode,
        string $fileName,
        string $forcedParser = 'auto',
        ?int $userId = null
    ): BankReconciliationBatch {
        $parsed = $this->parser->parsePdf($pdfPath, $accountType, $forcedParser);
        $transactions = $parsed['transactions'] ?? [];

        if (empty($transactions)) {
            throw new \RuntimeException(
                'No se encontraron movimientos de ingreso (créditos/abonos) en el PDF. '
                . 'Verifica que seleccionaste el archivo correcto o intenta con el motor "Gemini IA".'
            );
        }

        $periodStart = $parsed['period_start'] ?? null;
        $periodEnd = $parsed['period_end'] ?? null;

        // 1. Calcular hashes determinísticos con contador de ocurrencia (soporta 2 pagos idénticos el mismo día)
        $occurrenceCounter = [];
        $preparedTx = [];
        foreach ($transactions as $tx) {
            $date = $tx['date'];
            $amount = round((float) $tx['amount'], 2);
            $refNorm = $this->normalizeDigits($tx['reference'] ?? '');
            $senderNorm = mb_strtolower(trim((string) ($tx['sender_name'] ?? '')));
            $baseKey = implode('|', [
                $accountType,
                (string) ($bankId ?? 0),
                $date,
                number_format($amount, 2, '.', ''),
                $refNorm,
                $senderNorm,
            ]);
            $occurrenceCounter[$baseKey] = ($occurrenceCounter[$baseKey] ?? 0) + 1;
            $lineHash = hash('sha256', $baseKey . '#' . $occurrenceCounter[$baseKey]);

            $preparedTx[] = array_merge($tx, [
                'amount' => $amount,
                'line_hash' => $lineHash,
            ]);
        }

        // 2. Verificar líneas ya conciliadas previamente en lotes anteriores (para evitar duplicados en PDFs solapados)
        $hashes = array_column($preparedTx, 'line_hash');
        $previouslyReconciledByHash = BankReconciliationItem::query()
            ->whereIn('line_hash', $hashes)
            ->where('status', 'reconciled')
            ->whereHas('batch', function ($q) use ($accountType, $bankId) {
                $q->where('account_type', $accountType);
                if ($accountType === 'bank') {
                    $q->where('bank_id', $bankId);
                }
            })
            ->get()
            ->keyBy('line_hash');

        // 3. Cargar IDs de registros POS ya consumidos por lotes anteriores (1-a-1 y 1-a-N)
        $recordType = $this->getRecordTypeForAccount($accountType);
        $alreadyConsumedIds = array_fill_keys(
            $this->collectMatchedIds(
                BankReconciliationItem::query()
                    ->where('matched_record_type', $recordType)
                    ->where('status', 'reconciled')
                    ->get(['matched_record_id', 'matched_record_ids'])
            ),
            true
        );

        // 4. Cargar registros POS candidatos en el rango [periodStart - 2d, periodEnd + 2d]
        $candidates = $this->loadCandidatePosRecords($accountType, $bankId, $periodStart, $periodEnd);
        $enrichedPos = $this->enrichPosRecords($accountType, $candidates);

        // Separar líneas nuevas vs. líneas ya conciliadas anteriormente
        $usedPosIds = $alreadyConsumedIds;
        $matchResults = [];

        foreach ($preparedTx as $idx => $tx) {
            $hash = $tx['line_hash'];
            if ($previouslyReconciledByHash->has($hash)) {
                $prev = $previouslyReconciledByHash->get($hash);
                $prevIds = $prev->getAllMatchedIds();
                $matchResults[$idx] = [
                    'status' => 'reconciled',
                    'match_confidence' => 'exact',
                    'matched_record_type' => $prev->matched_record_type,
                    'matched_record_id' => $prev->matched_record_id,
                    'matched_record_ids' => !empty($prevIds) ? $prevIds : null,
                    'matched_summary' => $prev->matched_summary
                        ? (str_starts_with($prev->matched_summary, '[Lote previo]') ? $prev->matched_summary : '[Lote previo] ' . $prev->matched_summary)
                        : '[Lote previo] Ya conciliado',
                    'reconciled_by' => $prev->reconciled_by,
                    'reconciled_at' => $prev->reconciled_at ?? now(),
                ];
                foreach ($prevIds as $pid) {
                    $usedPosIds[$pid] = true;
                }
            }
        }

        // 5A. PASADA 1A: Coincidencias Exactas 1-a-1
        foreach ($preparedTx as $idx => $tx) {
            if (isset($matchResults[$idx])) {
                continue;
            }

            $bestCandidate = $this->findBestExactMatch($accountType, $tx, $enrichedPos, $usedPosIds);
            if ($bestCandidate !== null) {
                $usedPosIds[$bestCandidate['id']] = true;
                $matchResults[$idx] = [
                    'status' => 'reconciled',
                    'match_confidence' => 'exact',
                    'matched_record_type' => $recordType,
                    'matched_record_id' => $bestCandidate['id'],
                    'matched_record_ids' => [$bestCandidate['id']],
                    'matched_summary' => $bestCandidate['summary'],
                    'reconciled_by' => $userId,
                    'reconciled_at' => now(),
                ];
            }
        }

        // 5B. PASADA 1B: Coincidencias Exactas Multi-Factura (1 transferencia PDF = N registros POS con misma ref/cliente cuya suma coincide)
        foreach ($preparedTx as $idx => $tx) {
            if (isset($matchResults[$idx])) {
                continue;
            }

            $group = $this->findBestMultiExactMatch($accountType, $tx, $enrichedPos, $usedPosIds);
            if (!empty($group)) {
                $groupIds = [];
                foreach ($group as $cand) {
                    $usedPosIds[$cand['id']] = true;
                    $groupIds[] = $cand['id'];
                }
                $matchResults[$idx] = [
                    'status' => 'reconciled',
                    'match_confidence' => 'exact',
                    'matched_record_type' => $recordType,
                    'matched_record_id' => $groupIds[0],
                    'matched_record_ids' => $groupIds,
                    'matched_summary' => $this->buildMultiSummary($group),
                    'reconciled_by' => $userId,
                    'reconciled_at' => now(),
                ];
            }
        }

        // 6. PASADA 2A y 2B: Coincidencias Sugeridas (2A: monto exacto + fecha cercana; 2B: misma referencia con diferencia de monto)
        foreach ($preparedTx as $idx => $tx) {
            if (isset($matchResults[$idx])) {
                continue;
            }

            $bestSuggested = $this->findBestSuggestedMatch($accountType, $tx, $enrichedPos, $usedPosIds);
            if ($bestSuggested !== null) {
                $usedPosIds[$bestSuggested['id']] = true;
                $matchResults[$idx] = [
                    'status' => 'suggested',
                    'match_confidence' => 'suggested',
                    'matched_record_type' => $recordType,
                    'matched_record_id' => $bestSuggested['id'],
                    'matched_record_ids' => [$bestSuggested['id']],
                    'matched_summary' => $bestSuggested['summary'],
                    'reconciled_by' => null,
                    'reconciled_at' => null,
                ];
                continue;
            }

            // Pasada 2B: Referencia coincide pero el monto difiere (pago parcial, sobrante, redondeo de tasa o error de tipeo)
            $refGroup = $this->findBestRefDiffSuggestedMatch($tx, $enrichedPos, $usedPosIds);
            if (!empty($refGroup)) {
                $groupIds = [];
                foreach ($refGroup as $cand) {
                    $usedPosIds[$cand['id']] = true;
                    $groupIds[] = $cand['id'];
                }
                $posSum = round(array_sum(array_column($refGroup, 'amount')), 2);
                $pdfAmt = round((float) $tx['amount'], 2);
                $diff = round($pdfAmt - $posSum, 2);
                $sign = $diff > 0 ? '+' : '';
                $baseSummary = count($refGroup) > 1
                    ? $this->buildMultiSummary($refGroup)
                    : $refGroup[0]['summary'];

                $diffLabel = sprintf(
                    '⚠️ Dif. monto: POS %s vs PDF %s (%s%s) · %s',
                    number_format($posSum, 2, ',', '.'),
                    number_format($pdfAmt, 2, ',', '.'),
                    $sign,
                    number_format($diff, 2, ',', '.'),
                    $baseSummary
                );

                $matchResults[$idx] = [
                    'status' => 'suggested',
                    'match_confidence' => 'suggested',
                    'matched_record_type' => $recordType,
                    'matched_record_id' => $groupIds[0],
                    'matched_record_ids' => $groupIds,
                    'matched_summary' => $diffLabel,
                    'reconciled_by' => null,
                    'reconciled_at' => null,
                ];
            } else {
                $matchResults[$idx] = [
                    'status' => 'unmatched',
                    'match_confidence' => 'none',
                    'matched_record_type' => null,
                    'matched_record_id' => null,
                    'matched_record_ids' => null,
                    'matched_summary' => null,
                    'reconciled_by' => null,
                    'reconciled_at' => null,
                ];
            }
        }

        // 7. Persistir lote e ítems en una transacción atómica
        return DB::transaction(function () use (
            $accountType,
            $bankId,
            $accountLabel,
            $currencyCode,
            $parsed,
            $fileName,
            $periodStart,
            $periodEnd,
            $userId,
            $preparedTx,
            $matchResults
        ) {
            $batch = BankReconciliationBatch::create([
                'account_type' => $accountType,
                'bank_id' => $accountType === 'bank' ? $bankId : null,
                'account_label' => $accountLabel,
                'currency_code' => $currencyCode,
                'parser_used' => $parsed['parser_used'] ?? 'unknown',
                'file_name' => $fileName,
                'period_start' => $periodStart,
                'period_end' => $periodEnd,
                'user_id' => $userId,
            ]);

            $now = now();
            $rowsToInsert = [];
            foreach ($preparedTx as $idx => $tx) {
                $match = $matchResults[$idx];
                $rowsToInsert[] = [
                    'batch_id' => $batch->id,
                    'line_hash' => $tx['line_hash'],
                    'transaction_date' => $tx['date'],
                    'reference' => $tx['reference'] ? mb_substr((string) $tx['reference'], 0, 100) : null,
                    'description' => $tx['description'] ? mb_substr((string) $tx['description'], 0, 255) : null,
                    'sender_name' => $tx['sender_name'] ? mb_substr((string) $tx['sender_name'], 0, 150) : null,
                    'amount' => $tx['amount'],
                    'status' => $match['status'],
                    'match_confidence' => $match['match_confidence'],
                    'matched_record_type' => $match['matched_record_type'],
                    'matched_record_id' => $match['matched_record_id'],
                    'matched_record_ids' => !empty($match['matched_record_ids']) ? json_encode($match['matched_record_ids']) : null,
                    'matched_summary' => $match['matched_summary'] ? mb_substr((string) $match['matched_summary'], 0, 255) : null,
                    'reconciled_by' => $match['reconciled_by'],
                    'reconciled_at' => $match['reconciled_at'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            foreach (array_chunk($rowsToInsert, 250) as $chunk) {
                BankReconciliationItem::insert($chunk);
            }

            $batch->recalculateTotals();

            return $batch->fresh();
        });
    }

    /**
     * Auditoría Inversa: Registros que SÍ están cargados en el POS en ese período y cuenta,
     * pero NO aparecieron en el PDF bancario (posible pago mal cargado, banco equivocado o capture falso).
     */
    public function getUnmatchedPosRecords(BankReconciliationBatch $batch): Collection
    {
        if (!$batch->period_start || !$batch->period_end) {
            return collect();
        }

        $recordType = $this->getRecordTypeForAccount($batch->account_type);

        // Excluir todos los IDs conciliados en cualquier lote o sugeridos en este lote (1-a-1 y 1-a-N)
        $matchedIds = $this->collectMatchedIds(
            BankReconciliationItem::query()
                ->where('matched_record_type', $recordType)
                ->where(function ($q) use ($batch) {
                    $q->where('status', 'reconciled')
                        ->orWhere(function ($q2) use ($batch) {
                            $q2->where('batch_id', $batch->id)->where('status', 'suggested');
                        });
                })
                ->get(['matched_record_id', 'matched_record_ids'])
        );

        $start = $batch->period_start->toDateString();
        $end = $batch->period_end->toDateString();

        if ($batch->account_type === 'bank') {
            $records = BankRecord::query()
                ->where('bank_id', $batch->bank_id)
                ->whereBetween('payment_date', [$start, $end])
                ->when(!empty($matchedIds), fn ($q) => $q->whereNotIn('id', $matchedIds))
                ->orderByDesc('payment_date')
                ->orderByDesc('id')
                ->get();
        } elseif ($batch->account_type === 'zelle') {
            $records = ZelleRecord::query()
                ->whereBetween('zelle_date', [$start, $end])
                ->when(!empty($matchedIds), fn ($q) => $q->whereNotIn('id', $matchedIds))
                ->orderByDesc('zelle_date')
                ->orderByDesc('id')
                ->get();
        } else {
            $records = UsdtRecord::query()
                ->whereBetween('usdt_date', [$start, $end])
                ->when(!empty($matchedIds), fn ($q) => $q->whereNotIn('id', $matchedIds))
                ->orderByDesc('usdt_date')
                ->orderByDesc('id')
                ->get();
        }

        return collect($this->enrichPosRecords($batch->account_type, $records));
    }

    /**
     * Confirma una coincidencia sugerida. Opcionalmente rellena referencias `SIN-REF-*` en bank_records.
     */
    public function confirmSuggestion(int $itemId, bool $backfillSinRef = true, ?int $userId = null): BankReconciliationItem
    {
        $item = BankReconciliationItem::with('batch')->findOrFail($itemId);

        if (!$item->matched_record_id || !$item->matched_record_type) {
            throw new \RuntimeException('Este movimiento no tiene un pago sugerido asociado.');
        }

        DB::transaction(function () use ($item, $backfillSinRef, $userId) {
            if (
                $backfillSinRef
                && $item->matched_record_type === 'bank_record'
                && !empty($item->reference)
            ) {
                $bankRecord = BankRecord::find($item->matched_record_id);
                if ($bankRecord && str_starts_with(strtoupper((string) $bankRecord->reference), 'SIN-REF')) {
                    BankRecord::where('id', $bankRecord->id)->update([
                        'reference' => mb_substr($item->reference, 0, 100),
                    ]);
                }
            }

            $item->update([
                'status' => 'reconciled',
                'match_confidence' => 'manual',
                'reconciled_by' => $userId,
                'reconciled_at' => now(),
            ]);

            $item->batch->recalculateTotals();
        });

        return $item->fresh();
    }

    /**
     * Confirma TODAS las coincidencias sugeridas de monto exacto en un solo clic.
     * Por seguridad contable, omite las que tienen alerta `⚠️ Dif. monto` para revisión individual.
     */
    public function confirmAllSuggestions(int $batchId, bool $backfillSinRef = true, ?int $userId = null): int
    {
        $items = BankReconciliationItem::query()
            ->where('batch_id', $batchId)
            ->where('status', 'suggested')
            ->whereNotNull('matched_record_id')
            ->get();

        $count = 0;
        foreach ($items as $item) {
            if (str_starts_with((string) $item->matched_summary, '⚠️ Dif. monto')) {
                continue;
            }
            $this->confirmSuggestion($item->id, $backfillSinRef, $userId);
            $count++;
        }

        return $count;
    }

    /**
     * Vincula manualmente un movimiento del PDF con uno o varios registros del POS.
     */
    public function manualMatch(int $itemId, string $recordType, int $recordId, bool $backfillSinRef = true, ?int $userId = null): BankReconciliationItem
    {
        return $this->manualMatchMultiple($itemId, $recordType, [$recordId], $backfillSinRef, $userId);
    }

    /**
     * Vincula manualmente un movimiento del PDF con 1 o N registros del POS (soporta pagos divididos en varias facturas).
     */
    public function manualMatchMultiple(int $itemId, string $recordType, array $recordIds, bool $backfillSinRef = true, ?int $userId = null): BankReconciliationItem
    {
        $recordIds = array_values(array_unique(array_filter(array_map('intval', $recordIds))));
        if (empty($recordIds)) {
            throw new \InvalidArgumentException('Debes seleccionar al menos un registro del POS.');
        }

        $item = BankReconciliationItem::with('batch')->findOrFail($itemId);

        $records = match ($recordType) {
            'bank_record' => BankRecord::whereIn('id', $recordIds)->get(),
            'zelle_record' => ZelleRecord::whereIn('id', $recordIds)->get(),
            'usdt_record' => UsdtRecord::whereIn('id', $recordIds)->get(),
            default => throw new \InvalidArgumentException("Tipo de registro no soportado: {$recordType}"),
        };

        if ($records->isEmpty()) {
            throw new \RuntimeException('No se encontraron los registros POS seleccionados.');
        }

        $enriched = $this->enrichPosRecords($item->batch->account_type, $records);
        $summary = count($enriched) > 1
            ? $this->buildMultiSummary($enriched)
            : ($enriched[0]['summary'] ?? 'Registro #' . $recordIds[0]);

        DB::transaction(function () use ($item, $recordType, $recordIds, $summary, $backfillSinRef, $userId) {
            if ($backfillSinRef && $recordType === 'bank_record' && !empty($item->reference)) {
                $bankRecords = BankRecord::whereIn('id', $recordIds)->get();
                foreach ($bankRecords as $br) {
                    if (str_starts_with(strtoupper((string) $br->reference), 'SIN-REF')) {
                        BankRecord::where('id', $br->id)->update([
                            'reference' => mb_substr($item->reference, 0, 100),
                        ]);
                    }
                }
            }

            $item->update([
                'status' => 'reconciled',
                'match_confidence' => 'manual',
                'matched_record_type' => $recordType,
                'matched_record_id' => $recordIds[0],
                'matched_record_ids' => $recordIds,
                'matched_summary' => mb_substr($summary, 0, 255),
                'reconciled_by' => $userId,
                'reconciled_at' => now(),
            ]);

            $item->batch->recalculateTotals();
        });

        return $item->fresh();
    }

    /**
     * Reasigna un registro bancario del POS que fue cargado en el banco equivocado
     * (ej. Mercantil Personal vs Mercantil Jurídica) y recalcula el saldo de ambos bancos.
     */
    public function reassignBankRecord(int $bankRecordId, int $newBankId): BankRecord
    {
        $record = BankRecord::findOrFail($bankRecordId);
        $oldBankId = (int) $record->bank_id;

        if ($oldBankId === $newBankId) {
            return $record;
        }

        DB::transaction(function () use ($record, $oldBankId, $newBankId) {
            $record->bank_id = $newBankId;
            $record->save(); // booted::saved recalcula $newBankId
            if ($oldBankId > 0) {
                BankTreasuryService::recalculateBalance($oldBankId);
            }
        });

        return $record->fresh();
    }

    /**
     * Desvincula un movimiento conciliado o sugerido y lo devuelve a "Pendiente por Registrar".
     */
    public function unmatchItem(int $itemId): BankReconciliationItem
    {
        $item = BankReconciliationItem::with('batch')->findOrFail($itemId);

        DB::transaction(function () use ($item) {
            $item->update([
                'status' => 'unmatched',
                'match_confidence' => 'none',
                'matched_record_type' => null,
                'matched_record_id' => null,
                'matched_record_ids' => null,
                'matched_summary' => null,
                'reconciled_by' => null,
                'reconciled_at' => null,
            ]);

            $item->batch->recalculateTotals();
        });

        return $item->fresh();
    }

    /**
     * Marca un movimiento del PDF como "Ignorado" (ej. transferencia entre cuentas propias, interés bancario).
     */
    public function ignoreItem(int $itemId): BankReconciliationItem
    {
        $item = BankReconciliationItem::with('batch')->findOrFail($itemId);

        DB::transaction(function () use ($item) {
            $item->update([
                'status' => 'ignored',
                'match_confidence' => 'none',
                'matched_record_type' => null,
                'matched_record_id' => null,
                'matched_record_ids' => null,
                'matched_summary' => null,
                'reconciled_by' => null,
                'reconciled_at' => null,
            ]);

            $item->batch->recalculateTotals();
        });

        return $item->fresh();
    }

    /**
     * Restaura un movimiento ignorado a "Pendiente por Registrar".
     */
    public function restoreItem(int $itemId): BankReconciliationItem
    {
        return $this->unmatchItem($itemId);
    }

    /**
     * Busca registros POS candidatos para vinculación manual (±15 días o por búsqueda).
     */
    public function getCandidatePosRecordsForManualMatch(BankReconciliationItem $item, ?string $search = null): Collection
    {
        $batch = $item->batch;
        $recordType = $this->getRecordTypeForAccount($batch->account_type);

        $alreadyMatchedIds = $this->collectMatchedIds(
            BankReconciliationItem::query()
                ->where('matched_record_type', $recordType)
                ->where('status', 'reconciled')
                ->get(['matched_record_id', 'matched_record_ids'])
        );

        $txDate = $item->transaction_date ? Carbon::parse($item->transaction_date) : now();
        $start = $txDate->copy()->subDays(15)->toDateString();
        $end = $txDate->copy()->addDays(15)->toDateString();

        $search = trim((string) $search);

        if ($batch->account_type === 'bank') {
            $query = BankRecord::query()
                ->where('bank_id', $batch->bank_id)
                ->when(!empty($alreadyMatchedIds), fn ($q) => $q->whereNotIn('id', $alreadyMatchedIds));

            if ($search !== '') {
                $query->where(function ($q) use ($search) {
                    $q->where('reference', 'like', "%{$search}%")
                        ->orWhere('note', 'like', "%{$search}%")
                        ->orWhere('amount', 'like', "%{$search}%");
                });
            } else {
                $query->whereBetween('payment_date', [$start, $end]);
            }

            $records = $query->orderByRaw('ABS(amount - ?) ASC', [(float) $item->amount])
                ->limit(25)
                ->get();
        } elseif ($batch->account_type === 'zelle') {
            $query = ZelleRecord::query()
                ->when(!empty($alreadyMatchedIds), fn ($q) => $q->whereNotIn('id', $alreadyMatchedIds));

            if ($search !== '') {
                $query->where(function ($q) use ($search) {
                    $q->where('sender_name', 'like', "%{$search}%")
                        ->orWhere('reference', 'like', "%{$search}%")
                        ->orWhere('amount', 'like', "%{$search}%");
                });
            } else {
                $query->whereBetween('zelle_date', [$start, $end]);
            }

            $records = $query->orderByRaw('ABS(amount - ?) ASC', [(float) $item->amount])
                ->limit(25)
                ->get();
        } else {
            $query = UsdtRecord::query()
                ->when(!empty($alreadyMatchedIds), fn ($q) => $q->whereNotIn('id', $alreadyMatchedIds));

            if ($search !== '') {
                $query->where(function ($q) use ($search) {
                    $q->where('sender_name', 'like', "%{$search}%")
                        ->orWhere('reference', 'like', "%{$search}%")
                        ->orWhere('amount', 'like', "%{$search}%");
                });
            } else {
                $query->whereBetween('usdt_date', [$start, $end]);
            }

            $records = $query->orderByRaw('ABS(amount - ?) ASC', [(float) $item->amount])
                ->limit(25)
                ->get();
        }

        return collect($this->enrichPosRecords($batch->account_type, $records));
    }

    // =========================================================================
    // MOTOR INTERNO DE EMPAREJAMIENTO 1-A-1
    // =========================================================================

    protected function findBestExactMatch(string $accountType, array $tx, array $candidates, array $usedPosIds): ?array
    {
        $txAmount = (float) $tx['amount'];
        $txDate = Carbon::parse($tx['date']);
        $txRefDigits = $this->normalizeDigits($tx['reference'] ?? '');
        $txSender = (string) ($tx['sender_name'] ?? '');

        $best = null;
        $bestScore = -1;

        foreach ($candidates as $cand) {
            if (isset($usedPosIds[$cand['id']])) {
                continue;
            }

            if (abs($txAmount - $cand['amount']) > 0.015) {
                continue;
            }

            $daysDiff = abs($txDate->diffInDays(Carbon::parse($cand['date'])));

            if ($accountType === 'bank') {
                if ($daysDiff > 2) {
                    continue;
                }
                if ($this->referencesMatch($txRefDigits, $cand['ref_digits'], $cand['is_sin_ref'])) {
                    $score = 100 - ($daysDiff * 10);
                    if ($score > $bestScore) {
                        $bestScore = $score;
                        $best = $cand;
                    }
                }
            } elseif ($accountType === 'zelle') {
                if ($daysDiff > 1) {
                    continue;
                }
                $refMatch = $this->referencesMatch($txRefDigits, $cand['ref_digits'], false);
                $nameSim = $this->nameTokenSimilarity($txSender, $cand['sender_name'] ?: $cand['customer_name']);
                if ($refMatch || $nameSim >= 0.50) {
                    $score = ($refMatch ? 120 : 0) + (int) round($nameSim * 100) - ($daysDiff * 10);
                    if ($score > $bestScore) {
                        $bestScore = $score;
                        $best = $cand;
                    }
                }
            } else {
                // Binance USDT: los códigos de cliente no coinciden con P_..., por lo que Fecha (±1d) + Monto exacto es coincidencia exacta 1-a-1
                if ($daysDiff > 1) {
                    continue;
                }
                $score = 100 - ($daysDiff * 20);
                if ($score > $bestScore) {
                    $bestScore = $score;
                    $best = $cand;
                }
            }
        }

        return $best;
    }

    /**
     * Pasada 1B: Coincidencia exacta Multi-Factura (1 transferencia PDF = N registros POS).
     * Ejemplo: cliente transfiere 86.973,00 Bs (ref ...53714) y en el POS lo dividen en Fact #6244 (50.432,54) + Fact #6245 (36.540,46).
     */
    protected function findBestMultiExactMatch(string $accountType, array $tx, array $candidates, array $usedPosIds): array
    {
        $txAmount = round((float) $tx['amount'], 2);
        $txDate = Carbon::parse($tx['date']);
        $txRefDigits = $this->normalizeDigits($tx['reference'] ?? '');
        $txSender = (string) ($tx['sender_name'] ?? '');

        if ($accountType === 'bank') {
            if ($txRefDigits === '') {
                return [];
            }

            $matching = [];
            foreach ($candidates as $cand) {
                if (isset($usedPosIds[$cand['id']])) {
                    continue;
                }
                $daysDiff = abs($txDate->diffInDays(Carbon::parse($cand['date'])));
                if ($daysDiff > 2) {
                    continue;
                }
                if ($this->referencesMatch($txRefDigits, $cand['ref_digits'], $cand['is_sin_ref'])) {
                    $matching[] = $cand;
                }
            }

            if (count($matching) >= 2) {
                $sum = round(array_sum(array_column($matching, 'amount')), 2);
                if (abs($sum - $txAmount) <= 0.025) {
                    return $matching;
                }
            }

            return [];
        }

        // Zelle / USDT: agrupar registros disponibles en ±1 día por referencia o por cliente/remitente
        $groups = [];
        foreach ($candidates as $cand) {
            if (isset($usedPosIds[$cand['id']])) {
                continue;
            }
            $daysDiff = abs($txDate->diffInDays(Carbon::parse($cand['date'])));
            if ($daysDiff > 1) {
                continue;
            }

            if ($accountType === 'zelle' && $txSender !== '') {
                $nameSim = $this->nameTokenSimilarity($txSender, $cand['sender_name'] ?: $cand['customer_name']);
                $refMatch = $this->referencesMatch($txRefDigits, $cand['ref_digits'], false);
                if (!$refMatch && $nameSim < 0.50) {
                    continue;
                }
            }

            $groupKey = $cand['ref_digits'] !== ''
                ? 'ref:' . substr($cand['ref_digits'], -6)
                : 'cust:' . mb_strtolower(trim((string) ($cand['customer_name'] ?: ($cand['sender_name'] ?: 'unknown'))));

            $groups[$groupKey][] = $cand;
        }

        foreach ($groups as $group) {
            if (count($group) < 2) {
                continue;
            }
            $sum = round(array_sum(array_column($group, 'amount')), 2);
            if (abs($sum - $txAmount) <= 0.025) {
                return $group;
            }
        }

        return [];
    }

    protected function buildMultiSummary(array $group): string
    {
        $count = count($group);
        $first = $group[0];
        $who = $first['customer_name'] ?: ($first['sender_name'] ?: 'Varios');
        $parts = [];
        foreach ($group as $cand) {
            $label = $cand['sale_ref'] ?: ('POS #' . $cand['id']);
            $parts[] = $label . ' (' . number_format((float) $cand['amount'], 2, ',', '.') . ')';
        }

        return "[{$count} pagos] {$who} · " . implode(' + ', $parts);
    }

    protected function collectMatchedIds(Collection $items): array
    {
        $ids = [];
        foreach ($items as $item) {
            if (is_array($item->matched_record_ids)) {
                foreach ($item->matched_record_ids as $id) {
                    if ($id) {
                        $ids[] = (int) $id;
                    }
                }
            }
            if ($item->matched_record_id) {
                $ids[] = (int) $item->matched_record_id;
            }
        }

        return array_values(array_unique($ids));
    }

    protected function findBestSuggestedMatch(string $accountType, array $tx, array $candidates, array $usedPosIds): ?array
    {
        $txAmount = (float) $tx['amount'];
        $txDate = Carbon::parse($tx['date']);
        $maxDays = $accountType === 'usdt' ? 2 : 1;

        $best = null;
        $bestScore = -1;

        foreach ($candidates as $cand) {
            if (isset($usedPosIds[$cand['id']])) {
                continue;
            }

            if (abs($txAmount - $cand['amount']) > 0.015) {
                continue;
            }

            $daysDiff = abs($txDate->diffInDays(Carbon::parse($cand['date'])));
            if ($daysDiff > $maxDays) {
                continue;
            }

            // Priorizar misma fecha exacta y registros marcados SIN-REF
            $score = 50 - ($daysDiff * 15) + ($cand['is_sin_ref'] ? 10 : 0);
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $cand;
            }
        }

        return $best;
    }

    /**
     * Pasada 2B: Referencia coincide (últimos 4-8 dígitos) dentro de ±3 días, pero el monto difiere.
     * Nunca se auto-concilia; se marca como Sugerido con alerta de diferencia de monto para revisión humana.
     */
    protected function findBestRefDiffSuggestedMatch(array $tx, array $candidates, array $usedPosIds): array
    {
        $txRefDigits = $this->normalizeDigits($tx['reference'] ?? '');
        if (strlen($txRefDigits) < 4) {
            return [];
        }

        $txDate = Carbon::parse($tx['date']);
        $matching = [];

        foreach ($candidates as $cand) {
            if (isset($usedPosIds[$cand['id']])) {
                continue;
            }
            $daysDiff = abs($txDate->diffInDays(Carbon::parse($cand['date'])));
            if ($daysDiff > 3) {
                continue;
            }
            if ($this->referencesMatch($txRefDigits, $cand['ref_digits'], $cand['is_sin_ref'])) {
                $matching[] = $cand;
            }
        }

        return $matching;
    }

    protected function loadCandidatePosRecords(string $accountType, ?int $bankId, ?string $periodStart, ?string $periodEnd): Collection
    {
        $start = $periodStart ? Carbon::parse($periodStart)->subDays(2)->toDateString() : now()->subDays(30)->toDateString();
        $end = $periodEnd ? Carbon::parse($periodEnd)->addDays(2)->toDateString() : now()->toDateString();

        if ($accountType === 'bank') {
            return BankRecord::query()
                ->where('bank_id', $bankId)
                ->whereBetween('payment_date', [$start, $end])
                ->orderBy('payment_date')
                ->orderBy('id')
                ->get();
        }

        if ($accountType === 'zelle') {
            return ZelleRecord::query()
                ->whereBetween('zelle_date', [$start, $end])
                ->orderBy('zelle_date')
                ->orderBy('id')
                ->get();
        }

        return UsdtRecord::query()
            ->whereBetween('usdt_date', [$start, $end])
            ->orderBy('usdt_date')
            ->orderBy('id')
            ->get();
    }

    /**
     * Enriquece registros POS con nombre de cliente y factura en 2 queries por lote (cero N+1).
     */
    protected function enrichPosRecords(string $accountType, Collection $records): array
    {
        if ($records->isEmpty()) {
            return [];
        }

        $saleIds = $records->pluck('sale_id')->filter()->unique()->values()->all();
        $salesMap = !empty($saleIds)
            ? Sale::query()->whereIn('id', $saleIds)->with('customer:id,name')->get()->keyBy('id')
            : collect();

        $customerIds = $records->pluck('customer_id')->filter()->unique()->values()->all();
        $customersMap = !empty($customerIds)
            ? Customer::query()->whereIn('id', $customerIds)->pluck('name', 'id')
            : collect();

        $recordType = $this->getRecordTypeForAccount($accountType);
        $result = [];

        foreach ($records as $r) {
            $sale = $r->sale_id ? $salesMap->get($r->sale_id) : null;
            $customerName = $sale?->customer?->name
                ?? ($r->customer_id ? ($customersMap->get($r->customer_id) ?? null) : null)
                ?? null;

            $dateField = match ($accountType) {
                'bank' => $r->payment_date,
                'zelle' => $r->zelle_date,
                default => $r->usdt_date,
            };

            $dateStr = $dateField instanceof Carbon
                ? $dateField->toDateString()
                : (string) $dateField;

            $ref = trim((string) ($r->reference ?? ''));
            $isSinRef = $ref === '' || str_starts_with(strtoupper($ref), 'SIN-REF');
            $senderName = trim((string) ($r->sender_name ?? ''));
            $note = trim((string) ($r->note ?? ''));
            $saleRef = $sale ? ('Factura #' . ($sale->invoice_number ?: $sale->id)) : null;

            $summaryParts = [];
            if ($customerName) {
                $summaryParts[] = $customerName;
            } elseif ($senderName) {
                $summaryParts[] = $senderName;
            }
            if ($saleRef) {
                $summaryParts[] = $saleRef;
            }
            if ($ref !== '') {
                $summaryParts[] = 'Ref: ' . $ref;
            }
            if (empty($summaryParts)) {
                $summaryParts[] = 'Registro POS #' . $r->id;
            }

            $result[] = [
                'id' => (int) $r->id,
                'record_type' => $recordType,
                'date' => $dateStr,
                'amount' => round((float) $r->amount, 2),
                'reference' => $ref,
                'ref_digits' => $this->normalizeDigits($ref),
                'is_sin_ref' => $isSinRef,
                'sender_name' => $senderName,
                'customer_name' => $customerName,
                'sale_ref' => $saleRef,
                'status' => (string) ($r->status ?? ''),
                'note' => $note,
                'summary' => implode(' · ', $summaryParts),
            ];
        }

        return $result;
    }

    protected function getRecordTypeForAccount(string $accountType): string
    {
        return match ($accountType) {
            'bank' => 'bank_record',
            'zelle' => 'zelle_record',
            default => 'usdt_record',
        };
    }

    protected function normalizeDigits(?string $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        $digits = preg_replace('/\D+/', '', $value);
        return ltrim((string) $digits, '0');
    }

    /**
     * Compara referencias bancarias por últimos 4 a 8 dígitos (maneja ceros a la izquierda,
     * prefijos de banco y el "0" extra al final que BDV agrega en estados de cuenta para traspasos BDV-a-BDV,
     * ej. PDF "0591367300860" vs comprobante/POS "059136730086" o "30086").
     */
    protected function referencesMatch(string $pdfDigits, string $posDigits, bool $posIsSinRef): bool
    {
        if ($posIsSinRef || $pdfDigits === '' || $posDigits === '') {
            return false;
        }

        $pdfVariants = [$pdfDigits];
        if (strlen($pdfDigits) >= 10 && str_ends_with($pdfDigits, '0')) {
            $pdfVariants[] = substr($pdfDigits, 0, -1);
        }

        $posVariants = [$posDigits];
        if (strlen($posDigits) >= 10 && str_ends_with($posDigits, '0')) {
            $posVariants[] = substr($posDigits, 0, -1);
        }

        foreach ($pdfVariants as $pv) {
            foreach ($posVariants as $qv) {
                if ($pv === $qv) {
                    return true;
                }
                $minLen = min(strlen($pv), strlen($qv));
                if ($minLen < 4) {
                    continue;
                }
                $compareLen = min(8, $minLen);
                if (substr($pv, -$compareLen) === substr($qv, -$compareLen)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Similitud por tokens de nombre (ej. "JUAN CARLOS PEREZ" vs "PEREZ JUAN").
     */
    protected function nameTokenSimilarity(?string $a, ?string $b): float
    {
        $tokensA = $this->tokenizeName($a);
        $tokensB = $this->tokenizeName($b);

        if (empty($tokensA) || empty($tokensB)) {
            return 0.0;
        }

        $matches = 0;
        foreach ($tokensA as $ta) {
            foreach ($tokensB as $tb) {
                if ($ta === $tb || (strlen($ta) >= 4 && strlen($tb) >= 4 && (str_contains($ta, $tb) || str_contains($tb, $ta)))) {
                    $matches++;
                    break;
                }
            }
        }

        $denom = min(count($tokensA), count($tokensB));
        return $denom > 0 ? ($matches / $denom) : 0.0;
    }

    protected function tokenizeName(?string $name): array
    {
        if (!$name) {
            return [];
        }

        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name);
        $clean = strtolower(preg_replace('/[^a-zA-Z0-9\s]+/', ' ', (string) ($ascii ?: $name)));
        $parts = preg_split('/\s+/', trim($clean));

        return array_values(array_filter($parts, fn ($w) => strlen($w) >= 3));
    }
}
