<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Smalot\PdfParser\Parser as PdfParser;

class BankStatementParserService
{
    /**
     * Parse an uploaded bank statement PDF and return normalized credit transactions.
     *
     * @param string $filePath Absolute path to the PDF file
     * @param string $accountType 'bank' | 'zelle' | 'usdt'
     * @param string $forcedParser 'auto' | 'bdv' | 'mercantil' | 'capital_one' | 'binance' | 'gemini_ai'
     * @return array{
     *   parser_used: string,
     *   period_start: ?string,
     *   period_end: ?string,
     *   transactions: array<int, array<string, mixed>>,
     *   warnings: array<int, string>
     * }
     */
    public function parsePdf(string $filePath, string $accountType = 'bank', string $forcedParser = 'auto'): array
    {
        $text = $this->extractPdfText($filePath);
        $warnings = [];

        $parser = $forcedParser !== 'auto'
            ? $forcedParser
            : $this->detectParser($text, $accountType);

        $transactions = match ($parser) {
            'bdv' => $this->parseBdv($text),
            'mercantil' => $this->parseMercantil($text),
            'capital_one' => $this->parseCapitalOneZelle($text),
            'binance' => $this->parseBinanceUsdt($text),
            'gemini_ai' => $this->parseWithGemini($filePath, $text, $accountType, $warnings),
            default => [],
        };

        // If a native parser returned 0 rows, try Gemini AI fallback automatically if configured
        if (empty($transactions) && $parser !== 'gemini_ai') {
            $gemini = app(GeminiAiService::class);
            if ($gemini->isConfigured()) {
                $warnings[] = "El lector nativo ({$parser}) no detectó ingresos; se utilizó Gemini AI como respaldo.";
                $parser = 'gemini_ai';
                $transactions = $this->parseWithGemini($filePath, $text, $accountType, $warnings);
            }
        }

        // Normalize dates, amounts and period range
        $dates = [];
        $normalized = [];
        foreach ($transactions as $tx) {
            $amount = round((float) ($tx['amount'] ?? 0), 2);
            if ($amount <= 0) {
                continue;
            }
            $date = $this->normalizeDate($tx['date'] ?? null);
            if (!$date) {
                continue;
            }
            $dates[] = $date;
            $normalized[] = [
                'date' => $date,
                'reference' => trim((string) ($tx['reference'] ?? '')) ?: null,
                'description' => trim((string) ($tx['description'] ?? '')) ?: null,
                'sender_name' => trim((string) ($tx['sender_name'] ?? '')) ?: null,
                'amount' => $amount,
            ];
        }

        sort($dates);

        return [
            'parser_used' => $parser,
            'period_start' => $dates[0] ?? null,
            'period_end' => !empty($dates) ? $dates[count($dates) - 1] : null,
            'transactions' => $normalized,
            'warnings' => $warnings,
        ];
    }

    public function extractPdfText(string $filePath): string
    {
        try {
            $this->ensurePdfParserLoaded();
            $parser = new PdfParser();
            $pdf = $parser->parseFile($filePath);
            return (string) $pdf->getText();
        } catch (\Throwable $e) {
            Log::warning('BankStatementParserService::extractPdfText failed: ' . $e->getMessage());
            return '';
        }
    }

    /**
     * Fallback PSR-0 autoloader for production PCs updated via the Updater
     * (which pulls source updates without running `composer install`).
     */
    protected function ensurePdfParserLoaded(): void
    {
        if (class_exists(PdfParser::class)) {
            return;
        }

        $baseDir = resource_path('libs/pdfparser');
        if (!is_dir($baseDir)) {
            return;
        }

        spl_autoload_register(static function (string $class) use ($baseDir): void {
            $prefix = 'Smalot\\PdfParser\\';
            if (!str_starts_with($class, $prefix)) {
                return;
            }
            $relativePath = str_replace('\\', DIRECTORY_SEPARATOR, $class) . '.php';
            $fullPath = $baseDir . DIRECTORY_SEPARATOR . $relativePath;
            if (is_file($fullPath)) {
                require_once $fullPath;
            }
        });
    }

