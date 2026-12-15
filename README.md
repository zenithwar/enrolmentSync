# Enrolment Sync

A streaming CSV-to-PostgreSQL enrolment synchronization service built with **PHP 8**, **PostgreSQL 16**, and a **React (Vite)** dashboard. Designed to process large CSV files under a **128 MB peak memory limit** while enforcing strict validation, UTC timestamp normalization, idempotent upserts, and stale-record protection.

## Overview

- **Streaming Ingestion (`src/Import/CsvStreamReader.php`)**: Reads CSV rows one by one via PHP generators (`yield`) and `fgetcsv()` so memory usage stays flat regardless of file size.
- **Validation & UTC Normalization (`src/Import/RowValidator.php`)**: Validates emails, course codes, roles (`student`, `teacher`, `assistant`), statuses (`active`, `suspended`), mononym support (`last_name` optional), and normalizes timestamps (defaulting to `Pacific/Auckland` when no offset is provided) to UTC (`TIMESTAMPTZ`).
- **Batch Sync Engine (`src/Import/SyncEngine.php` & `EnrolmentRepository.php`)**: Buffers validated rows by configurable `BATCH_SIZE`, deduplicates intra-batch keys, prevents concurrent runs with PostgreSQL advisory locks (`pg_try_advisory_lock`), skips stale records, and performs idempotent upserts.
- **Reject Reporting (`src/Import/RejectWriter.php`)**: Streams invalid rows directly to `storage/rejects.csv` with line numbers and failure reasons.
- **Interfaces**: CLI runner (`bin/sync`), REST API (`public/index.php`), and React dashboard (`web/`).

```text
├── bin/
│   ├── sync                   # CLI runner (import, --dry-run, --format=text|json)
│   └── generate-benchmark.php # Synthetic 200k-row CSV generator for memory/speed testing
├── public/
│   └── index.php              # REST API router (/api/stats, /api/enrolments, /api/sync, /api/rejects)
├── sample/
│   └── enrolments_sample.csv  # Sample input CSV
├── src/
│   ├── Database/              # PDO connection factory (Connection) and schema setup (SchemaManager)
│   └── Import/                # CsvStreamReader, RowValidator, SyncEngine, EnrolmentRepository, RejectWriter
├── tests/                     # PHPUnit integration & validation matrix tests
└── web/                       # React + Vite dashboard
```

## Setup

1. **Clone the repository and create `.env`:**
   ```bash
   git clone [https://github.com/zenithwar/enrolmentSync.git](https://github.com/zenithwar/enrolmentSync.git)
   cd enrolmentSync
   cp .env.example .env
   ```

2. **Build and start all containers (`db`, `api`, `web`):**
   ```bash
   docker compose up -d --build
   ```
   This starts PostgreSQL 16 (`localhost:5432`), the PHP 8 REST API (`http://localhost:8000`), and the React + Vite frontend (`http://localhost:5173`).

3. **Check container status:**
   ```bash
   docker compose ps
   ```

## How to Run the UI

1. Ensure the Docker stack is running (`docker compose up -d`).
2. Open **`http://localhost:5173`** in your browser.
3. Upload a CSV file (such as `sample/enrolments_sample.csv`), toggle **Dry-run** to preview inserts/updates/rejects without touching PostgreSQL, and click **Run Sync**.
4. Use the search box and **Role** / **Status** filters to browse synced records, or click **Download Rejects CSV** if any rows were rejected.
5. Backend REST API endpoints available on **`http://localhost:8000`**:
   - `GET /api/health` — Service health check
   - `GET /api/stats` — Summary counts (users, courses, enrolments, active count, reject file status)
   - `GET /api/enrolments` — Paginated list (`?page=1&limit=15&search=&status=&role=`)
   - `POST /api/sync` — Multipart CSV upload (`file` + `dry_run`)
   - `GET /api/rejects` — Download latest `storage/rejects.csv`

## How to Run the CLI

With the containers up (`docker compose up -d`), run CLI commands inside the `api` container:

```bash
# 1. Dry-run preview (simulates sync without modifying PostgreSQL)
docker compose exec api php bin/sync import sample/enrolments_sample.csv --dry-run

# 2. Apply import to PostgreSQL (writes invalid rows to storage/rejects.csv)
docker compose exec api php bin/sync import sample/enrolments_sample.csv

# 3. Output machine-readable JSON summary
docker compose exec api php bin/sync import sample/enrolments_sample.csv --format=json

# 4. Optional: Generate and benchmark 200,000 rows (verified at 4 MB peak memory)
docker compose exec api php bin/generate-benchmark.php 200000
docker compose exec api php bin/sync import storage/benchmark_200k.csv
```

## How to Run Tests

With the containers up (`docker compose up -d`), run the PHPUnit suite:

```bash
docker compose exec api vendor/bin/phpunit
```

*(Note: `SyncEngineTest` truncates tables in `setUp()` for deterministic integration runs. Re-run `docker compose exec api php bin/sync import sample/enrolments_sample.csv` afterward if you want sample data repopulated in the UI).*

## Configuration

All runtime environment variables are configured via `.env` (copied from `.env.example`):

| Variable | Default | Description |
| :--- | :--- | :--- |
| `DB_HOST` | `db` (or `127.0.0.1`) | PostgreSQL host |
| `DB_PORT` | `5432` | PostgreSQL port |
| `DB_NAME` | `sync` | PostgreSQL database name |
| `DB_USER` | `sync` | PostgreSQL username |
| `DB_PASSWORD` | `sync` | PostgreSQL password |
| `BATCH_SIZE` | `500` | Number of validated rows buffered per batch before querying/upserting PostgreSQL |