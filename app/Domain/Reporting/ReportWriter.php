<?php

namespace App\Domain\Reporting;

use App\Domain\Reporting\Reports\Report;
use App\Support\Money;
use Carbon\CarbonImmutable;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;
use RuntimeException;

/**
 * Writes a report to a CSV or Excel file, streaming row by row (OpenSpout
 * for Excel), so large periods don't need the whole report in memory.
 * Money is written in rupees with two decimals and no ₹ sign or thousands
 * commas (123456.32; client request 2026-11-29), dates in business time,
 * and text never starts a spreadsheet formula.
 */
class ReportWriter
{
    /**
     * @param  array<string, string|null>  $filters
     * @return int rows written
     */
    public function write(Report $report, Scope $scope, Period $period, array $filters, string $format, string $path): int
    {
        return $this->writeRows($report->columns($scope), $report->rows($scope, $period, $filters), $format, $path);
    }

    /**
     * Any list of rows (also the Deposit and Withdrawal lists' Download).
     *
     * @param  list<array{key: string, label: string, type: string}>  $columns
     * @param  iterable<array<string, mixed>>  $rows
     * @return int rows written
     */
    public function writeRows(array $columns, iterable $rows, string $format, string $path): int
    {
        $header = array_column($columns, 'label');
        $count = 0;

        if ($format === 'xlsx') {
            $writer = new XlsxWriter;
            $writer->openToFile($path);
            $writer->addRow(Row::fromValues($header));

            // Excel shows money as 123456.32: always two decimals, no grouping.
            $plain = (new Style)->setFormat('0.00');
            $styles = array_map(fn (array $column) => in_array($column['type'], ['money', 'signed'], true) ? $plain : null, $columns);

            foreach ($rows as $row) {
                $writer->addRow(Row::fromValuesWithStyles(array_map(fn (array $column) => $this->cell($column['type'], $row[$column['key']] ?? null, true), $columns), null, array_filter($styles)));
                $count++;
            }

            $writer->close();

            return $count;
        }

        $out = fopen($path, 'w');

        if ($out === false) {
            throw new RuntimeException('Could not write the export file.');
        }

        fwrite($out, "\xEF\xBB\xBF"); // UTF-8 marker so Excel shows ₹ and names correctly
        // The escape is given: left out, PHP 8.5 raises (and we log) a warning per line.
        fputcsv($out, $header, escape: '');

        foreach ($rows as $row) {
            fputcsv($out, array_map(fn (array $column) => $this->cell($column['type'], $row[$column['key']] ?? null, false), $columns), escape: '');
            $count++;
        }

        fclose($out);

        return $count;
    }

    private function cell(string $type, mixed $value, bool $typed): string|int|float|null
    {
        if ($value === null) {
            return null;
        }

        return match ($type) {
            'money', 'signed' => $typed ? round((int) $value / 100, 2) : Money::toRupees((int) $value),
            'count' => (int) $value,
            'percent' => (float) $value,
            'date' => CarbonImmutable::parse((string) $value)->setTimezone((string) config('app.business_timezone'))->format('Y-m-d H:i:s'),
            default => $this->safeText((string) $value),
        };
    }

    private function safeText(string $value): string
    {
        return preg_match('/^[=+\-@\t\r]/', $value) === 1 ? "'".$value : $value;
    }
}