    public function detectParser(string $text, string $accountType = 'bank'): string
    {
        // Prioritize document header (first 1500 chars) so transfer descriptions mentioning another bank
        // (e.g. a Mercantil transfer coming "DE BANCO DE VENEZUELA") never misclassify the PDF.
        $cleanText = str_replace('<>', '', $text);
        $headerUpper = mb_strtoupper(mb_substr($cleanText, 0, 1500));
        $fullUpper = mb_strtoupper($cleanText);

        // 1. Binance Transaction History
        if (
            str_contains($headerUpper, 'WWW.BINANCE.COM')
            || (str_contains($headerUpper, 'TRANSACTION HISTORY') && str_contains($fullUpper, 'BINANCE PAY'))
        ) {
            return 'binance';
        }

        // 2. Capital One (Zelle USD)
        if (
            str_contains($headerUpper, 'CAPITAL ONE BANK')
            || str_contains($fullUpper, 'BANCO: CAPITAL ONE BANK')
            || str_contains($fullUpper, 'ZELLE MONEY RECEIVED FROM')
        ) {
            return 'capital_one';
        }

        // 3. Banco Mercantil
        if (
            str_contains($headerUpper, 'MERCANTIL, C.A., BANCO UNIVERSAL')
            || str_contains($headerUpper, 'ESTADO DE CUENTA CORRIENTE')
            || str_contains($fullUpper, 'LLAVE MERCANTIL')
        ) {
            return 'mercantil';
        }

        // 4. Banco de Venezuela (BDV)
        if (
            str_contains($headerUpper, 'BANCO DE VENEZUELA')
            || str_contains($fullUpper, 'PAGOMOVILBDV')
            || str_contains($fullUpper, 'TRASPASO OTRAS CTAS BDV')
            || str_contains($fullUpper, 'EL BANCO DE VENEZUELA')
        ) {
            return 'bdv';
        }

        if ($accountType === 'usdt') {
            return 'binance';
        }
        if ($accountType === 'zelle') {
            return 'capital_one';
        }

        return 'gemini_ai';
    }

    /**
     * Native parser for Banco de Venezuela (BDV) daily & monthly PDFs.
     */
    public function parseBdv(string $text): array
    {
        $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];
        $transactions = [];

        // Pattern: <ref 6-20 digits> <description> <DD/MM/YYYY> <NC|DP|ND|SI> <debit> <credit> <balance>
        $rowPattern = '/^(\d{6,20})\s+(.+?)\s+(\d{2}\/\d{2}\/\d{4})\s+(NC|DP|ND|SI)\s+(-?[\d\.]+,\d{2})\s+(-?[\d\.]+,\d{2})\s+(-?[\d\.]+,\d{2})$/u';

        $buffer = '';
        foreach ($lines as $rawLine) {
            $line = trim(preg_replace('/\s+/', ' ', $rawLine));
            if ($line === '') {
                continue;
            }

            // Skip headers/footers
            if (preg_match('/^(Estado de cuenta|Cliente |Dirección |Cuenta|Período|Saldo inicial|Intereses |Página:|Referencia |El Banco de Venezuela|Gobierno Bolivariano|SALDO INICIAL)/i', $line)) {
                $buffer = '';
                continue;
            }

            $candidate = $buffer !== '' ? trim($buffer . ' ' . $line) : $line;

            if (preg_match($rowPattern, $candidate, $m)) {
                $mov = strtoupper($m[4]);
                $credit = $this->parseEuropeanAmount($m[6]);
                if (in_array($mov, ['NC', 'DP'], true) && $credit > 0) {
                    $transactions[] = [
                        'date' => $this->dmyToIso($m[3]),
                        'reference' => $m[1],
                        'description' => trim($m[2]),
                        'sender_name' => null,
                        'amount' => $credit,
                    ];
                }
                $buffer = '';
            } elseif (preg_match('/^\d{6,20}\b/', $line) && !preg_match('/\d{2}\/\d{2}\/\d{4}/', $line)) {
                // Multi-line wrapped BDV row
                $buffer = $line;
            } elseif ($buffer !== '') {
                $buffer .= ' ' . $line;
                if (strlen($buffer) > 400) {
                    $buffer = '';
                }
            }
        }

