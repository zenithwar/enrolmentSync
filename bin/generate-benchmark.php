#!/usr/bin/env php
<?php

declare(strict_types=1);

$rows = (int) ($argv[1] ?? 200000);
$outputPath = $argv[2] ?? __DIR__ . '/../storage/benchmark_200k.csv';

$dir = dirname($outputPath);
if (!is_dir($dir)) {
    mkdir($dir, 0775, true);
}

$handle = fopen($outputPath, 'wb');
if ($handle === false) {
    fwrite(STDERR, "Cannot open {$outputPath} for writing.\n");
    exit(1);
}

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

$courses = ['CS101', 'CS102', 'MATH200', 'ENG105', 'DB301', 'NET210', 'SEC401', 'AI500', 'STAT220', 'BIO110'];
$roles = ['student', 'student', 'student', 'tutor', 'teacher'];
$statuses = ['active', 'active', 'active', 'suspended', 'completed'];

// 20.000 mahasiswa x 10 mata kuliah = 200.000 kombinasi unik
for ($i = 0; $i < $rows; $i++) {
    $userNum = intdiv($i, count($courses)) + 1;
    $course = $courses[$i % count($courses)];

    fputcsv($handle, [
        "student{$userNum}@example.edu",
        "First{$userNum}",
        ($userNum % 20 === 0) ? '' : "Last{$userNum}",
        $course,
        $roles[$i % count($roles)],
        '2026-03-01T09:00:00',
        '2026-11-30T17:00:00',
        $statuses[$i % count($statuses)],
        '2026-03-01T08:00:00',
        "Enrolment {$userNum}-{$course}",
    ], ',', '"', '');
}

fclose($handle);
echo "Generated {$rows} unique rows at {$outputPath}\n";