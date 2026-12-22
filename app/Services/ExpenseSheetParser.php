<?php

namespace App\Services;

use DateTimeImmutable;
use Generator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ExpenseSheetParser
{
    private const HEADERS = [
        'spent_on' => ['date', 'expense date', 'spent on'],
        'category' => ['category'],
        'source_category' => ['source category', 'original category'],
        'description' => ['description', 'item'],
        'amount' => ['amount', 'total'],
        'quantity' => ['quantity', 'qty'],
        'unit_price' => ['unit price'],
        'notes' => ['notes'],
    ];

    /**
     * @return list<array{row: int, input: array<string, string>, error: ?string}>
     */
    public function parse(string $text, string $dateOrder = 'mdy'): array
    {
        if (strlen($text) > 1_048_576) {
            throw ValidationException::withMessages(['sheet' => 'Copy a smaller range of rows, up to 1 MB at a time.']);
        }
        if (! in_array($dateOrder, ['mdy', 'dmy'], true)) {
            throw ValidationException::withMessages(['sheet' => 'Choose month/day/year or day/month/year.']);
        }
        if (! mb_check_encoding($text, 'UTF-8') || str_contains($text, "\0")) {
            throw ValidationException::withMessages(['sheet' => 'Paste cells from Google Sheets or use a UTF-8 CSV file.']);
        }

        $rows = [];
        $columns = null;
        foreach ($this->records($text) as $index => $cells) {
            if (! array_any($cells, fn (string $value): bool => $value !== '')) {
                continue;
            }
            if ($columns === null) {
                $columns = $this->columns($cells);
                $width = count($cells);

                continue;
            }
            if (count($rows) >= 1000) {
                throw ValidationException::withMessages(['sheet' => 'Import up to 1,000 expenses at a time.']);
            }

            $hasRequiredColumns = isset($cells[$columns['spent_on']], $cells[$columns['category']], $cells[$columns['description']]);
            $hasExtraValues = array_any(array_slice($cells, $width), fn (string $value): bool => $value !== '');
            $values = array_map(fn (int $column): string => $cells[$column] ?? '', $columns);
            $rows[] = $this->entry($index + 1, $values, $dateOrder, $hasRequiredColumns && ! $hasExtraValues);
        }

        if ($rows === []) {
            throw ValidationException::withMessages(['sheet' => 'Include the header and at least one expense.']);
        }

        return $rows;
    }

    /**
     * Match one complete cell and its delimiter at a time. Unlike fgetcsv,
     * reject unbalanced quotes so a bad cell cannot silently absorb later rows.
     *
     * @return Generator<int, list<string>>
     */
    private function records(string $text): Generator
    {
        $text = Str::chopStart($text, "\u{FEFF}");
        $text = str_replace(["\r\n", "\r"], "\n", $text)."\n";
        $header = Str::before(ltrim($text, "\n"), "\n");
        $separator = str_contains($header, "\t") ? "\t" : ',';
        $pattern = '/\G(?:"((?:[^"]++|"")*+)"|([^"'.$separator.'\n]*+))(['.$separator.'\n])/';
        $cells = [];
        $row = 1;
        $offset = 0;

        while ($offset < strlen($text)) {
            if (! preg_match($pattern, $text, $match, PREG_UNMATCHED_AS_NULL, $offset)) {
                throw ValidationException::withMessages(['sheet' => "Check the quotation marks in row {$row}."]);
            }

            $offset += strlen($match[0]);
            $cells[] = Str::trim($match[1] !== null ? str_replace('""', '"', $match[1]) : $match[2]);
            if ($match[3] === "\n") {
                yield $cells;
                $cells = [];
                $row++;
            }
        }
    }

    /**
     * @param  list<string>  $headers
     * @return array<string, int>
     */
    private function columns(array $headers): array
    {
        $columns = [];
        foreach ($headers as $index => $header) {
            $label = strtolower(Str::squish(str_replace('_', ' ', $header)));
            foreach (self::HEADERS as $field => $aliases) {
                if (in_array($label, $aliases, true)) {
                    if (isset($columns[$field])) {
                        throw ValidationException::withMessages(['sheet' => "Use only one column for {$aliases[0]}."]);
                    }
                    $columns[$field] = $index;
                }
            }
        }

        if (! isset($columns['spent_on'], $columns['category'], $columns['description'])
            || (! isset($columns['amount']) && ! isset($columns['quantity'], $columns['unit_price']))) {
            throw ValidationException::withMessages(['sheet' => 'Include Date, Category, Description, and either Amount or both Quantity and Unit price.']);
        }

        return $columns;
    }

    /**
     * @param  array<string, string>  $values
     * @return array{row: int, input: array<string, string>, error: ?string}
     */
    private function entry(int $row, array $values, string $dateOrder, bool $columnsMatch): array
    {
        $date = $this->date($values['spent_on'], $dateOrder);
        $itemized = ($values['quantity'] ?? '') !== '' || ($values['unit_price'] ?? '') !== '';
        $error = match (true) {
            ! $columnsMatch => 'The number of cells does not match the header.',
            $date === null => 'Check the date and the selected date format.',
            $itemized && (($values['quantity'] ?? '') === '' || ($values['unit_price'] ?? '') === '') => 'Include both quantity and unit price.',
            ! $itemized && ($values['amount'] ?? '') === '' => 'Enter an amount or both quantity and unit price.',
            default => null,
        };
        $input = [
            'spent_on' => $date ?? $values['spent_on'],
            'category' => $values['category'],
            'description' => $values['description'],
            'mode' => $itemized ? 'itemized' : 'total',
        ];
        foreach (['amount', 'quantity', 'unit_price'] as $field) {
            $value = $values[$field] ?? '';
            $number = $field === 'quantity' ? $value : preg_replace('/^(?:PHP|₱)\h*/iu', '', $value);
            $precision = $field === 'quantity' ? 3 : 2;
            if ($value !== '' && ! preg_match('/^(?:[0-9]+|[0-9]{1,3}(?:,[0-9]{3})+)(?:\.[0-9]{1,'.$precision.'})?$/D', $number)) {
                $error ??= 'Check the '.str_replace('_', ' ', $field).' format.';
                $input[$field] = $value;
            } else {
                $input[$field] = str_replace(',', '', $number);
            }
        }
        $input['notes'] = $values['notes'] ?? '';
        if (isset($values['source_category'])) {
            $input['source_category'] = $values['source_category'];
        }

        return ['row' => $row, 'input' => $input, 'error' => $error];
    }

    private function date(string $value, string $dateOrder): ?string
    {
        $format = match (true) {
            (bool) preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $value) => 'Y-m-d',
            (bool) preg_match('~^[0-9]{1,2}/[0-9]{1,2}/[0-9]{4}$~D', $value) => $dateOrder === 'mdy' ? 'n/j/Y' : 'j/n/Y',
            (bool) preg_match('/^[a-z]{3,9} [0-9]{1,2},? [0-9]{4}$/iD', $value) => 'F j Y',
            (bool) preg_match('/^[0-9]{1,2} [a-z]{3,9} [0-9]{4}$/iD', $value) => 'j F Y',
            default => null,
        };
        if ($format === null) {
            return null;
        }

        $date = DateTimeImmutable::createFromFormat('!'.$format, str_replace(',', '', $value));

        return $date && DateTimeImmutable::getLastErrors() === false ? $date->format('Y-m-d') : null;
    }
}
