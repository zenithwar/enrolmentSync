<?php

declare(strict_types=1);

namespace App\Import;

use Generator;
use RuntimeException;
use SplFileObject;

final class CsvStreamReader
{
    private const EXPECTED_HEADERS = [
        'email',
        'first_name',
        'last_name',
        'course_code',
        'role',
        'starts_at',
        'ends_at',
        'status',
        'source_updated_at',
        'notes',
    ];

    /**
     * @return Generator<int, array<string, string>>
     */
    public function read(string $filePath): Generator
    {
        if (!is_file($filePath) || !is_readable($filePath)) {
            throw new RuntimeException("CSV file not found or unreadable: {$filePath}");
        }

        $file = new SplFileObject($filePath, 'r');
        $file->setFlags(SplFileObject::READ_CSV | SplFileObject::SKIP_EMPTY | SplFileObject::DROP_NEW_LINE);

        $headers = null;
        $lineNumber = 0;

        foreach ($file as $row) {
            $lineNumber++;
            if (!is_array($row) || ($row === [null])) {
                continue;
            }

            if ($headers === null) {
                $headers = array_map(
                    static fn (mixed $h): string => strtolower(trim((string) $h, "\xEF\xBB\xBF \t\n\r\0\x0B")),
                    $row
                );

                if ($headers !== self::EXPECTED_HEADERS) {
                    throw new RuntimeException(
                        'Invalid CSV headers. Expected: ' . implode(',', self::EXPECTED_HEADERS)
                    );
                }
                continue;
            }

            $mapped = [];
            foreach ($headers as $index => $columnName) {
                $mapped[$columnName] = isset($row[$index]) ? trim((string) $row[$index]) : '';
            }

            yield $lineNumber => $mapped;
        }
    }
}