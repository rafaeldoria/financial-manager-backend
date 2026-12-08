# Financial Manager Backend

The Laravel backend serves the JSON API. The starter exposes `GET /api/health` to check the MySQL connection.

## Stack and layout

The backend uses Laravel 13, PHP, Composer, and MySQL through PDO. The current Composer lockfile requires PHP 8.4.1 or later. PHPUnit is available through the development dependencies.

- `bootstrap/app.php` registers API routes and configures JSON error responses for the API.
- `routes/api.php` defines the health endpoint. Application code belongs in `app/`.
- `database/migrations/` is the migration directory. `tests/` contains the Laravel test base and suite directories.

## Configuration

Use [`.env.example`](.env.example) as the template for `.env`. Configure `APP_KEY` and the MySQL connection with `DB_CONNECTION=mysql`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, and `DB_PASSWORD`. In the project Compose environment, MySQL is reachable at `db:3306`, Compose supplies the database name and credentials, and the container generates the application key when `APP_KEY` is empty. Keep local secrets in `.env`.

## Commands

Run these commands from the backend directory with PHP and its extensions compatible with the lockfile and Composer. The running application also needs PDO MySQL.

| Command | Purpose |
| --- | --- |
| `composer install` | Install dependencies from the lockfile. |
| `php artisan key:generate` | Set the application key in the local `.env`. |
| `php artisan serve` | Start the Laravel development server. |
| `php artisan migrate` | Apply pending migrations to the configured database. |
| `composer test` | Run PHPUnit with the dedicated MySQL test configuration. |
| `composer lint` | Check PHP style with Pint's default Laravel preset. |
| `composer analyse` | Analyse `app/` and `routes/` with PHPStan and Larastan at level 5. |

In a running project Compose environment, `docker compose exec backend php artisan migrate` is available from the Docker checkout.

Run `vendor/bin/pint` to apply style fixes. Review the diff after formatting.

## Tests

