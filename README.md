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

These endpoints retain the same verified-email requirement, validation rules, and CSRF protection for writes. A missing account or an account owned by another user returns `404`. An opening-balance change is allowed for the accounts in this slice, which have no persisted financial links. Slices that introduce those links must enforce opening-balance eligibility before enabling their flows.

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
