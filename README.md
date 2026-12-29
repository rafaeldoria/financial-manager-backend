# Financial Manager Backend

The Laravel backend serves the JSON API. The starter exposes `GET /api/health` to check the PostgreSQL connection.

## Stack and layout

The backend uses Laravel 13, PHP, Composer, and PostgreSQL 17 through PDO. The current Composer lockfile requires PHP 8.4.1 or later. PHPUnit is available through the development dependencies.

- `bootstrap/app.php` registers API routes and configures JSON error responses for the API.
- `routes/api.php` defines the health endpoint. Application code belongs in `app/`.
- `database/migrations/` is the migration directory. `tests/` contains the Laravel test base and suite directories.

## Configuration

Use [`.env.example`](.env.example) as the template for `.env`. Configure `APP_KEY` and the PostgreSQL connection with `DB_CONNECTION=pgsql`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, and `DB_PASSWORD`. In the project Compose environment, PostgreSQL is reachable at `db:5432`, Compose supplies the database name and credentials, and the container generates the application key when `APP_KEY` is empty. Keep local secrets in `.env`.

## Commands

Run these commands from the backend directory with PHP and its extensions compatible with the lockfile and Composer. The running application also needs the `pdo_pgsql` extension.

| Command | Purpose |
| --- | --- |
| `composer install` | Install dependencies from the lockfile. |
| `php artisan key:generate` | Set the application key in the local `.env`. |
| `php artisan serve` | Start the Laravel development server. |
| `php artisan migrate` | Apply pending migrations to the configured database. |
| `composer test` | Run PHPUnit with the dedicated PostgreSQL test configuration. |
| `composer lint` | Check PHP style with Pint's default Laravel preset. |
| `composer analyse` | Analyse `app/` and `routes/` with PHPStan and Larastan at level 5. |

In a running project Compose environment, `docker compose exec backend php artisan migrate` is available from the Docker checkout.

Run `vendor/bin/pint` to apply style fixes. Review the diff after formatting.

## Tests

