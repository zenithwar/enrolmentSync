<?php

declare(strict_types=1);

namespace App\Database;

use PDO;

final class SchemaManager
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function createSchema(): void
    {
        $sql = <<<'SQL'
        CREATE TABLE IF NOT EXISTS users (
            id BIGSERIAL PRIMARY KEY,
            email VARCHAR(255) NOT NULL UNIQUE,
            first_name VARCHAR(150) NOT NULL,
            last_name VARCHAR(150) NOT NULL,
            created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
            updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
        );

        CREATE TABLE IF NOT EXISTS courses (
            id BIGSERIAL PRIMARY KEY,
            course_code VARCHAR(100) NOT NULL UNIQUE,
            created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
        );

        CREATE TABLE IF NOT EXISTS enrolments (
            id BIGSERIAL PRIMARY KEY,
            user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
            course_id BIGINT NOT NULL REFERENCES courses(id) ON DELETE CASCADE,
            role VARCHAR(20) NOT NULL CHECK (role IN ('student', 'teacher', 'assistant')),
            status VARCHAR(20) NOT NULL CHECK (status IN ('active', 'suspended')),
            starts_at TIMESTAMPTZ NOT NULL,
            ends_at TIMESTAMPTZ NULL,
            source_updated_at TIMESTAMPTZ NOT NULL,
            notes TEXT NULL,
            created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
            updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
            CONSTRAINT uq_enrolments_user_course UNIQUE (user_id, course_id)
        );

        ALTER TABLE enrolments ADD COLUMN IF NOT EXISTS notes TEXT NULL;
        CREATE INDEX IF NOT EXISTS idx_enrolments_source_updated ON enrolments (source_updated_at);
        SQL;

        $this->pdo->exec($sql);
    }
}