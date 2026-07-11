<?php

namespace JarirAhmed\BdMnp;

/**
 * Look up Bangladesh Mobile Number Portability (MNP) information.
 *
 * Determines whether a mobile number has been ported to a different
 * operator and resolves current/original operators from routing codes.
 *
 * Usage:
 *   $mnp = new MnpLookup();
 *   $mnp->importCsv('mnp_data.csv');
 *   $result = $mnp->lookup('01712345678');
 *   // ['ported' => true, 'current_operator' => 'Robi', ...]
 *
 *   // Or use the built-in RC registry:
 *   MnpLookup::getOperatorName(17); // 'Grameenphone'
 */
class MnpLookup
{
    /** @var array<string, array> number_prefix → MNP record */
    private array $entries = [];

    /** @var int Maximum prefix length to match (longest prefix wins) */
    private int $maxPrefixLength = 10;

    // ------------------------------------------------------------------
    //  Import
    // ------------------------------------------------------------------

    /**
     * Import MNP data from a CSV file.
     *
     * Expected CSV columns (case-insensitive):
     *   number, portedDate, recipientRC, donerRC, nrhRC, numberType, portedAction
     *
     * @param string $file    Path to the CSV file.
     * @param array  $options {
     *     @var string $delimiter CSV delimiter (default: ',').
     *     @var bool   $hasHeader Read first row as header (default: true).
     * }
     * @return int Number of entries imported.
     * @throws \RuntimeException
     */
    public function importCsv(string $file, array $options = []): int
    {
        if (!file_exists($file) || !is_readable($file)) {
            throw new \RuntimeException("File not found: {$file}");
        }

        $delimiter = $options['delimiter'] ?? ',';
        $hasHeader = $options['hasHeader'] ?? true;

        $handle = fopen($file, 'r');
        if ($handle === false) {
            throw new \RuntimeException("Failed to open: {$file}");
        }

        // Normalise header mapping
        $headerMap = [];
        if ($hasHeader) {
            $headerRow = fgetcsv($handle, 0, $delimiter);
            if ($headerRow === false) {
                fclose($handle);
                throw new \RuntimeException("Empty or invalid CSV: {$file}");
            }

            $expected = ['number', 'porteddate', 'recipientrc', 'donerrc'];
            $mapped = [];
            foreach ($headerRow as $h) {
                $mapped[strtolower(trim($h))] = true;
            }

            foreach ($expected as $col) {
                if (!isset($mapped[$col])) {
                    fclose($handle);
                    throw new \RuntimeException("Missing required column '{$col}' in CSV.");
                }
            }

            foreach ($headerRow as $i => $h) {
                $headerMap[strtolower(trim($h))] = $i;
            }
        }

        $count = 0;
        $rowIndex = 0;

        while (($row = fgetcsv($handle, 0, $delimiter)) !== false) {
            $row = array_map('trim', $row);

            if (count($row) < 4) {
                $rowIndex++;
                continue; // skip incomplete
            }

            if ($hasHeader) {
                $record = [
                    'number'         => $row[$headerMap['number']] ?? '',
                    'portedDate'     => $row[$headerMap['porteddate']] ?? '',
                    'recipientRC'    => (int) ($row[$headerMap['recipientrc']] ?? 0),
                    'donerRC'        => (int) ($row[$headerMap['donerrc']] ?? 0),
                    'nrhRC'          => isset($headerMap['nrhrc']) ? (int) ($row[$headerMap['nrhrc']] ?? 0) : 0,
                    'numberType'     => isset($headerMap['numbertype']) ? (string) ($row[$headerMap['numbertype']] ?? '') : '',
                    'portedAction'   => isset($headerMap['portedaction']) ? (string) ($row[$headerMap['portedaction']] ?? '') : '',
                ];
            } else {
                // Assume positional: number, portedDate, recipientRC, donerRC, nrhRC, numberType, portedAction
                $record = [
                    'number'         => $row[0] ?? '',
                    'portedDate'     => $row[1] ?? '',
                    'recipientRC'    => (int) ($row[2] ?? 0),
                    'donerRC'        => (int) ($row[3] ?? 0),
                    'nrhRC'          => (int) ($row[4] ?? 0),
                    'numberType'     => $row[5] ?? '',
                    'portedAction'   => $row[6] ?? '',
                ];
            }

            $digits = preg_replace('/\D/', '', $record['number']);
            if ($digits === '') {
                $rowIndex++;
                continue;
            }

            // Store entry keyed by the raw prefix
            $this->entries[$digits] = $record;
            $this->maxPrefixLength = max($this->maxPrefixLength, strlen($digits));
            $count++;
            $rowIndex++;
        }

        fclose($handle);

        if ($count === 0) {
            throw new \RuntimeException("No valid MNP entries found in: {$file}");
        }

        return $count;
    }

