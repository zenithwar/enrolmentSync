<?php

declare(strict_types=1);

namespace App\Import;

use RuntimeException;

final class RejectWriter
{
    /** @var resource|null */
    private $handle = null;

    public function __construct(private readonly string $outputPath)
    {
    }

    /**
     * @param array<string, string> $rawRow
     */
    public function write(int $lineNumber, string $reason, array $rawRow): void
    {
        if ($this->handle === null) {
            $dir = dirname($this->outputPath);
            if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
                throw new RuntimeException("Unable to create reject directory: {$dir}");
            }

            $fp = fopen($this->outputPath, 'wb');
            if ($fp === false) {
                throw new RuntimeException("Unable to open reject file for writing: {$this->outputPath}");
            }
            $this->handle = $fp;

            fputcsv($this->handle, [
                'line_number',
                'reason',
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
            ], ',', '"', '');
        }

        fputcsv($this->handle, [
            $lineNumber,
            $reason,
            $rawRow['email'] ?? '',
            $rawRow['first_name'] ?? '',
            $rawRow['last_name'] ?? '',
            $rawRow['course_code'] ?? '',
            $rawRow['role'] ?? '',
            $rawRow['starts_at'] ?? '',
            $rawRow['ends_at'] ?? '',
            $rawRow['status'] ?? '',
            $rawRow['source_updated_at'] ?? '',
            $rawRow['notes'] ?? '',
        ], ',', '"', '');
    }

    public function close(): void
    {
        if ($this->handle !== null) {
            fclose($this->handle);
            $this->handle = null;
        }
    }

    public function __destruct()
    {
        $this->close();
    }
}