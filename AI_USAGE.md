# AI Usage Notes

## Where AI Tools Helped
I used AI coding assistants (Gemini / Claude) as a pair-programming tool to accelerate boilerplate scaffolding and initial setup, including:
- Initial Docker Compose configuration (`db`, `api`, `web`) and PostgreSQL schema DDL (`src/Database/SchemaManager.php`).
- PostgreSQL `INSERT ... ON CONFLICT DO UPDATE ... WHERE ... IS DISTINCT FROM` upsert statements and `pg_try_advisory_lock` concurrency wrappers (`src/Import/EnrolmentRepository.php`).
- Initial REST API routing (`public/index.php`), React + Vite dashboard scaffolding (`web/src/`), synthetic 200k-row CSV generator (`bin/generate-benchmark.php`), and PHPUnit test templates (`tests/`).
- Structuring and refining the English phrasing of project documentation (`README.md` and `DECISIONS.md`) based on my implementation and AI generated code review notes.

## Where AI Output Was Wrong or Needed Correcting (and How I Noticed)

1. **Overly Restrictive First & Last Name Validation (`src/Import/RowValidator.php`)**
   - **What was wrong:** AI generated name validation requiring both `first_name` and `last_name` to be non-empty (`if ($firstName === '' || $lastName === '')`).
   - **How I noticed:** While reviewing `RowValidator.php` line by line against real-world naming cases (mononyms), I saw that users with a single name would be wrongly rejected. I changed the rule so `last_name` is allowed to be empty, while `first_name` remains mandatory (`if ($firstName === '')`), including when `last_name` is filled.

2. **Rigid `final class` Declarations (`src/Import/`)**
   - **What was wrong:** AI declared service classes (`RowValidator`, `SyncEngine`, etc.) as `final class`.
   - **How I noticed:** During manual code review of the `src/Import/` classes, I noticed `final` makes the classes less flexible for extension, mocking, or subclassing in tests, so I replaced `final class` with standard `class` declarations.

3. **Hardcoded Batch Size (`src/Import/SyncEngine.php`)**
   - **What was wrong:** AI hardcoded the batch size directly inside `SyncEngine` instead of exposing it as configuration.
   - **How I noticed:** While auditing how `SyncEngine` segments and delivers data per batch to balance memory usage and database throughput, I refactored the constructor to read `BATCH_SIZE` from `.env` (defaulting to `500`) so it can be tuned per environment without modifying code.

4. **Mixed Languages & Uncapitalized Enum Values in React (`web/src/App.jsx`)**
   - **What was wrong:** AI generated the React (Vite) frontend with mixed English and Indonesian field labels/messages, and displayed raw lowercase database enum values (`student`, `teacher`, `assistant`, `active`, `suspended`) directly in the table.
   - **How I noticed:** When running and testing the dashboard locally at `http://localhost:5173`, I spotted the mixed-language labels and lowercase role/status cells. I standardized all UI copy to English and capitalized the first letter of displayed enum values in the presentation layer while preserving lowercase values for API filter queries.