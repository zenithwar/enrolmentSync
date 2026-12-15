# Architectural & Domain Decisions

This document lists every ambiguity and edge case found in the project brief and how each was resolved.

## 1. Mononyms (`last_name` Optional vs. `first_name` Mandatory)
- **Ambiguity:** The brief specifies `first_name` and `last_name` columns without clarifying whether single-name users (mononyms, common in Indonesia and several other countries) should be accepted.
- **Resolution:** `first_name` is strictly required, while `last_name` is optional (stored as `''` when omitted). If `last_name` is provided without `first_name`, the row is rejected (`Missing first_name`).

## 2. Timestamps Without Explicit Timezone Offsets
- **Ambiguity:** Incoming CSV timestamps may include an ISO-8601 offset (`+13:00`, `Z`) or omit the offset completely, and the brief does not specify a single fixed input timezone.
- **Resolution:** All timestamps are normalized and stored in UTC (`TIMESTAMPTZ` in PostgreSQL). When an offset is omitted, `RowValidator` parses the timestamp using its default timezone (`Pacific/Auckland`, injected via constructor) before converting to UTC. Invalid calendar dates (such as `2026-02-30`) are caught and rejected via `DateTimeImmutable::getLastErrors()`.

## 3. Duplicate `(email, course_code)` Rows Within the Same CSV File
- **Ambiguity:** A single CSV upload may contain multiple rows for the same `(email, course_code)` pair with different `source_updated_at` timestamps.
- **Resolution:** `SyncEngine` deduplicates rows inside each buffered batch by composite key (`email|course_code`) before querying PostgreSQL. The row with the latest `source_updated_at` is kept, while older duplicates in the same batch are counted under `stale_skipped`.

## 4. Stale Records and Identical Re-Runs
- **Ambiguity:** Out-of-order feeds may deliver older records than what is already stored in PostgreSQL, or re-deliver unchanged rows with the same `source_updated_at`.
- **Resolution:**
  - If `incoming.source_updated_at < existing.source_updated_at`, the row is skipped (`stale_skipped`) so older state never overwrites newer state.
  - If `incoming.source_updated_at >= existing.source_updated_at`, fields (`role`, `status`, `starts_at`, `ends_at`, `notes`, `first_name`, `last_name`) are compared. Identical rows are counted as `unchanged` without issuing unnecessary database updates (`WHERE ... IS DISTINCT FROM`).

## 5. Concurrent Sync Execution (CLI vs. Web UI)
- **Ambiguity:** Both the CLI (`bin/sync`) and the Web UI (`POST /api/sync`) can trigger imports against the same PostgreSQL database.
- **Resolution:** `EnrolmentRepository` acquires a PostgreSQL session-level advisory lock (`pg_try_advisory_lock`) at the start of `SyncEngine::run()` and releases it in a `finally` block so concurrent runs fail fast cleanly instead of causing race conditions.

## 6. Multi-Batch `--dry-run` Accuracy
- **Ambiguity:** On files larger than `BATCH_SIZE`, `--dry-run` does not write to PostgreSQL, yet subsequent batches in the same file still need to know whether an earlier batch would have inserted or updated a `(email, course_code)` key.
- **Resolution:** `SyncEngine` maintains an in-memory `$dryRunVirtualDb` map during `--dry-run` executions so insert, update, unchanged, and stale counts remain accurate across batch boundaries.

## 7. Memory Limit (< 128 MB) vs. Database Write Throughput
- **Ambiguity:** Loading large CSV files into arrays or executing row-by-row database queries either exceeds the 128 MB memory limit or severely degrades throughput.
- **Resolution:** `CsvStreamReader` yields one row at a time via `fgetcsv()`, `RejectWriter` streams invalid rows immediately to `storage/rejects.csv`, and `SyncEngine` buffers up to `BATCH_SIZE` rows (default `500`, configurable via `.env`) before flushing to PostgreSQL and resetting the batch array. Verified at **4 MB peak memory** on 200,000 rows.