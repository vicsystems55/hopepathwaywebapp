# Monthly staff supervision

Administrators can open a staff profile and choose **Generate supervision**, select a month and confirm. A new active session is scheduled for the first day of that month. No placeholder answers are created. The staff member can then open **My supervision**, choose the session, answer the current questions and submit.

Generation reuses an existing session for the same staff member and month. It never resets a completed session, replaces its answers or deletes older schedules. If legacy data contains several schedules in the month, the latest scheduled date and then highest ID wins; all other records remain intact. A transaction locks the staff record while checking and creating the month to serialize concurrent generation requests on the application's transactional database tables.

A new session requires at least one nonempty supervision question. Session questions come from the current question bank; this feature does not add a historical wording snapshot. If the set of question IDs changes during completion, submission requires the staff member to reopen and review the session. Edits to wording under an unchanged ID are not independently detected. Historical responses remain visible with the question relation available in the current database, including missing-question and duplicate-response warnings. The separate historical archive remains the place to read backup snapshots.

Staff see only sessions linked to their own staff record. Newest schedules appear first and older sessions remain available through pagination. Submission must answer every current nonempty question exactly once. Zero is accepted as response text. Completed and other closed sessions are read-only and cannot be submitted again. Optional notification failure does not undo a successfully saved session.

## Production deployment

Deploy both backend and frontend and clear stale Laravel route/configuration caches:

```bash
git pull origin main
php artisan optimize:clear
```

No database migration or new dependency is required. Existing staff account linking and the question bank must already be configured. Ensure the PHP runtime serving the API has the database driver enabled. Confidential archive records are unrelated to generation and are not imported or changed by these operations.

## Console generation

From the Laravel project directory, use an existing linked staff login email:

```bash
php artisan supervision:generate staff@example.test --month=2026-12
```

If `--month` is omitted, the command uses the current month in `Europe/London`. The command matches exactly one existing staff-role user and exactly one linked staff record. It refuses missing or ambiguous logins and never creates an account or invents a staff link. Repeating it for the same month returns the existing session. Output contains only record identifiers, month, status and answer count.

## API

- `POST /api/admin/staff-records/{staffRecord}/supervisions`, authenticated admin with `supervision.manage`, accepts `{ "month": "YYYY-MM" }`. Returns 201 for creation or 200 for reuse, with `message`, `created`, `month`, `questions_count` and `data` (schedule including `answers_count`).
- `GET /api/staff/supervisions` returns the authenticated staff member's paginated schedules, newest date and ID first.
- `GET /api/staff/supervisions/{schedule}` returns `data` (schedule with saved answers and question relations), `questions` (current nonempty bank for active sessions, empty otherwise) and `editable`.
- `POST /api/staff/supervisions/{schedule}/answers` accepts `{ "answers": [{ "supervision_question_id": 1, "answer": "Response text" }] }`. It returns the completed schedule, `questions: []` and `editable: false`. Missing/duplicate/unexpected/blank responses return 422; closed sessions return 409; another staff member's session returns 404.

Sensitive successful responses are marked `Cache-Control: no-store, private`.

## Verification

```bash
php artisan test --filter=MonthlySupervisionTest
php artisan route:list --path=supervisions
```

Tests create synthetic records only on an isolated in-memory SQLite connection. They cover admin role and permission enforcement, month boundaries, idempotent reuse, preserved completed records, own-session restrictions, question loading, pagination, full-answer validation, zero responses, immutable completion, optional notification failure and safe command identity resolution. Production MySQL concurrency should be assessed against its deployed transactional table configuration.
