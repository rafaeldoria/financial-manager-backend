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

Run these commands from the backend directory when developing outside Compose. Use a PHP installation compatible with the lockfile, Composer, and the PDO MySQL extension.

| Command | Purpose |
| --- | --- |
| `composer install` | Install dependencies from the lockfile. |
| `php artisan key:generate` | Set the application key in the local `.env`. |
| `php artisan serve` | Start the Laravel development server. |
| `php artisan migrate` | Apply pending migrations to the configured database. The starter has no migrations. |
| `composer test` | Clear cached configuration and run the Laravel test command. |

In a running project Compose environment, `docker compose exec backend php artisan migrate` is available from the Docker checkout.

The time zone endpoint has a database-free feature test. [`phpunit.xml`](phpunit.xml) configures in-memory SQLite. The MySQL persistence test setup is pending.