        return $transactions;
    }

    /**
     * Native parser for Banco Mercantil (Estado de Cuenta Corriente / Movimientos).
     * Automatically ignores the duplicate "OPERACIONES CON SU LLAVE MERCANTIL" summary section.
     */
    public function parseMercantil(string $text): array
    {
        // Strip duplicate summary section at end of Mercantil PDFs
        $cutoffPos = mb_stripos($text, 'OPERACIONES CON SU LLAVE MERCANTIL');
        if ($cutoffPos !== false) {
            $text = mb_substr($text, 0, $cutoffPos);
        }

        // Detect year from "01-11-26 30-11-26" or "EL DD-MM-YY"
        $year = (int) date('Y');
        if (preg_match('/\b\d{2}-\d{2}-(\d{2})\s+\d{2}-\d{2}-(\d{2})/', $text, $ym)) {
            $year = 2000 + (int) $ym[2];
        } elseif (preg_match('/\bEL\s+\d{2}-\d{2}-(\d{2})\b/', $text, $ym)) {
            $year = 2000 + (int) $ym[1];
        }

        $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];
        $entries = [];
        $current = null;

        foreach ($lines as $rawLine) {
            $line = trim(preg_replace('/\s+/', ' ', $rawLine));
            if ($line === '') {
                continue;
            }

            if (preg_match('/^(MOVIMIENTOS DE CUENTA|FECHA NUMERO DESCRIPCION|SALDO AL |01 11 SALDO)/i', $line)) {
                continue;
            }

            // New transaction starts with DD/MM <8-digit number> <description...> <amount>
            if (preg_match('/^(\d{2}\/\d{2})\s+(\d{6,12})\s+(.+)$/', $line, $m)) {
                if ($current !== null) {
                    $entries[] = $current;
                }
                $current = [
                    'ddmm' => $m[1],
                    'reference' => $m[2],
                    'first_line' => $m[3],
                    'full_desc' => $m[3],
                ];
            } elseif ($current !== null) {
                $current['full_desc'] .= ' ' . $line;
            }
        }
        if ($current !== null) {
            $entries[] = $current;
        }

        $transactions = [];
        foreach ($entries as $entry) {
            $descUpper = mb_strtoupper($entry['full_desc']);

            // Must be an incoming credit (ABONO), never a debit (CARGO/COMISION/ENVIO)
            $isCredit = (
                str_contains($descUpper, 'TRANSF. RECI')
                || str_contains($descUpper, 'RECEPCION DE PAGO')
                || str_contains($descUpper, 'CREDITO INMEDIATO CAMARA')
                || str_contains($descUpper, 'PAGO PROVEEDOR')
                || str_contains($descUpper, 'ABONO DE INTERESES')
                || str_contains($descUpper, 'DEPOSITO')
                || str_contains($descUpper, 'TRANSFERENCIA RECIBIDA')
            );

            $isDebit = (
                str_contains($descUpper, 'COMISION')
                || str_contains($descUpper, 'TRANSF. PRES')
                || str_contains($descUpper, 'PAGO MOVIL A UN MOVIL')
                || str_contains($descUpper, 'CONSUMO TARJETA')
                || str_contains($descUpper, 'USO DE CANAL')
                || str_contains($descUpper, 'USO DEL CANAL')
                || str_contains($descUpper, 'EMISION EDO')
                || str_contains($descUpper, 'TARIFA MANTENIMIENTO')
                || str_contains($descUpper, 'TRANSFERENCIA DESDE LA CUENTA')
            );

            if (!$isCredit || $isDebit) {
                continue;
            }

            // Amount is at the end of the first line (European format: 225.821,35)
            $amount = 0.0;
            if (preg_match('/([\d\.]+,\d{2})(?:\s+[\d\.]+,\d{2})?$/', $entry['first_line'], $am)) {
                $amount = $this->parseEuropeanAmount($am[1]);
            }
            if ($amount <= 0) {
                continue;
            }

            // Extract embedded full Pago Movil reference if present
            $ref = $entry['reference'];
            if (preg_match('/CON REFERENCIA\s+(\d{6,16})/i', $entry['full_desc'], $rm)) {
                $ref = $rm[1];
            }

            // Extract sender name if present ("ORDENADA POR V11224352 GUERRERO ..." or "ENVIADO POR VALERO Z JORGE L")
            $senderName = null;
            if (preg_match('/ORDENADA POR\s+([A-Z0-9\s,\.\-]+?)(?:\s+CUENTA\b|\s+DE\s+BANCO|\s+POR\s+CONC)/i', $entry['full_desc'], $sm)) {
                $senderName = trim($sm[1]);
            } elseif (preg_match('/ENVIADO POR\s+([A-Z\s\.]+?)(?:\s+DESDE\b|\s+CON\b)/i', $entry['full_desc'], $sm)) {
                $senderName = trim($sm[1]);
            }

            // Use actual transaction date from "EL DD-MM-YY" if present, else DD/MM + year
            [$d, $mo] = explode('/', $entry['ddmm']);
            $isoDate = sprintf('%04d-%02d-%02d', $year, (int) $mo, (int) $d);

            $transactions[] = [
                'date' => $isoDate,
                'reference' => $ref,
                'description' => mb_substr(trim($entry['full_desc']), 0, 300),
                'sender_name' => $senderName,
                'amount' => $amount,
            ];
        }

        return $transactions;
    }

    /**
     * Native parser for Capital One Bank (Zelle USD reports).
     */
    public function parseCapitalOneZelle(string $text): array
    {
        $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];
        $transactions = [];

        // Normalize into blocks starting with: <row#> <DD/MM/YYYY> <ID> <CREDIT|DEBIT> ...
        $blocks = [];
        $current = null;
        foreach ($lines as $rawLine) {
            $line = trim(preg_replace('/\s+/', ' ', $rawLine));
            if ($line === '') {
                continue;
            }
            // Row number may be glued to DD/MM/YYYY by pdfparser (e.g. "104/12/2026" or "1304/12/2026")
            if (preg_match('/^(\d{1,4})\s*(\d{2}\/\d{2}\/\d{4})\s+([A-Z0-9\-]{5,25})\s+(CREDIT|DEBIT)\b(.*)$/i', $line, $m)) {
                if ($current !== null) {
                    $blocks[] = $current;
                }
                $current = [
                    'date' => $this->dmyToIso($m[2]),
                    'reference' => $m[3],
                    'type' => strtoupper($m[4]),
                    'rest' => trim($m[5]),
                ];
            } elseif ($current !== null) {
                if (preg_match('/^(FLUJO NETO|Documento generado|Banco: Capital One)/i', $line)) {
                    $blocks[] = $current;
                    $current = null;
                    continue;
                }
                $current['rest'] = trim($current['rest'] . ' ' . $line);
            }
        }
        if ($current !== null) {
            $blocks[] = $current;
        }

        foreach ($blocks as $b) {
            if ($b['type'] !== 'CREDIT') {
                continue;
            }
            if (!preg_match('/\+\$?([\d,]+\.\d{2})/', $b['rest'], $am)) {
                continue;
            }
            $amount = $this->parseUsAmount($am[1]);
            if ($amount <= 0) {
                continue;
            }

            $desc = trim(preg_replace('/\+\$?[\d,]+\.\d{2}/', '', $b['rest']));
            $senderName = null;
            if (preg_match('/Zelle\s+money\s+received\s+from\s+(.+)$/i', $desc, $sm)) {
                $senderName = trim($sm[1]);
            }

            $transactions[] = [
                'date' => $b['date'],
                'reference' => $b['reference'],
                'description' => $desc,
                'sender_name' => $senderName,
                'amount' => $amount,
            ];
        }

        return $transactions;
    }

    /**
     * Native parser for Binance Transaction History PDFs (USDT credits).
     */
    public function parseBinanceUsdt(string $text): array
    {
        $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];
        $transactions = [];

        // Pattern: <userId> <YYYY-MM-DD HH:MM:SS> <Account> <Operation> <Coin> <Change> <Remark...>
        $pattern = '/^\d{5,15}\s+(\d{4}-\d{2}-\d{2})\s+\d{2}:\d{2}:\d{2}\s+\S+\s+\S+\s+([A-Z0-9]+)\s+(-?\d+(?:\.\d+)?)\s*(.*)$/i';

        foreach ($lines as $rawLine) {
            $line = trim(preg_replace('/\s+/', ' ', $rawLine));
            if ($line === '') {
                continue;
            }

            if (preg_match($pattern, $line, $m)) {
                $coin = strtoupper($m[2]);
                $amount = (float) $m[3];
                if ($coin !== 'USDT' || $amount <= 0) {
                    continue;
                }

                $remark = trim($m[4]);
                $ref = null;
                if (preg_match('/(P_[A-Z0-9]+)/i', $remark, $rm)) {
                    $ref = $rm[1];
                } elseif ($remark !== '') {
                    $ref = mb_substr($remark, 0, 80);
                }

                $transactions[] = [
                    'date' => $m[1],
                    'reference' => $ref,
                    'description' => $remark ?: 'Binance USDT Transfer',
                    'sender_name' => null,
                    'amount' => round($amount, 2),
                ];
            }
        }

        return $transactions;
    }

    /**
     * Universal Gemini AI fallback for any unknown bank format or scanned PDF.
     */
    protected function parseWithGemini(string $filePath, string $extractedText, string $accountType, array &$warnings): array
    {
        $gemini = app(GeminiAiService::class);
        $apiKey = $gemini->getApiKey();
        if (empty($apiKey)) {
            $warnings[] = 'Este banco no tiene lector nativo y Gemini AI no está configurado en Ajustes → Inteligencia Artificial.';
            return [];
        }

        $config = \App\Models\Configuration::first();
        $model = $config->ai_settings['model'] ?? 'gemini-flash-latest';

        $prompt = <<<'PROMPT'
Eres un extractor contable de estados de cuenta bancarios.
Extrae ÚNICAMENTE los movimientos de INGRESO / CRÉDITO / ABONO (dinero que ENTRA a la cuenta). Ignora débitos, comisiones, transferencias enviadas, saldos iniciales/finales y secciones de resumen duplicadas.

Devuelve EXCLUSIVAMENTE un arreglo JSON válido (sin markdown, sin explicaciones) con objetos así:
[
  {
    "date": "YYYY-MM-DD",
    "reference": "número de referencia o null",
    "description": "descripción breve",
    "sender_name": "nombre de quien envió el pago si aparece, o null",
    "amount": 1234.56
  }
]
Reglas:
- "amount" debe ser número decimal positivo con punto decimal (ej. 12500.50, nunca comas de miles).
- "date" debe estar en formato YYYY-MM-DD.
- Si no hay ingresos, devuelve [].
PROMPT;

        try {
            $parts = [['text' => $prompt]];

            if (mb_strlen(trim($extractedText)) >= 120) {
                // Send text chunks (up to 45k chars per call)
                $chunks = str_split($extractedText, 45000);
                $all = [];
                foreach (array_slice($chunks, 0, 4) as $chunk) {
                    $resp = Http::timeout(90)->post(
                        "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key={$apiKey}",
                        [
                            'contents' => [[
                                'parts' => [
                                    ['text' => $prompt],
                                    ['text' => "CONTENIDO DEL REPORTE BANCARIO:\n" . $chunk],
                                ],
                            ]],
                            'generationConfig' => [
                                'temperature' => 0.1,
                                'responseMimeType' => 'application/json',
                            ],
                        ]
                    );

                    if ($resp->successful()) {
                        $raw = $resp->json('candidates.0.content.parts.0.text', '[]');
                        $decoded = json_decode($this->stripCodeFences($raw), true);
                        if (is_array($decoded)) {
                            $all = array_merge($all, $decoded);
                        }
                    }
                }
                return $all;
            }

            // Scanned PDF fallback: send raw PDF inline base64
            $pdfBase64 = base64_encode(file_get_contents($filePath));
            $resp = Http::timeout(90)->post(
                "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key={$apiKey}",
                [
                    'contents' => [[
                        'parts' => [
                            ['text' => $prompt],
                            [
                                'inline_data' => [
                                    'mime_type' => 'application/pdf',
                                    'data' => $pdfBase64,
                                ],
                            ],
                        ],
                    ]],
                    'generationConfig' => [
                        'temperature' => 0.1,
                        'responseMimeType' => 'application/json',
                    ],
                ]
            );

            if ($resp->successful()) {
                $raw = $resp->json('candidates.0.content.parts.0.text', '[]');
                $decoded = json_decode($this->stripCodeFences($raw), true);
                return is_array($decoded) ? $decoded : [];
            }

            $warnings[] = 'Gemini AI devolvió error al leer el PDF: HTTP ' . $resp->status();
            return [];
        } catch (\Throwable $e) {
            Log::warning('BankStatementParserService::parseWithGemini failed: ' . $e->getMessage());
            $warnings[] = 'Error consultando Gemini AI: ' . $e->getMessage();
            return [];
        }
    }

    protected function stripCodeFences(string $raw): string
    {
        $clean = trim($raw);
        $clean = preg_replace('/^```(?:json)?\s*/i', '', $clean);
        $clean = preg_replace('/\s*```$/', '', $clean);
        return trim($clean);
    }

    protected function parseEuropeanAmount(string $raw): float
    {
        $clean = str_replace(['.', ' '], '', trim($raw));
        $clean = str_replace(',', '.', $clean);
        return round((float) $clean, 2);
    }

    protected function parseUsAmount(string $raw): float
    {
        $clean = str_replace([',', '$', '+', ' '], '', trim($raw));
        return round((float) $clean, 2);
    }

    protected function dmyToIso(string $dmy): ?string
    {
        try {
            return Carbon::createFromFormat('d/m/Y', trim($dmy))->toDateString();
        } catch (\Throwable $e) {
            return null;
        }
    }

    protected function normalizeDate(?string $raw): ?string
    {
        if (empty($raw)) {
            return null;
        }
        $raw = trim($raw);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw)) {
            return $raw;
        }
        if (preg_match('/^\d{2}\/\d{2}\/\d{4}$/', $raw)) {
            return $this->dmyToIso($raw);
        }
        try {
            return Carbon::parse($raw)->toDateString();
        } catch (\Throwable $e) {
            return null;
        }
    }
}