From the workspace root, run `docker compose --project-directory docker exec backend composer test` after starting the local environment. Compose supplies the test database settings and credentials from `docker/.env`. The default schema and account are both named `app_local_test`. See the [Docker test database setup](../docker/README.md#mysql-test-database) for provisioning and credential changes.

Outside Compose, run `composer install` with development dependencies and copy `.env.example` to `.env` if needed. Use PHP with PDO MySQL and a reachable MySQL instance. Set `DB_HOST` and `DB_PORT` for that instance. Export `DB_DATABASE` and `DB_USERNAME` for the development schema and account, and `DB_TEST_DATABASE`, `DB_TEST_USERNAME`, and `DB_TEST_PASSWORD` for the provisioned test schema and account. Keep the password out of version control.

The PHPUnit bootstrap selects MySQL with the test credentials and rejects missing credentials, reuse of the development schema or account, and the root account before Laravel starts. It uses a separate configuration cache path so it cannot load cached development settings.

## Registration

The SPA gets `GET /sanctum/csrf-cookie` from its origin to initialize the session. It then sends `POST /api/register` with `Accept: application/json`, the URL-decoded `XSRF-TOKEN` cookie value in the `X-XSRF-TOKEN` header, and a JSON body with `email` and `password` strings. The endpoint uses Laravel's web middleware for sessions and CSRF checks.

| Status | Behavior |
| --- | --- |
| `201 Created` | Empty response. The account is created with an unverified email and the visitor remains signed out. |
| `422 Unprocessable Content` | Laravel's JSON validation response contains `message` and an `errors` object with message arrays keyed by field. Email uniqueness is case-insensitive. |
| `419` | Laravel rejected the request for missing or invalid CSRF protection. |
| `429` | The client IP exceeded five registration attempts per minute. Wait according to `Retry-After`. |

Passwords are hashed with Laravel. The form accepts at least 8 characters and at most 72 bytes, excluding null characters. Run the migration and open the SPA at `/register`.

## Login

Use the same CSRF cookie and JSON headers as registration. Send `POST /api/login` with the account's `email` and `password`. After login, keep the new session cookie and make a same-origin `GET /api/user` request. Sanctum resolves the session on requests whose origin or referrer matches the request host, including the port. The proxy must preserve the public host.

| Status | Behavior |
| --- | --- |
| `204 No Content` | Login succeeded and Laravel regenerated the session. Accounts with an unverified email can sign in during this increment. |
| `401 Unauthorized` | Both unknown emails and incorrect passwords return the same generic credential error. An authenticated session is required for `GET /api/user`, which otherwise returns 401. |
| `419` | Laravel could validate neither the browser's same-origin fetch metadata nor a CSRF token from the session. |
| `422 Unprocessable Content` | The login body failed field validation. |
| `429 Too Many Requests` | After five credential failures from the same IP within a minute, further attempts are blocked until the cooldown expires. The response includes `Retry-After`. |

`GET /api/user` returns `200 OK` with an object containing the current user's `email`.

The limiter uses Laravel's resolved client IP. Requests through the local Vite proxy share its IP and quota.

## Financial accounts

Successful Accounts and Categories reads return an `X-Session-Context` header. Send that value with writes based on the read, alongside the standard CSRF header. A missing or stale context returns `409` for an authenticated, verified user. Discard the previous data and reload before allowing another write.

Use the same-origin Sanctum session established by login. Both endpoints require a verified email. For creation, send the CSRF cookie and header described under [Registration](#registration).

| Request | Success response |
| --- | --- |
| `GET /api/accounts` | `200 OK` with a `data` array containing the signed-in user's accounts, newest first. |
| `POST /api/accounts` | `201 Created` with the created account in `data`. Send a JSON object containing `name` and `opening_balance`. |

Each returned account has `id`, `name`, and `current_balance`. Amounts are BRL decimal strings with exactly two decimal places and a period separator. For example, send `"opening_balance": "1234.56"`. Negative values and zero are accepted. The name is required and limited to 255 characters. The amount accepts up to 13 digits before the decimal separator. Laravel derives the owner from the authenticated session and rejects a supplied `user_id`. For this slice, the current balance equals the persisted opening balance.

Both endpoints return `401` for guests and `403` for signed-in users with unverified email. Invalid input returns Laravel's `422` field errors. Writes use Laravel's CSRF protection and may return `419` when verification fails.

Account responses also include `status`. In this increment all accounts are `active`, including unlinked accounts with a zero balance. Archive and reactivation operations are deferred to the [ACCOUNTS-004 future integrations](../TASKS.md#accounts-004--archive-and-reactivate-a-financial-account).

### Edit a financial account

| Request | Success response |
| --- | --- |
| `GET /api/accounts/{account}` | `200 OK` with the owner's account in `data`, including `opening_balance` for the edit form. |
| `PATCH /api/accounts/{account}` | `200 OK` with the updated account in the same shape. Send at least one of `name` and `opening_balance`. Omitted fields keep their existing values. |

These endpoints retain the same verified-email requirement, validation rules, and CSRF protection for writes. A missing account or an account owned by another user returns `404`. An opening-balance change is allowed while the account has no financial links. A linked account still accepts a separate name update.

### Delete a financial account

Send `DELETE /api/accounts/{account}` without a body after the user confirms. The request uses the same verified session and CSRF protection as account creation and returns `204 No Content` on success. A missing account or an account owned by another user returns `404`.

All accounts in this slice are free of financial links, regardless of opening balance. Before adding any financial links, the relevant slices must enforce deletion eligibility at write time and return feedback the SPA can show. See the future integration criteria in [ACCOUNTS-003](../TASKS.md#accounts-003--delete-an-account-without-financial-links).

## Categories

Use the same-origin Sanctum session and a verified email. Writes require the CSRF cookie and header described under [Registration](#registration).

- `GET /api/categories` returns `200` with `{ "data": [...] }` containing the shared predefined catalog and only the signed-in user's custom categories.
- `POST /api/categories` accepts a nonblank `name` (up to 255 characters) and a `type` of `income` or `expense`. It returns `201` with `{ "data": {...} }`. Ownership comes from the session. A supplied `user_id` is rejected.

Each category contains `id`, `name`, `type` and `origin` (`predefined` or `custom`). Guests receive `401`, users with unverified email receive `403`, and invalid input returns Laravel's `422` field errors. A write with invalid CSRF protection may return `419`.

- `GET /api/categories/{id}` returns a custom category owned by the signed-in user as `{ "data": {...} }`.
- `PATCH /api/categories/{id}` accepts a nonblank `name` (up to 255 characters) and returns the updated category with `200`. A supplied `type` or `user_id` is rejected.

Both routes return `404` for unknown IDs, predefined categories, and custom categories belonging to another user.

Send `DELETE /api/categories/{id}` with JSON `{"confirmed": true}` after the user confirms. The request uses the verified session and CSRF protection for writes. An owned custom category is removed with `204 No Content`. Missing or invalid confirmation returns `422` without deleting it. Unknown IDs, predefined categories, and another user's custom categories return `404`.

### Income

`GET /api/income?page=1` returns `data.items`, `data.page` and `data.has_more`. Each page contains up to 20 entries, newest ID first. `GET /api/income/{id}` returns one entry. Reads and writes apply the same verified session, CSRF, and `X-Session-Context` rules as Accounts.

Send `POST /api/income` to create or `PATCH /api/income/{id}` to replace editable fields. Supply `description`, positive BRL `amount` as a decimal string such as `"12.34"`, `account_id`, `category_id`, and `expected_date` as `YYYY-MM-DD`. Creation defaults to `status: "pending"`; updates require a status. Use `"received"` with an `actual_date` on or before today to record receipt. Pending clears the actual date. A pending response includes `due` (`overdue`, `today`, or `future`) based on `America/Sao_Paulo`. Confirm deletion with `DELETE /api/income/{id}` and `{"confirmed": true}`. Missing or inaccessible IDs return `404`, invalid fields or references return `422`, and successful deletion returns `204`.

Accounts include `can_archive`; detail also includes `opening_balance_editable`. Linked income prevents account deletion, opening-balance changes, and deletion of its category. `POST /api/accounts/{id}/archive` and `POST /api/accounts/{id}/reactivate` return updated account details. Archiving requires financial links, a zero current balance, and no pending entries. Archived accounts retain their history and must be reactivated before entry changes.

### Expenses

`GET /api/expenses` and `GET /api/expenses/{id}` use the Income pagination and response format. Use the same fields for `POST /api/expenses` and `PATCH /api/expenses/{id}`, with `status: "paid"` and an actual payment date to record payment. Creation defaults to pending. A single-payment card purchase is one pending expense and is settled through its own detail. Both pending and paid expenses protect account and category links and block opening-balance changes. Pending expenses prevent archival.

Every creation of income, an expense, a transfer, or a recurring series requires a client-generated UUID in `submission_id`; it is rejected on updates. Retry a submission with the same UUID and details. A replay returns the existing record with `200`, and nothing is created or credited twice. Reusing a UUID with different details, or after deleting its record, returns `422` on `submission_id`. A refused request (validation or `negative_balance`) does not consume the UUID, so the confirmed retry can reuse it. Use a fresh UUID for each separate purchase, even when the details match. Installment plans keep their own `submission_id` column with the same rules.

Any change to a paid expense or a received income that would leave an account negative returns `422` with `code: "negative_balance"`, `resulting_balances` keyed by account ID and, when only one account is affected, `resulting_balance` as a decimal string. This covers recording or editing a payment and also editing, moving, reverting to pending, or deleting a received income. After the user confirms, repeat the request with that value in `confirmed_balance` (the entry's own account) or the map in `confirmed_balances`. The server rechecks the resulting balance and asks again if it is negative and has changed. Declining the confirmation leaves the entry and balance intact. Delete with `DELETE /api/expenses/{id}` or `DELETE /api/income/{id}` and `{"confirmed": true}`, plus `confirmed_balances` when confirming a negative balance.

### Transfers

`GET /api/transfers?page=1` returns up to 20 transfers in `data.items`, with `data.page` and `data.has_more`. Each transfer appears once with its ID, source and destination account IDs, exact amount, and operation date. `GET /api/transfers/{id}` returns its details.

Use `POST /api/transfers` to create and `PATCH /api/transfers/{id}` to replace a transfer. Supply `source_account_id`, `destination_account_id`, a positive BRL decimal string `amount`, and `operation_date` as `YYYY-MM-DD` on or before today in `America/Sao_Paulo`. Both accounts must be distinct, owned and active. `DELETE /api/transfers/{id}` requires `{"confirmed": true}` and returns `204`. All transfer operations retain the verified session, CSRF, and `X-Session-Context` conventions.

A change that reduces an affected account's balance below zero returns `422` with `code: "negative_balance"` and `resulting_balances`, keyed by account ID. After the user confirms, resend that map in `confirmed_balances`. The server checks the current result again while holding the account locks. A transfer protects both account links from deletion and opening-balance changes. An eligible archived account keeps its transfer history and must be reactivated before it can participate in a transfer or correction.

### Recurring entries

`GET /api/recurrences?page=1` lists the owner's series. `GET /api/recurrences/{id}` returns one series. To create with `POST /api/recurrences`, supply `type` (`income` or `expense`), `description`, positive decimal-string `amount`, `account_id`, `category_id`, `frequency` (`weekly`, `monthly`, or `yearly`), `start_date`, and optional `end_date`. Dates use `YYYY-MM-DD`.

A new series must start no earlier than 10 years before today; a larger start date returns `422`. `POST /api/cash-flow/prepare` creates the due occurrences through the month end, at most 1,000 per request, and answers `data.complete`: repeat it until it is `true`. A failure leaves nothing behind.

`GET /api/cash-flow/summary` and `GET /api/dashboard/summary` return `422` with `code: "projection_not_prepared"` while an active series still has unprepared occurrences through the period end. `POST /api/recurrences/{id}/occurrences` accepts a required `through` date and optional `page`. It resolves up to 120 missing scheduled dates per request. Repeat with the same bound until `data.complete` is true. `data.items`, `data.page` and `data.has_more` describe the current page. Pending rows are bounded by expected date, and settled rows by actual date. The occurrence IDs belong to the ordinary income or expense endpoint; an individually deleted occurrence cannot be regenerated.

Preview with `POST /api/recurrences/{id}/preview` and `action: "cancel"`, or `action: "edit"` with a `replacement` containing the series fields. Confirm with `PATCH /api/recurrences/{id}` sending the same request plus the preview's `data.token`. A stale preview returns a `422` field error and leaves the series unchanged. The existing type remains fixed. Earlier pending and settled entries stay in the history. Verified sessions, CSRF, and `X-Session-Context` follow the existing protected API.

### Installment purchases

`POST /api/installments` creates a plan with `description`, `total_amount` (positive BRL decimal string), `installment_count` (1 to 120, with at least one cent per installment), `first_date` (`YYYY-MM-DD`), `account_id`, `category_id`, and a client-generated UUID `submission_id`. The plan and all expense installments are created in one transaction. Installments split the total in cents, with the regular amount rounded down to the cent and the last installment absorbing the difference (BRL 100.00 in three installments is 33.33, 33.33 and 33.34). Each installment is dated monthly from `first_date` and stays pending until settled through the ordinary expense endpoints. Replaying the same `submission_id` with the same fields returns the existing plan. Reusing it with different fields returns `422`.

`GET /api/installments?page=1` lists plans, `GET /api/installments/{id}` returns one, and `GET /api/installments/{id}/items?through=YYYY-MM-DD` returns the installments due through that date. The plan's `account_id`, `category_id`, and `description` are the original values. A plan edit changes only the pending installments due today or later, and the plan row keeps the original values. Those references protect the original account and category, while the changed installments protect their new ones. `POST /api/installments/{id}/preview` with `action` set to `cancel`, or to `edit` with a `replacement`, returns the affected installments and a token. Confirm with `PATCH /api/installments/{id}` by resending the same body with `token`. A stale token returns `422` and changes nothing.

## Production settings

None of these is applied by the local `.env.example`. Set them in the production environment before the first release:

| Setting | Why |
| --- | --- |
| `APP_ENV=production`, `APP_DEBUG=false`, a generated `APP_KEY` | No debug pages and a unique encryption key. |
| `SESSION_SECURE_COOKIE` (defaults to `true` when `APP_ENV=production`), `SESSION_DRIVER` shared by all instances (`database` or `redis`) | The session cookie is HTTPS-only and survives more than one instance. |
| `TRUSTED_PROXIES` (addresses or `*`) when a proxy or load balancer terminates TLS | Without it the client IP behind the proxy is wrong, so login and API rate limits count every user together, and HTTPS is not detected. |
| `LOG_LEVEL` above `debug`, and a log destination with limited access | Logs hold user identifiers; database errors are logged by code only. |

The concurrency tests need the `pcntl` and `posix` PHP extensions, which the Docker image and the CI job provide.

The migrations were reorganized before any release. A local database created from an earlier version must be rebuilt with `php artisan migrate:fresh`.

## Pending before production

- Deferred product features: email verification, logout, password recovery, and the profile with the user time zone (FR-004).
- Production configuration from the table above, and a first CI run of the concurrency tests on GitHub Actions.
- Email enumeration: registering an existing email answers `422`. Revisit with the verification flow.
- Pruning `submissions` if its growth ever matters.

## Frontend follow-up

- Deleting a received income can answer `422 negative_balance`. Show the confirmation and resend `DELETE` with `confirmed_balances` (`frontend/src/entries/EntriesPage.jsx`).
- Every creation of income, expense, transfer, and recurring series sends a fresh UUID `submission_id`, reused only for retries of the same submission.
- Installment amounts: the last installment now absorbs the rounding difference.
- A new recurring series cannot start more than 10 years before today (`422` on `start_date`).
- `POST /api/cash-flow/prepare` answers `data.complete`. Repeat it until `true` before reading projections, which answer `422 projection_not_prepared` meanwhile.
