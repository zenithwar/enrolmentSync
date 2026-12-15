<?php

declare(strict_types=1);

namespace App\Import;

use PDO;
use RuntimeException;
use Throwable;

class EnrolmentRepository
{
    private const ADVISORY_LOCK_KEY = 77889900; // constant key for PostgreSQL advisory lock

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function acquireLock(): void
    {
        $stmt = $this->pdo->query('SELECT pg_try_advisory_lock(' . self::ADVISORY_LOCK_KEY . ')');
        $acquired = (bool) $stmt->fetchColumn();
        if (!$acquired) {
            throw new RuntimeException('Another import process is currently running.');
        }
    }

    public function releaseLock(): void
    {
        $this->pdo->query('SELECT pg_advisory_unlock(' . self::ADVISORY_LOCK_KEY . ')');
    }

    /**
     * @param list<array{email: string, course_code: string}> $keys
     * @return array<string, array<string, mixed>>
     */
    public function fetchExistingByKeys(array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        $emails = array_values(array_unique(array_column($keys, 'email')));
        $courses = array_values(array_unique(array_column($keys, 'course_code')));

        $emailPlaceholders = implode(',', array_fill(0, count($emails), '?'));
        $coursePlaceholders = implode(',', array_fill(0, count($courses), '?'));

        $sql = "
            SELECT
                u.email,
                u.first_name,
                u.last_name,
                c.course_code,
                e.role,
                e.status,
                e.starts_at,
                e.ends_at,
                e.source_updated_at,
                e.notes
            FROM enrolments e
            INNER JOIN users u ON u.id = e.user_id
            INNER JOIN courses c ON c.id = e.course_id
            WHERE u.email IN ({$emailPlaceholders})
              AND c.course_code IN ({$coursePlaceholders})
        ";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([...$emails, ...$courses]);

        $map = [];
        while ($row = $stmt->fetch()) {
            $compositeKey = $row['email'] . '|' . $row['course_code'];
            $map[$compositeKey] = $row;
        }

        return $map;
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    public function upsertBatch(array $rows): void
    {
        if ($rows === []) {
            return;
        }

        $this->pdo->beginTransaction();
        try {
            $upsertUser = $this->pdo->prepare(
                'INSERT INTO users (email, first_name, last_name, updated_at)
                 VALUES (:email, :first_name, :last_name, NOW())
                 ON CONFLICT (email) DO UPDATE SET
                    first_name = EXCLUDED.first_name,
                    last_name = EXCLUDED.last_name,
                    updated_at = NOW()
                 WHERE users.first_name IS DISTINCT FROM EXCLUDED.first_name
                    OR users.last_name IS DISTINCT FROM EXCLUDED.last_name'
            );

            $upsertCourse = $this->pdo->prepare(
                'INSERT INTO courses (course_code)
                 VALUES (:course_code)
                 ON CONFLICT (course_code) DO NOTHING'
            );

            $upsertEnrolment = $this->pdo->prepare(
                'INSERT INTO enrolments (
                    user_id, course_id, role, status, starts_at, ends_at, source_updated_at, notes, updated_at
                 )
                 SELECT
                    u.id, c.id, :role, :status, :starts_at, :ends_at, :source_updated_at, :notes, NOW()
                 FROM users u, courses c
                 WHERE u.email = :email AND c.course_code = :course_code
                 ON CONFLICT (user_id, course_id) DO UPDATE SET
                    role = EXCLUDED.role,
                    status = EXCLUDED.status,
                    starts_at = EXCLUDED.starts_at,
                    ends_at = EXCLUDED.ends_at,
                    source_updated_at = EXCLUDED.source_updated_at,
                    notes = EXCLUDED.notes,
                    updated_at = NOW()
                 WHERE EXCLUDED.source_updated_at >= enrolments.source_updated_at
                   AND (
                        enrolments.role IS DISTINCT FROM EXCLUDED.role
                        OR enrolments.status IS DISTINCT FROM EXCLUDED.status
                        OR enrolments.starts_at IS DISTINCT FROM EXCLUDED.starts_at
                        OR enrolments.ends_at IS DISTINCT FROM EXCLUDED.ends_at
                        OR enrolments.notes IS DISTINCT FROM EXCLUDED.notes
                        OR enrolments.source_updated_at IS DISTINCT FROM EXCLUDED.source_updated_at
                   )'
            );

            foreach ($rows as $row) {
                $upsertUser->execute([
                    ':email' => $row['email'],
                    ':first_name' => $row['first_name'],
                    ':last_name' => $row['last_name'],
                ]);

                $upsertCourse->execute([
                    ':course_code' => $row['course_code'],
                ]);

                $upsertEnrolment->execute([
                    ':email' => $row['email'],
                    ':course_code' => $row['course_code'],
                    ':role' => $row['role'],
                    ':status' => $row['status'],
                    ':starts_at' => $row['starts_at'],
                    ':ends_at' => $row['ends_at'],
                    ':source_updated_at' => $row['source_updated_at'],
                    ':notes' => $row['notes'],
                ]);
            }

            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }
}