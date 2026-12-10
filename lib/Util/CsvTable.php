<?php
declare(strict_types=1);

namespace OCA\TeamHub\Util;

/**
 * CSV parsing shared by the bulk team import and the Microsoft 365 import
 * (moved out of `TeamImportService::parseCsv()` in v4.21.12, unchanged).
 *
 * Tolerates a UTF-8 BOM, sniffs the column delimiter from `,` `;` and tab,
 * matches header names case-insensitively and trimmed, and maps aliases.
 *
 * Parsed through a stream with `fgetcsv()` rather than `str_getcsv()` per
 * line, so a quoted field containing a newline or the delimiter itself
 * survives: a description with a comma in it is entirely ordinary.
 */
final class CsvTable {

    /** Column delimiters we sniff for. Dutch and German Excel write ';'. */
    private const DELIMITERS = [',', ';', "\t"];

    /**
     * @param array<string, string> $aliases lower-case alias => canonical column
     * @return array{header: list<string>, rows: list<list<string>>}
     */
    public static function parse(string $raw, array $aliases = []): array {
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        }
        // Normalise line endings so a file written on Windows or classic Mac
        // does not arrive as one enormous single row.
        $raw = str_replace(["\r\n", "\r"], "\n", $raw);

        $delimiter = self::sniffDelimiter($raw);

        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $raw);
        rewind($handle);

        $header = [];
        $rows   = [];
        // Escape '' for RFC 4180 behaviour, and no reliance on a default
        // that has moved.
        while (($cells = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
            // fgetcsv returns [null] for a blank line.
            if ($cells === [null] || $cells === []) {
                continue;
            }
            if ($header === []) {
                foreach ($cells as $cell) {
                    $key = mb_strtolower(trim((string)$cell));
                    $header[] = $aliases[$key] ?? $key;
                }
                continue;
            }
            // Skip a row that is entirely empty: trailing newlines and the
            // blank separator rows spreadsheets like to leave behind.
            $nonEmpty = array_filter($cells, static fn ($c) => trim((string)$c) !== '');
            if ($nonEmpty === []) {
                continue;
            }
            $rows[] = array_map(static fn ($c) => (string)($c ?? ''), $cells);
        }
        fclose($handle);

        return ['header' => $header, 'rows' => $rows];
    }

    /**
     * Pick the delimiter by counting candidates in the header line.
     *
     * The header is the right line to sniff on: it is the one line guaranteed
     * to contain several fields and no free text, so a description containing
     * a semicolon cannot outvote the real delimiter.
     */
    private static function sniffDelimiter(string $raw): string {
        $break     = strpos($raw, "\n");
        $firstLine = $break === false ? $raw : substr($raw, 0, $break);

        $best      = ',';
        $bestCount = 0;
        foreach (self::DELIMITERS as $candidate) {
            $count = substr_count($firstLine, $candidate);
            if ($count > $bestCount) {
                $best      = $candidate;
                $bestCount = $count;
            }
        }

        return $best;
    }
}