From the workspace root, run `docker compose --project-directory docker exec backend composer test` after starting the local environment. Compose supplies the test database settings and credentials from `docker/.env`. The default database and role are both named `app_local_test`. The role is not a superuser and cannot connect to the development database. See the [Docker test database setup](../docker/README.md#postgresql-test-database) for provisioning and credential changes.

Outside Compose, run `composer install` with development dependencies and copy `.env.example` to `.env` if needed. Use PHP with `pdo_pgsql` and a reachable PostgreSQL 17 instance. Set `DB_HOST` and `DB_PORT` for that instance. Export `DB_DATABASE` and `DB_USERNAME` for the development database and role, and `DB_TEST_DATABASE`, `DB_TEST_USERNAME`, and `DB_TEST_PASSWORD` for a provisioned test database and a non-superuser role that owns it. The CI workflow shows the minimal provisioning. Keep the password out of version control.

The PHPUnit bootstrap selects PostgreSQL (`pgsql`) with the test credentials and rejects missing credentials, reuse of the development database or role, and the `postgres` role before Laravel starts. `TestDatabaseTest` also checks that the test role is not a superuser. Tests that commit rows, such as the concurrency tests, clean up with `DELETE` in foreign-key order and keep the global categories. It uses a separate configuration cache path so it cannot load cached development settings.

## Production image

[`Dockerfile`](Dockerfile) builds the Fly.io image. CI builds it only when deploying, so run `tests/Container/cold-start.sh` after changing it. The script needs curl and Docker on a Linux host and no database. It checks that requests during a cold start are refused or answered by the application, never with 502, that SIGTERM and SIGINT stop the container cleanly, and that the container exits with an error when PHP-FPM does not start.

## Registration

The SPA gets `GET /sanctum/csrf-cookie` from its origin to initialize the session. It then sends `POST /api/register` with `Accept: application/json`, the URL-decoded `XSRF-TOKEN` cookie value in the `X-XSRF-TOKEN` header, and a JSON body with `email` and `password` strings. The endpoint uses Laravel's web middleware for sessions and CSRF checks.

| Status | Behavior |
| --- | --- |
| `201 Created` | Empty response. The account is created with an unverified email, Laravel sends the verification email, and the visitor remains signed out. A failure to send does not undo the account; it is logged by user id and exception class only. |
| `422 Unprocessable Content` | Laravel's JSON validation response contains `message` and an `errors` object with message arrays keyed by field. Email uniqueness is case-insensitive. |
| `419` | Laravel rejected the request for missing or invalid CSRF protection. |
| `429` | The client IP exceeded five registration attempts per minute. Wait according to `Retry-After`. |

Passwords are hashed with Laravel. The form accepts at least 8 characters and at most 72 bytes, excluding null characters. Run the migration and open the SPA at `/register`.

## Login

Use the same CSRF cookie and JSON headers as registration. Send `POST /api/login` with the account's `email` and `password`. After login, keep the new session cookie and make a same-origin `GET /api/user` request. Sanctum resolves the session on requests whose origin or referrer matches the request host, including the port. The proxy must preserve the public host.

| Status | Behavior |
| --- | --- |
| `204 No Content` | Login succeeded and Laravel regenerated the session. Accounts with an unverified email can sign in, but only to verify the address. |
| `401 Unauthorized` | Both unknown emails and incorrect passwords return the same generic credential error. An authenticated session is required for `GET /api/user`, which otherwise returns 401. |
| `419` | Laravel could validate neither the browser's same-origin fetch metadata nor a CSRF token from the session. |
| `422 Unprocessable Content` | The login body failed field validation. |
| `429 Too Many Requests` | After five credential failures from the same IP within a minute, further attempts are blocked until the cooldown expires. The response includes `Retry-After`. |

`GET /api/user` returns `200 OK` with the current user's `email` and `email_verified` (boolean).

The limiter uses Laravel's resolved client IP. Requests through the local Vite proxy share its IP and quota.

## Logout

`POST /api/logout` with the same CSRF cookie and headers ends the session: Laravel logs the user out of the `web` guard, invalidates the session, and regenerates the CSRF token. It answers `204 No Content` even when no session exists, and `419` without valid CSRF protection. The former session cookie no longer resolves a user.

## Email

Laravel's native mail transport sends the verification and password reset emails. They are sent synchronously; there are no queues or workers.

| Variable | Purpose |
| --- | --- |
| `APP_URL` | Public origin of the SPA. Verification and reset links start with it (`http://localhost:5173` in Compose, which derives it from `FRONTEND_PORT`). |
| `MAIL_MAILER` | `log` (default) writes each message to the application log, which Compose shows with `docker compose --project-directory docker logs backend`. `resend` sends through Resend. |
| `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME` | Sender. With `resend`, the address must belong to a domain verified in Resend, or be `onboarding@resend.dev`, which delivers only to the Resend account's own address. |
| `RESEND_API_KEY` | Resend API key. Required only with `MAIL_MAILER=resend`. Keep it in the untracked `.env`. |

After changing `.env` in Compose, run `docker compose --project-directory docker restart backend`. Automated tests use `Notification::fake()` and never contact Resend.

## Email verification

The verification email links to `GET /api/email/verify/{id}/{hash}?expires=…&signature=…`, a relative signed URL valid for 60 minutes and joined to `APP_URL`. The endpoint needs no session. It always redirects to the SPA: `/verify-email?status=verified` when the link is valid, including a link already used, and `/verify-email?status=invalid` when the signature, expiry, user, or hash does not match. It is limited to ten requests per minute per IP.

`POST /api/email/verification-notification` requires a session. It sends a new link to the signed-in user and answers `204`, also without sending when the address is already verified. It answers `503` when the email cannot be sent and `429` with `Retry-After` after six requests per minute for the user.

Every financial endpoint keeps the `verified` middleware: unverified users receive `403`. Production routing must send `/api/*` to Laravel and every other path, including `/verify-email` and `/reset-password/*`, to the SPA.

## Password recovery

`POST /api/forgot-password` with `email` always answers `200` with the same message, whether the address is unknown, unverified, throttled by Laravel's broker (one link per minute per user), or verified. Only a verified address receives the link, which is `APP_URL/reset-password/{token}?email=…`. A failure to send is logged by exception class only. The route is limited to five requests per minute per IP (`429` with `Retry-After`).

`POST /api/reset-password` with `token`, `email`, and `password` follows the registration password policy. Success answers `204`, the token cannot be used again, and the user's other sessions stop working on their next request. A wrong, expired (60 minutes), or used token and an unknown or unverified address all answer the same `422` error on `email`. The route is limited to five requests per minute per IP. Run `php artisan migrate` to create the `password_reset_tokens` table.

## Profile

`GET /api/profile` and `PATCH /api/profile` read and change the signed-in user's optional profile data. No route takes a user identifier. Both require a verified email and return `200 OK` with `data` holding `email`, `full_name`, `sex`, `birth_date`, `city`, and `state`. The read returns the `X-Session-Context` header that the write sends back, as described under [Financial accounts](#financial-accounts).

| Field | Accepted value |
| --- | --- |
| `full_name`, `city`, `state` | Text up to 255 characters. |
| `sex` | `female` or `male`. |
| `birth_date` | `YYYY-MM-DD`, from `1900-01-01` to today in the business time zone. |

Every field is optional. A `PATCH` changes only the fields it sends; `null` or an empty string clears one. Text is trimmed. Sending `email`, `password`, `email_verified_at`, or `user_id` answers `422` and changes nothing. Guests receive `401`, unverified accounts `403`, a missing or invalid CSRF token `419`, and a missing or stale session context `409`. `GET /api/user` does not include profile data.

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

### Credit card settings

Accounts include `has_credit_card` (boolean), `card_due_day`, and `card_best_purchase_day` (integers from 1 to 31, or `null`). `POST` and `PATCH` accept the three fields, and a `PATCH` with only card fields is valid. Omitted fields keep their values, so turning the card off keeps the stored days. While the card is on, both days are mandatory: a request that would leave one empty returns `422` on that field and changes nothing. Existing accounts have no card. Card settings change no entry and no balance.

`GET /api/accounts/{account}/card-due-date?purchase_date=YYYY-MM-DD` returns `{ "data": { "due_date": "YYYY-MM-DD" } }`, computed by the [card due date rule](../REQUIREMENTS.md#card-due-date-rule). It saves nothing. A missing account or another user's account returns `404`. An account without a card returns `422` on `account`, and a missing or invalid date returns `422` on `purchase_date`.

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

### Expense list

`GET /api/expenses` also accepts these optional query parameters. Income ignores them. Without them the response is unchanged: 20 expenses, newest ID first.

| Parameter | Accepted value |
| --- | --- |
| `per_page` | `10`, `25`, `50`, or `100`. Absent means 20. |
| `search` | Up to 100 characters. Part of the description, ignoring case and accents. `%` and `_` match literally. |
| `account_id`, `category_id` | Positive integer. Archived accounts are accepted. Another user's ID matches nothing. |
| `status` | `pending` or `paid`. |
| `purchase_from`, `purchase_to` | `YYYY-MM-DD`. Expenses without a purchase date are left out while either is set. |
| `expected_from`, `expected_to` | `YYYY-MM-DD`, over the expected payment (due) date. |

Filters combine with AND. Date ranges are inclusive and either end may be empty. An end before its start and any other invalid value answer `422` on that parameter. An empty filter is ignored. The response keeps `data.items`, `data.page`, and `data.has_more`.

### Expenses

`GET /api/expenses` and `GET /api/expenses/{id}` use the Income pagination and response format. Use the same fields for `POST /api/expenses` and `PATCH /api/expenses/{id}`, with `status: "paid"` and an actual payment date to record payment. Creation defaults to pending. A single-payment card purchase is one pending expense and is settled through its own detail. Both pending and paid expenses protect account and category links and block opening-balance changes. Pending expenses prevent archival.

Every creation of income, an expense, a transfer, or a recurring series requires a client-generated UUID in `submission_id`; it is rejected on updates. Retry a submission with the same UUID and details. A replay returns the existing record with `200`, and nothing is created or credited twice. Reusing a UUID with different details, or after deleting its record, returns `422` on `submission_id`. A refused request (validation or `negative_balance`) does not consume the UUID, so the confirmed retry can reuse it. Use a fresh UUID for each separate purchase, even when the details match. Installment plans keep their own `submission_id` column with the same rules.

Any change to a paid expense or a received income that would leave an account negative returns `422` with `code: "negative_balance"`, `resulting_balances` keyed by account ID and, when only one account is affected, `resulting_balance` as a decimal string. This covers recording or editing a payment and also editing, moving, reverting to pending, or deleting a received income. After the user confirms, repeat the request with that value in `confirmed_balance` (the entry's own account) or the map in `confirmed_balances`. The server rechecks the resulting balance and asks again if it is negative and has changed. Declining the confirmation leaves the entry and balance intact. Delete with `DELETE /api/expenses/{id}` or `DELETE /api/income/{id}` and `{"confirmed": true}`, plus `confirmed_balances` when confirming a negative balance.

#### Payment method

Expenses have an optional `payment_method`: `pix`, `debit_card`, or `credit_card`. Responses read `credit_card` whenever `is_credit_card` is true, otherwise the stored method, otherwise `null` (existing expenses, shown as "Not informed"). Income rejects the field.

- Sending `credit_card` sets `is_credit_card` and requires `purchase_date`. Sending `pix` or `debit_card` clears the flag. An `is_credit_card` that disagrees with `payment_method` returns `422`.
- Without `payment_method`, `is_credit_card` works as before: `true` replaces a stored method with the card, and `false` keeps a stored Pix or Debit Card.
- `credit_card` needs an account with a card only when the request creates that pairing: a new card expense, a switch to the card, or a card expense moved to another account. Otherwise it returns `422` on `payment_method`. Existing card expenses stay editable, payable, and deletable on accounts without card settings.
- The server saves the `expected_date` it receives and never recalculates it.

#### Repeat a card expense

Creates monthly copies of one credit card expense (`is_credit_card` true), pending or paid. Any other expense answers `422` on `entry`; another user's expense and income answer `404`.

- `GET /api/expenses/{id}/repetitions?count=N` changes nothing. It returns `count`, `amount`, `total_amount` (the sum of the new expenses), `occurrences` (`due_date` and `already_recorded`), and a `token`.
- `POST /api/expenses/{id}/repetitions` with `count`, `token`, and a fresh `submission_id` creates them in one transaction and answers `201` with `data.source_id` and `data.count`.
- `count` is an integer from 1 to 120. Due dates fall in the following months, counted from the original `expected_date`: the same day, or the last day of a shorter month. A date past the year 9999 is refused on `count`.
- Each copy is an ordinary pending expense with the original description, amount, account, category, and purchase date, and no link to the original. The original is not changed. The account does not need card settings, but it must be active.
- `already_recorded` marks a date that already has a card expense with the same account, category, amount, description, and purchase date. Confirming such a preview creates duplicates on purpose.
- The `token` covers the previewed values and flags. If they changed, the confirmation answers `422` on `token` and creates nothing: preview again.
- A retry with the same `submission_id` and `count` returns the same `201` and creates nothing, even if the original or a copy was deleted since. Reusing it for another expense or `count` returns `422` on `submission_id`.

### Transfers

`GET /api/transfers?page=1` returns up to 20 transfers in `data.items`, with `data.page` and `data.has_more`. Each transfer appears once with its ID, source and destination account IDs, exact amount, and operation date. `GET /api/transfers/{id}` returns its details.

Use `POST /api/transfers` to create and `PATCH /api/transfers/{id}` to replace a transfer. Supply `source_account_id`, `destination_account_id`, a positive BRL decimal string `amount`, and `operation_date` as `YYYY-MM-DD` on or before today in `America/Sao_Paulo`. Both accounts must be distinct, owned and active. `DELETE /api/transfers/{id}` requires `{"confirmed": true}` and returns `204`. All transfer operations retain the verified session, CSRF, and `X-Session-Context` conventions.

A change that reduces an affected account's balance below zero returns `422` with `code: "negative_balance"` and `resulting_balances`, keyed by account ID. After the user confirms, resend that map in `confirmed_balances`. The server checks the current result again while holding the account locks. A transfer protects both account links from deletion and opening-balance changes. An eligible archived account keeps its transfer history and must be reactivated before it can participate in a transfer or correction.

### Cash flow list and bulk payment

`GET /api/cash-flow/movements` accepts `per_page` (10, 25, 50, or 100; 20 when absent) and `purchase_from` and `purchase_to` (`YYYY-MM-DD`). The range is inclusive, either end may be empty, and it narrows the selected `month`. While it is set, the list and its subtotals hold only expenses with a purchase date inside it, so income and transfers are left out. `GET /api/cash-flow/summary` does not take the range.

`GET` and `POST /api/cash-flow/bulk-payment` accept the same range. Send the same `account_id`, `category_id`, `search`, `purchase_from`, and `purchase_to` to both: the `POST` recomputes the set under its filters and answers `422` on `expense_ids` when it differs from the confirmed one.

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
| `SESSION_SECURE_COOKIE` (defaults to `true` when `APP_ENV=production`) | The session cookie is HTTPS-only. |
| `SESSION_DRIVER=database`, `SESSION_LIFETIME=10080` (set in `fly.toml`) | Sessions live in the `sessions` table, so they survive machine stops and deploys. They expire after 7 days without activity, renewed by each request. |
| `CLIENT_IP_HEADER=Fly-Client-IP` (set in `fly.toml`), `ORIGIN_SECRET` (secret) | Rate limits count each client. See [Client address](#client-address). |
| `TRUSTED_PROXIES` (addresses or `*`) on a host without a client address header | Lets Laravel read the client address and HTTPS from forwarded headers. Leave it unset on Fly.io, which `CLIENT_IP_HEADER` covers. |
| `APP_URL` (the public HTTPS origin), `MAIL_MAILER=resend`, `MAIL_FROM_ADDRESS`, `RESEND_API_KEY` | Emailed links point to the real origin and the messages are delivered. See [Email](#email). |
| `LOG_LEVEL` above `debug`, and a log destination with limited access | Logs hold user identifiers; database errors are logged by code only. |

### Client address

Production requests reach Laravel through Vercel and then Fly.io, and the API also accepts direct requests. The address used by rate limits and sessions is resolved as follows:

- Fly.io reports who connected to it in `Fly-Client-IP` (`CLIENT_IP_HEADER`). For requests proxied by Vercel that is Vercel itself.
- Vercel reports the visitor in `X-Real-IP`. Laravel believes it only when `X-Origin-Secret` matches `ORIGIN_SECRET`.
- `X-Forwarded-For` is ignored while `CLIENT_IP_HEADER` is set.

Set the same random value as `ORIGIN_SECRET` in Fly.io (`fly secrets`) and as a Vercel environment variable of the frontend project, whose `vercel.json` adds the header to proxied `/api` requests. Redeploy the frontend after changing the variable. Without a matching secret, requests still work and all visitors proxied through the same Vercel address share one limit.

The concurrency tests need the `pcntl` and `posix` PHP extensions, which the Docker image and the CI job provide.

The migrations were reorganized before any release. A local database created from an earlier version must be rebuilt with `php artisan migrate:fresh`.

## Pending before production

- Deferred product features: the user time zone in the profile (FR-004) and password change (FR-005).
- Production configuration from the table above, and a first CI run of the concurrency tests on GitHub Actions.
- Email enumeration: registering an existing email answers `422`. Revisit with the profile work.
- An account whose email was never verified cannot recover its password, because recovery only goes to verified addresses (FR-003). The user can sign in and resend the verification email.
- Pruning `submissions` if its growth ever matters.

## Frontend follow-up

- Deleting a received income can answer `422 negative_balance`. Show the confirmation and resend `DELETE` with `confirmed_balances` (`frontend/src/entries/EntriesPage.jsx`).
- Every creation of income, expense, transfer, and recurring series sends a fresh UUID `submission_id`, reused only for retries of the same submission.
- Installment amounts: the last installment now absorbs the rounding difference.
- A new recurring series cannot start more than 10 years before today (`422` on `start_date`).
- `POST /api/cash-flow/prepare` answers `data.complete`. Repeat it until `true` before reading projections, which answer `422 projection_not_prepared` meanwhile.
