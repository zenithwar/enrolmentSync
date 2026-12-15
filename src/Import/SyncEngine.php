<?php

declare(strict_types=1);

namespace App\Import;

use DateTimeImmutable;

class SyncEngine
{
    private readonly int $batchSize;
    
    public function __construct(
        private readonly CsvStreamReader $reader,
        private readonly RowValidator $validator,
        private readonly EnrolmentRepository $repository,
        // private readonly int $batchSize = 500
        ?int $batchSize = null,
    ) {
        $envBatch = getenv('BATCH_SIZE');
        $resolved = $batchSize ?? ($envBatch !== false && $envBatch !== '' ? (int) $envBatch : 500);
        $this->batchSize = max(1, $resolved);
    }

    /**
     * @return array<string, mixed>
     */
    public function run(
        string $csvPath,
        bool $dryRun = false,
        ?string $rejectsPath = null,
        int $sampleLimit = 25
    ): array {
        $startTime = microtime(true);
        $rejectWriter = (!$dryRun && $rejectsPath !== null) ? new RejectWriter($rejectsPath) : null;

        $summary = [
            'dry_run' => $dryRun,
            'total_rows' => 0,
            'inserted' => 0,
            'updated' => 0,
            'unchanged' => 0,
            'stale_skipped' => 0,
            'rejected' => 0,
            'sample_changes' => [],
            'sample_rejects' => [],
        ];

        $this->repository->acquireLock();
        try {
            /** @var array<string, array<string, mixed>> $batch */
            $batch = [];
            /** @var array<string, array<string, mixed>> $dryRunVirtualDb */
            $dryRunVirtualDb = [];

            foreach ($this->reader->read($csvPath) as $lineNumber => $rawRow) {
                $summary['total_rows']++;

                $result = $this->validator->validateAndNormalize($rawRow);
                if (!$result['valid']) {
                    $summary['rejected']++;
                    $reason = $result['reason'] ?? 'Validation error';
                    $rejectWriter?->write($lineNumber, $reason, $rawRow);

                    if (count($summary['sample_rejects']) < $sampleLimit) {
                        $summary['sample_rejects'][] = [
                            'line' => $lineNumber,
                            'email' => $rawRow['email'] ?? '',
                            'course_code' => $rawRow['course_code'] ?? '',
                            'reason' => $reason,
                        ];
                    }
                    continue;
                }

                /** @var array<string, mixed> $normalized */
                $normalized = $result['data'];
                $normalized['_line'] = $lineNumber;
                $compositeKey = $normalized['email'] . '|' . $normalized['course_code'];

                // Intra-batch deduplication: pertahankan baris dengan source_updated_at paling baru
                if (isset($batch[$compositeKey])) {
                    $existingInBatch = $batch[$compositeKey];
                    if ($normalized['source_updated_ts'] < $existingInBatch['source_updated_ts']) {
                        $summary['stale_skipped']++;
                        continue;
                    }
                    $summary['stale_skipped']++;
                }

                $batch[$compositeKey] = $normalized;

                if (count($batch) >= $this->batchSize) {
                    $this->flushBatch($batch, $dryRun, $summary, $sampleLimit, $dryRunVirtualDb);
                    $batch = [];
                }
            }

            if ($batch !== []) {
                $this->flushBatch($batch, $dryRun, $summary, $sampleLimit, $dryRunVirtualDb);
            }
        } finally {
            $rejectWriter?->close();
            $this->repository->releaseLock();
        }

        $summary['duration_ms'] = (int) round((microtime(true) - $startTime) * 1000);
        $summary['peak_memory_mb'] = round(memory_get_peak_usage(true) / 1048576, 2);

        return $summary;
    }

    /**
     * @param array<string, array<string, mixed>> $batch
     * @param array<string, mixed> $summary
     * @param array<string, array<string, mixed>> $dryRunVirtualDb
     */
    private function flushBatch(
        array $batch,
        bool $dryRun,
        array &$summary,
        int $sampleLimit,
        array &$dryRunVirtualDb
    ): void {
        $lookupKeys = [];
        foreach ($batch as $item) {
            $lookupKeys[] = [
                'email' => $item['email'],
                'course_code' => $item['course_code'],
            ];
        }

        $existingMap = $this->repository->fetchExistingByKeys($lookupKeys);
        if ($dryRun && $dryRunVirtualDb !== []) {
            $existingMap = array_merge($existingMap, $dryRunVirtualDb);
        }

        $rowsToWrite = [];

        foreach ($batch as $compositeKey => $incoming) {
            $existing = $existingMap[$compositeKey] ?? null;

            if ($existing === null) {
                $summary['inserted']++;
                $rowsToWrite[] = $incoming;
                $this->recordSampleChange($summary, $sampleLimit, 'insert', $incoming, null);
                if ($dryRun) {
                    $dryRunVirtualDb[$compositeKey] = $incoming;
                }
                continue;
            }

            $existingUpdatedTs = (new DateTimeImmutable((string) $existing['source_updated_at']))->getTimestamp();
            if ($incoming['source_updated_ts'] < $existingUpdatedTs) {
                $summary['stale_skipped']++;
                continue;
            }

            if ($this->hasChanged($existing, $incoming)) {
                $summary['updated']++;
                $rowsToWrite[] = $incoming;
                $this->recordSampleChange($summary, $sampleLimit, 'update', $incoming, $existing);
                if ($dryRun) {
                    $dryRunVirtualDb[$compositeKey] = $incoming;
                }
            } else {
                $summary['unchanged']++;
            }
        }

        if (!$dryRun && $rowsToWrite !== []) {
            $this->repository->upsertBatch($rowsToWrite);
        }
    }

    /**
     * @param array<string, mixed> $existing
     * @param array<string, mixed> $incoming
     */
    private function hasChanged(array $existing, array $incoming): bool
    {
        $existingStarts = (new DateTimeImmutable((string) $existing['starts_at']))->getTimestamp();
        $incomingStarts = (new DateTimeImmutable((string) $incoming['starts_at']))->getTimestamp();

        $existingEnds = $existing['ends_at'] !== null
            ? (new DateTimeImmutable((string) $existing['ends_at']))->getTimestamp()
            : null;
        $incomingEnds = $incoming['ends_at'] !== null
            ? (new DateTimeImmutable((string) $incoming['ends_at']))->getTimestamp()
            : null;

        return $existing['role'] !== $incoming['role']
            || $existing['status'] !== $incoming['status']
            || $existingStarts !== $incomingStarts
            || $existingEnds !== $incomingEnds
            || ($existing['notes'] ?? null) !== $incoming['notes']
            || ($existing['first_name'] ?? '') !== $incoming['first_name']
            || ($existing['last_name'] ?? '') !== $incoming['last_name'];
    }

    /**
     * @param array<string, mixed> $summary
     * @param array<string, mixed> $incoming
     * @param array<string, mixed>|null $existing
     */
    private function recordSampleChange(
        array &$summary,
        int $sampleLimit,
        string $action,
        array $incoming,
        ?array $existing
    ): void {
        if (count($summary['sample_changes']) >= $sampleLimit) {
            return;
        }

        $summary['sample_changes'][] = [
            'action' => $action,
            'line' => $incoming['_line'],
            'email' => $incoming['email'],
            'course_code' => $incoming['course_code'],
            'role' => $incoming['role'],
            'status' => $incoming['status'],
            'previous_status' => $existing['status'] ?? null,
            'previous_role' => $existing['role'] ?? null,
        ];
    }
}