# Backend modules

The backend is a single Laravel application organized by domain. Place module
code under `app/Modules/<ModuleName>` in the corresponding
`App\Modules\<ModuleName>` namespace. The existing Composer PSR-4 mapping
covers these namespaces. Create a module directory when it has code to house.

## Ownership

| Module | Responsibilities |
| --- | --- |
| `Identity` | User registration, email verification, authentication, password recovery and changes, and profile data including the user's IANA time zone. Establishes the authenticated identity used for ownership checks (FR-001–FR-006). |
| `Accounts` | Financial accounts and their lifecycle, opening, current and projected balances, and transfers between a user's accounts. Owns account and transfer records (FR-007–FR-011, FR-054). |
| `Entries` | Income, expenses, and categories. Owns entry and category records, entry status and dates, recurring schedules, installments, and income and expense history (FR-012–FR-028). |
| `Reporting` | Dashboard summaries, monthly totals, charts, spending by category, and the unified movement history and its filters. Uses authorized operations from the modules that own the underlying financial records (FR-029–FR-040). |

## Communication

- Each module owns its business rules and persistence. Use the owning module's
  Public API for every cross-module read or write. Invoke authorized operations
  in-process through Laravel's service container. Inject concrete operations
  unless an interface or explicit binding addresses a concrete need.
- Restrict direct access to a module's models, tables, and implementation to
  that module. Keep dependencies acyclic and use in-process calls between
  modules. Review the direction of dependencies and the placement of public
  operations when implementing the first cross-module flow.
- Enforce FR-006 on all user-owned financial reads and writes, including lists,
  reports, and supplied resource IDs. Module operations exposed to other
  callers enforce the same authorization and invariants as HTTP requests.
- Keep operations requiring immediate financial consistency synchronous.
  Apply both effects of a transfer in a single database transaction.

## Laravel layout

Create `Http/Controllers`, `Http/Requests`, `Models`, `Actions`, `Services`,
or `PublicApi` inside a module when its code needs them. Controllers coordinate
HTTP requests, Form Requests validate input, and Actions or Services hold
business rules when an operation warrants them. Use Eloquent for persistence
within the owning module.

Keep routes in `routes/`, migrations in `database/migrations/`, configuration
in `config/`, and tests in `tests/Feature/` or `tests/Unit/`. Verify financial
data isolation with at least two users for features that access private data.
Run persistence tests against a dedicated MySQL database separate from the
development database.
