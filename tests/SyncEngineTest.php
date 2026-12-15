<?php

declare(strict_types=1);

namespace Tests;

use App\Database\Connection;
use App\Database\SchemaManager;
use App\Import\CsvStreamReader;
use App\Import\EnrolmentRepository;
use App\Import\RowValidator;
use App\Import\SyncEngine;
use PDO;
use PHPUnit\Framework\TestCase;

class SyncEngineTest extends TestCase
{
    private PDO $pdo;
    private SyncEngine $engine;
    private string $tempDir;

    protected function setUp(): void
    {
        $this->pdo = Connection::createFromEnv();
        (new SchemaManager($this->pdo))->createSchema();

        // Bersihkan tabel sebelum tiap test agar hasil deterministik
        $this->pdo->exec('TRUNCATE TABLE enrolments, courses, users RESTART IDENTITY CASCADE');

        $this->engine = new SyncEngine(
            new CsvStreamReader(),
            new RowValidator('Pacific/Auckland'),
            new EnrolmentRepository($this->pdo)
        );

        $this->tempDir = sys_get_temp_dir() . '/enrolment_sync_test_' . uniqid();
        mkdir($this->tempDir, 0775, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tempDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->tempDir);
    }

    private function writeCsv(string $filename, array $rows): string
    {
        $path = $this->tempDir . '/' . $filename;
        $handle = fopen($path, 'wb');
        fputcsv($handle, [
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

        foreach ($rows as $row) {
            fputcsv($handle, $row, ',', '"', '');
        }
        fclose($handle);

        return $path;
    }

    public function testDryRunDoesNotPersistData(): void
    {
        $csv = $this->writeCsv('dryrun.csv', [
            ['alice@example.edu', 'Alice', 'Tan', 'CS101', 'student', '2026-03-01T09:00:00', '2026-11-30T17:00:00', 'active', '2026-03-01T08:00:00', 'Initial'],
        ]);
        $rejects = $this->tempDir . '/rejects.csv';

        $summary = $this->engine->run($csv, true, $rejects);

        $this->assertTrue($summary['dry_run']);
        $this->assertSame(1, $summary['inserted']);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn());
    }

    public function testImportSupportsMononymAndWritesInvalidRowsToRejects(): void
    {
        $csv = $this->writeCsv('mixed.csv', [
            // Valid dengan last_name kosong (mononym)
            ['sukarno@example.edu', 'Sukarno', '', 'HIST101', 'teacher', '2026-03-01T09:00:00', '2026-11-30T17:00:00', 'active', '2026-03-01T08:00:00', 'Mononym test'],
            // Invalid email -> harus masuk rejects.csv
            ['not-an-email', 'Bad', 'User', 'CS101', 'student', '2026-03-01T09:00:00', '2026-11-30T17:00:00', 'active', '2026-03-01T08:00:00', 'Bad email'],
        ]);
        $rejects = $this->tempDir . '/rejects.csv';

        $summary = $this->engine->run($csv, false, $rejects);

        $this->assertSame(2, $summary['total_rows']);
        $this->assertSame(1, $summary['inserted']);
        $this->assertSame(1, $summary['rejected']);
        $this->assertFileExists($rejects);

        $rejectContent = file_get_contents($rejects);
        $this->assertStringContainsString('not-an-email', (string) $rejectContent);
    }

    public function testIdempotencyAndStaleProtection(): void
    {
        $rejects = $this->tempDir . '/rejects.csv';

        // 1. Import awal (jam 08:00)
        $csv1 = $this->writeCsv('run1.csv', [
            ['budi@example.edu', 'Budi', 'Santoso', 'DB301', 'student', '2026-03-01T09:00:00', '2026-11-30T17:00:00', 'active', '2026-03-01T08:00:00', 'V1'],
        ]);
        $first = $this->engine->run($csv1, false, $rejects);
        $this->assertSame(1, $first['inserted']);

        // 2. Jalankan file yang sama persis -> harus Unchanged = 1 (Idempotent)
        $second = $this->engine->run($csv1, false, $rejects);
        $this->assertSame(0, $second['inserted']);
        $this->assertSame(0, $second['updated']);
        $this->assertSame(1, $second['unchanged']);

        // 3. Kirim data basi/lebih lama (jam 07:00) -> harus Stale skipped = 1
        $csvStale = $this->writeCsv('stale.csv', [
            ['budi@example.edu', 'Budi', 'Santoso', 'DB301', 'student', '2026-03-01T09:00:00', '2026-11-30T17:00:00', 'suspended', '2026-03-01T07:00:00', 'Old data'],
        ]);
        $third = $this->engine->run($csvStale, false, $rejects);
        $this->assertSame(1, $third['stale_skipped']);
        $this->assertSame(0, $third['updated']);

        // 4. Kirim data lebih baru (jam 10:00) -> harus Updated = 1
        $csvNewer = $this->writeCsv('newer.csv', [
            ['budi@example.edu', 'Budi', 'Santoso', 'DB301', 'student', '2026-03-01T09:00:00', '2026-11-30T17:00:00', 'suspended', '2026-03-01T10:00:00', 'Updated V2'],
        ]);
        $fourth = $this->engine->run($csvNewer, false, $rejects);
        $this->assertSame(1, $fourth['updated']);
    }
}