    /**
     * Import MNP data from an array of records.
     *
     * @param array $records Array of associative arrays with keys:
     *                       number, portedDate, recipientRC, donerRC [, nrhRC, numberType, portedAction]
     * @return int Number of entries imported.
     */
    public function importArray(array $records): int
    {
        $count = 0;
        foreach ($records as $record) {
            if (!isset($record['number'])) {
                continue;
            }

            $digits = preg_replace('/\D/', '', (string) $record['number']);
            if ($digits === '') {
                continue;
            }

            $this->entries[$digits] = [
                'number'         => $record['number'],
                'portedDate'     => (string) ($record['portedDate'] ?? $record['ported_date'] ?? ''),
                'recipientRC'    => (int) ($record['recipientRC'] ?? $record['recipient_rc'] ?? 0),
                'donerRC'        => (int) ($record['donerRC'] ?? $record['doner_rc'] ?? $record['donorrc'] ?? 0),
                'nrhRC'          => (int) ($record['nrhRC'] ?? $record['nrh_rc'] ?? 0),
                'numberType'     => (string) ($record['numberType'] ?? $record['number_type'] ?? ''),
                'portedAction'   => (string) ($record['portedAction'] ?? $record['ported_action'] ?? ''),
            ];

            $this->maxPrefixLength = max($this->maxPrefixLength, strlen($digits));
            $count++;
        }

        return $count;
    }

    /**
     * Clear all imported entries.
     */
    public function clear(): void
    {
        $this->entries = [];
        $this->maxPrefixLength = 10;
    }

    /**
     * Get the number of loaded entries.
     */
    public function count(): int
    {
        return count($this->entries);
    }

    // ------------------------------------------------------------------
    //  Lookup
    // ------------------------------------------------------------------

    /**
     * Look up MNP information for a phone number.
     *
     * Uses longest-prefix matching against imported entries.
     *
     * @param string $number Phone number in any common format.
     * @return array|null {
     *     @var string   $number           The queried number.
     *     @var bool     $ported           Whether the number was ported.
     *     @var int|null $recipientRC      Current operator routing code.
     *     @var int|null $donerRC          Original operator routing code.
     *     @var string|null $currentOperator Current operator name.
     *     @var string|null $originalOperator Original operator name.
     *     @var string|null $portedDate    Date the number was ported.
     *     @var string|null $portedAction  Porting action.
     * }
     */
    public function lookup(string $number): ?array
    {
        $digits = preg_replace('/\D/', '', $number);
        if ($digits === '') {
            return null;
        }

        // Longest prefix match
        $matchedEntry = null;
        $matchedLen   = 0;

        foreach ($this->entries as $prefix => $entry) {
            if (self::startsWith($digits, $prefix) && strlen($prefix) > $matchedLen) {
                $matchedEntry = $entry;
                $matchedLen   = strlen($prefix);
            }
        }

        if ($matchedEntry === null) {
            return null;
        }

        $recipientRC = $matchedEntry['recipientRC'];
        $donerRC     = $matchedEntry['donerRC'];
        $ported      = ($donerRC > 0 && $recipientRC > 0 && $recipientRC !== $donerRC);

        // Handle the case where portedAction explicitly states porting
        $action = strtolower($matchedEntry['portedAction']);
        if ($action === 'ported' || $action === 'yes' || $action === '1') {
            $ported = true;
        } elseif ($action === 'not ported' || $action === 'no') {
            $ported = false;
        }

        return [
            'number'           => $number,
            'ported'           => $ported,
            'recipientRC'      => $recipientRC ?: null,
            'donerRC'          => $donerRC ?: null,
            'currentOperator'  => self::getOperatorName($recipientRC),
            'originalOperator' => self::getOperatorName($donerRC),
            'portedDate'       => $matchedEntry['portedDate'] ?: null,
            'portedAction'     => $matchedEntry['portedAction'] ?: null,
        ];
    }

    /**
     * Check if there are any loaded entries.
     */
    public function hasEntries(): bool
    {
        return !empty($this->entries);
    }

    // ------------------------------------------------------------------
    //  Operator resolution
    // ------------------------------------------------------------------

    /**
     * Default Bangladesh operator routing code to name mapping.
     *
     * @return array<int, string> RC → operator name
     */
    public static function getDefaultOperators(): array
    {
        return [
            1  => 'Citycell',
            2  => 'Citycell',
            3  => 'Citycell',
            6  => 'Airtel',
            7  => 'Grameenphone',
            8  => 'Robi',
            9  => 'Banglalink',
            10 => 'Teletalk',
            11 => 'Citycell',
            13 => 'Grameenphone',
            15 => 'Teletalk',
            16 => 'Robi',
            17 => 'Grameenphone',
            18 => 'Robi',
            19 => 'Banglalink',
        ];
    }

    /**
     * Get the operator name for a routing code.
     *
     * @param int $rc Routing code.
     * @return string|null Operator name, or null if unknown.
     */
    public static function getOperatorName(int $rc): ?string
    {
        $operators = self::getDefaultOperators();

        return $operators[$rc] ?? null;
    }

    private static function startsWith(string $haystack, string $needle): bool
    {
        return substr($haystack, 0, strlen($needle)) === $needle;
    }
}
