# CLAUDE.md — InvoicePlane Development Guide

InvoicePlane is a self-hosted, open-source invoicing app built on **CodeIgniter 3** with HMVC
(`application/modules/`). It is **not** a Laravel application: there is no Artisan CLI, no
Eloquent ORM and no `.env` file. Configuration lives in `ipconfig.php`.

## Quick-start mental model

| Concept               | CI3 / InvoicePlane pattern                                                  |
|-----------------------|-----------------------------------------------------------------------------|
| Controller base       | `Admin_Controller` (auth required) · `Guest_Controller` · `Base_Controller` |
| Model                 | Extends `MY_Model` → `Response_Model`; Query Builder only — no raw SQL      |
| View output           | `html_escape($v)` / `htmlsc($v)` everywhere — never bare `echo $v`          |
| Helper loading        | `$this->load->helper('name')` (never `require`)                             |
| Input                 | `$this->input->post()` / `->get()` — never `$_POST` / `$_GET` directly      |
| Config                | Constants in `ipconfig.php` via `env()` helper; not `.env`                  |

## Non-negotiable security rules

These are documented fully in `AGENTS.md` and `.junie/guidelines.md`. Short form:

1. **No raw `$_SERVER['HTTP_REFERER']`** — use `get_safe_referer()` from `security_helper.php`.
2. **No filesystem scanning for templates** — use the `ALLOWED_*_TEMPLATES` constants in
   `Mdl_Templates` (prevents RCE).
3. **Sanitize before every `log_message()` call** — use `sanitize_for_logging()` or
   `hash('sha256', $value)` for sensitive data (prevents log injection / CWE-117).
4. **Validate every filename** — use `validate_safe_filename()` and
   `validate_file_in_directory()` before any filesystem operation on user-supplied names.
5. **`cookie_httponly` must stay `true`** — session cookies must not be accessible to JS.
6. **CSRF** — every state-changing POST form must include `<?php _csrf_field(); ?>` and the
   controller must call `ensure_valid_post_request()` or `verify_csrf_token()`.
7. **Never `mb_strlen` / `mb_substr` on binary data** (Cryptor / ciphertext).

## SOLID / DRY principles applied here

- **Single Responsibility**: one helper file per concern (`file_security_helper.php`,
  `security_helper.php`, `template_helper.php`).
- **Open/Closed**: extend `MY_Model` / `Response_Model` — don't edit base classes for
  module-specific behaviour.
- **Early returns**: preferred over deep nesting (see existing controllers as reference).
- **DRY**: if the same sanitization / validation logic appears in ≥ 3 places, extract it
  to the appropriate helper and write a unit test.

## Key helper functions (do not reinvent)

| Function                         | File                        | Purpose                            |
|----------------------------------|-----------------------------|------------------------------------|
| `sanitize_for_logging()`         | `file_security_helper.php`  | Strip `\r\n` before log_message()  |
| `hash_for_logging()`             | `file_security_helper.php`  | SHA-256 hash for sensitive values  |
| `validate_safe_filename()`       | `file_security_helper.php`  | Path-traversal + null-byte check   |
| `validate_file_in_directory()`   | `file_security_helper.php`  | Realpath directory confinement     |
| `sanitize_filename_for_header()` | `file_security_helper.php`  | CRLF-safe Content-Disposition      |
| `get_safe_referer()`             | `security_helper.php`       | Open-redirect-safe referer URL     |
| `verify_csrf_token()`            | `security_helper.php`       | Timing-safe CSRF check             |
| `validate_template_name()`       | `template_helper.php`       | Static-whitelist template check    |
| `sanitize_email_template_html()` | `html_sanitizer_helper.php` | HTML Purifier for email bodies     |

**IDOR guarding for invoices/quotes**: there is no shared `user_has_invoice_access()` /
`user_has_quote_access()` helper. Guest controllers instead scope every query inline with
`where_in('client_id', $this->user_clients)` and/or `url_key` matching — follow that same inline
pattern in new guest-facing code rather than inventing a wrapper function.

## Code style

- PSR-12 enforced by `vendor/bin/pint` (config: `pint.json`).
- Method names: `snake_case`; test methods: `it_<snake_case>` with `#[Test]`.
- No comments unless the *why* is non-obvious.

## Testing

### Quality gate before pushing

```bash
php -l <changed files>                  # syntax check; the php-lint workflow blocks parse errors
vendor/bin/phpunit                      # full suite, run on its own (see "One run at a time")
vendor/bin/pint                         # code style
vendor/bin/phpstan analyse              # static analysis (level 0, baseline in phpstan-baseline.neon)
php .claude/skills/config-parity-guard/audit.php   # every mutating endpoint is tested with CSRF on
```

After adding, removing or renaming test files, regenerate the class inventory, otherwise
`ClassCoverageInventoryTest` fails:

```bash
php -r 'require "tests/Support/ClassCoverageInventory.php"; $r = getcwd();
  file_put_contents("$r/tests/Support/class-coverage-inventory.md",
  ClassCoverageInventory::toMarkdown(ClassCoverageInventory::build($r)));'
```

### Test conventions

- Plain `\PHPUnit\Framework\TestCase` (unit) or `Tests\AbstractTestCase` (feature); no Laravel base classes.
- Method names `it_<snake_case>` with `#[Test]`; Arrange / Act / Assert sections.
- A test must be able to fail for the reason it names:
  - no `assertTrue(true)`, and no re-implementation of production logic inside a test;
  - no `assertTrue(function_exists(...))` / `class_exists(...)` / `method_exists(...)` standing
    in for a real assertion — that a dependency merely exists says nothing about whether it
    behaves correctly, and it is specifically checked for by `TestHonestyGuardTest`;
  - "renders without PHP errors" is not an assertion; assert on content or state;
  - a redirect test asserts the destination **and** the state change or a positive control
    (the same request succeeding for an authorised user);
  - security and money logic is mutation-checked: break the production code and confirm the
    test turns red;
  - when editing an existing test, re-read the whole method afterward, not just the diff —
    delete or rewrite any comment that still describes the behavior you just replaced. A stale
    comment claiming the test does less than it now does is worse than no comment at all.
  - **No hollow tests**: A test that checks "is a redirect" + "not a 404" without verifying the
    destination or state change is hollow — it passes even if the endpoint does nothing. Every
    test must verify the *right* thing happened:
    - **Arrange**: seed/set preconditions (logo exists, user is authorized, CSRF token valid)
    - **Act**: perform the operation
    - **Assert**: verify specific outcomes (state changed in DB, file deleted, correct redirect,
      success message present). Do not skip the state-change assertion.
- Every test method has explicit `/* Arrange */` / `/* Act */` / `/* Assert */` sections (or
  `/* Arrange: ... */`-style inline documentation on each). A test without them is not valid,
  full stop — not even for a one-line test.
- Use the harness instead of inventing helpers: `seedClient`, `seedInvoice`, `databaseInsert`,
  `assertDatabaseHas`, `actingAsAdmin`, `postWithValidCsrfToken`, `withEnvironment`,
  `withServer`, `withFiles` (`tests/AbstractTestCase.php`, `tests/Concerns/`).
- Model logic can be tested in-process with `tests/Concerns/UsesCodeIgniterModels.php`
  (real CI database driver, no HTTP round trip). Override `ciDatabaseName()` to target a
  scratch database, as `SetupModelInstallTest` does.
- External services are replaced by fakes in `tests/Fakes/` (`FakePaypalHttpClient`,
  `FakeStripeHttpClient`), armed through `PAYPAL_MOCK_RESPONSES` and `STRIPE_MOCK_RESPONSES`. Never call a live provider from a test.

### Where a new test goes: the class is named after the code, never after the bug

A bug, a review finding, a security advisory or a pull request does **not** get a test class
of its own. A test class belongs to one production unit and carries that unit's name. What was
wrong goes in the **method** name.

Before writing a test, find its class in this order and stop at the first hit:

1. **The class named after the unit you changed.**

   | You changed                      | The test goes in                                   |
   |----------------------------------|----------------------------------------------------|
   | a controller (`Clients.php`)     | `tests/Feature/<Area>/ClientsControllerTest`       |
   | an Ajax controller               | `tests/Feature/<Area>/ClientsAjaxControllerTest`   |
   | a model (`Mdl_clients.php`)      | `MdlClientsTest`                                   |
   | a helper (`client_helper.php`)   | `ClientHelperTest`                                 |
   | a library class (`Sumex.php`)    | `SumexTest`                                        |
   | a migration or `Mdl_setup`       | `SetupModelInstallTest`                            |

2. **An existing class that already tests that unit under another name** (`LegacyLoginAndActiveStatusTest`
   for the Sessions controller, `PdfStreamingTest` for `mpdf_helper.php`). Do not add to it as it is:
   rename it to the unit's name in the same change, fold in any sibling class for the same unit, and
   then add the method. A fix never leaves a misnamed class it touched.
3. **A new class, only when the unit has no test class at all.** Name it after the unit, as in
   the table. One production unit, one test class.

Further rules:

- A fix that touches two units adds a method to each unit's class, not a third class for the fix.
- A class name never contains an issue, PR or advisory number, a description of the defect, or
  a theme word: `Security`, `Regression`, `Hardening`, `Boundary`, `EdgeCases`, `Scope`,
  `Guard`, `Flow`, `Fix`.
- A rule that every controller must obey (auth guard, CSRF on every mutating route, frame
  headers) is tested in the class of the base controller that enforces it, with the routes as
  a data provider.
- A long test class is not a reason to split it by bug. Split by production unit or not at all.
- Count before you commit: a fix that adds or extends a test class file under `tests/` whose name is
  not a production unit's name is not ready. Fakes and fixtures are not test classes.

### How the feature harness works

`AbstractTestCase::request()` runs the application in a clean-environment subprocess
(`tests/Integration/bin/request.php`) and returns an `HttpResponse` carrying the status,
headers, body and the final session contents (`session()`, `sessionValue()`,
`sessionActive()`).

- `headers_list()` is empty under the CLI SAPI. The harness therefore records redirect targets
  itself and reads security headers from `$GLOBALS['ip_security_response_headers']`
  (set in `bootstrap/kernel.php`).
- Authenticated requests need `user_auth_version` and `user_credential` in the session
  (`HMAC-SHA256(password_hash, ENCRYPTION_KEY)`). `actingAs()` / `actingAsAdmin()` bind both
  from the stored `ip_users` row; any new `actingAs*()` helper must do the same, otherwise
  every request redirects to `sessions/login` (307). Session values are strings
  (`user_type => '1'`).
- To reproduce one request by hand, use the same clean environment:

```bash
PAYLOAD=$(php -r 'echo base64_encode(json_encode(["method"=>"GET","uri"=>"/clients","query"=>[],"post"=>[],"session"=>["user_id"=>"1","user_type"=>"1","user_email"=>"admin@test.local","user_language"=>"system"],"ajax"=>false]));')
env -i CI_TEST_REQUEST="$PAYLOAD" php tests/Integration/bin/request.php
```

### Environment setup

Two supported setups. Both use MariaDB, the only supported test database, with the server's own default `sql_mode`
(`STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION`), as a user's server has it.
Never set `sql_mode=''` to make a test pass: it hides every query and insert the default mode rejects. A test that needs
another mode (for example `ONLY_FULL_GROUP_BY`) uses `Tests\Concerns\SwitchesSqlMode`.

**Docker (ivpldock).** Run phpunit inside the containers, never on the host: the `mariadb`
hostname only resolves inside the Docker network. The Makefile defaults
`DOCKER_PROJECT_DIR` to `/var/www/projects/exprmt`; pass the real mount point:

```bash
make docker-test        DOCKER_PROJECT_DIR=/var/www/projects/invoiceplane/ivplv1
make docker-test-suite  SUITE=Unit DOCKER_PROJECT_DIR=...
make docker-test-filter FILTER=Session DOCKER_PROJECT_DIR=...
make docker-phpstan     DOCKER_PROJECT_DIR=...
```

`docker-db-prepare`, the sandbox script and both workflows build the schema through `Mdl_Setup::install_tables()` and
`upgrade_tables()` (`tests/Support/build-test-db.php`): the SQL files and the PHP `upgrade_*()` steps run as on an
installation, and a failing statement stops the build. A half-built schema shows up as `Expected row in [ip_*] not found`
or `Table ... doesn't exist` across many tests; re-run the prepare step.

**Sandbox (no Docker).**

```bash
bash tests/Support/sandbox-mariadb.sh     # install/start MariaDB, build (through Mdl_Setup) and seed invoiceplane_test, write ipconfig.php
bash tests/Support/sandbox-bootstrap.sh   # install phpunit and the phpstan phar under .sandbox-tools/
env -u DB_HOSTNAME -u DB_PORT -u DB_DATABASE -u DB_USERNAME -u DB_PASSWORD \
  php .sandbox-tools/punit/vendor/bin/phpunit --bootstrap tests/bootstrap.php
php .sandbox-tools/phpstan.phar analyse --memory-limit=1G
```

Both scripts are idempotent. In the sandbox, Composer's dist downloads (`api.github.com`,
`codeload.github.com`) are blocked and `apt` is unavailable, so use `--prefer-source` and
`--ignore-platform-req=ext-bcmath`; the bootstrap script already does. State lives in the
gitignored `.sandbox-tools/`.

### One run at a time

phpunit truncates the shared test database. Never start a second run, or touch the database,
while a full run is in progress. If tests suddenly fail with "MariaDB is unreachable" or a
wall of 307 redirects, the database was stopped (the sandbox reaps `mysqld_safe`), not the
code: re-run `sandbox-mariadb.sh` and retry.

### Do not export `DB_*`

The phpunit parent reads its database settings through `env()`, which only reads `$_ENV`.
With `variables_order=GPCS`, exported variables land in `getenv()` but not `$_ENV`, and
Dotenv's `createImmutable` then refuses to load the `ipconfig.php` values. `env('DB_USERNAME')`
becomes `null`, the connection is denied, and every DB-backed test is **skipped** instead of
failing. A run with zero failures but a large skip count is therefore not green: check the skip
count. The same applies to CI: keep `DB_*` out of the job-level `env:` of the phpunit step.

### Known traps when merging `develop` into `prep/v180`

A blunt "develop wins" conflict resolution strategy breaks things that look unrelated to the
actual conflict, because `prep/v180` carries fixes of its own in the same files. Recorded here
after a merge (#1706) first went green on the second attempt, having started red (3 failures,
625 skipped):

- **`config.php`.** Taking develop's whole file wholesale drops `prep/v180`'s tested
  `resolve_session_save_path()` wiring and the `#1601` test-mode `csrf_regenerate` toggle —
  `SessionSavePathResolverTest` then fails. Keep `prep/v180`'s `config.php`; develop's only
  unique change there (the `SESS_SAVE_PATH` line) is already superseded by that helper.
- **`application/modules/users/controllers/Users.php`.** Taking develop's whole file pulls in
  an unqualified `$this->load->model('mdl_user_clients')` (→ "Unable to locate the model" on
  `delete_user_client`) and drops `user_einvoice_identifier` from the self-edit session
  refresh. Keep develop's `Mdl_Users::is_primary_administrator()` authorization consolidation,
  but restore both of those from `prep/v180`'s version.
- **`UserAuthorizationService`.** Once `Users::form()` uses develop's inline
  `is_primary_administrator()` check, this class and its unit test become dead code — delete
  both, and drop `application/modules/users/services/` from the composer classmap (a classmap
  entry for a directory with no files left breaks `composer install` autoload generation).
- **625 skipped, not failed.** See "Do not export `DB_*`" above — a masked DB run looks like a
  clean pass unless you check the skip count.
- Regenerate `tests/Support/class-coverage-inventory.md` (see the command above) after any of
  this — removing `UserAuthorizationService`'s test changes the file-to-test mapping.

### Line coverage (PCOV)

`tests/Support/class-coverage-inventory.md` is only a name search. For executed-line coverage,
including code that feature tests run in the request subprocess:

```bash
PCOV_SO=/path/to/pcov.so bash tests/Support/coverage/run.sh [phpunit args]
```

The `pcov` extension has to be built from `github.com/krakjoe/pcov` with `phpize`; see the
script header. Output is a ranked list of the least-covered files. Playwright E2E is not
included, and files that no test loads are estimated. Run it on its own, like the full suite.

### Static analysis

PHPStan runs at level 0 with `phpstan.neon`. CodeIgniter 3 has no autoloader, so
`tests/Support/phpstan-bootstrap.php` defines the path constants and loads every helper, and
`tests/Support/phpstan-ci-stubs.php` declares the CI system functions. If code calls a new CI
system function, add its signature to the stubs file instead of baselining `function.notFound`.
A clean run reports `[OK] No errors`.

**Never pass individual file paths to `phpstan analyse`.** Run it with no path arguments
(`phpstan analyse` / `.sandbox-tools/phpstan.phar analyse --memory-limit=1G`) so it resolves
`phpstan.neon`'s configured `paths` and autoload bootstrap. Scoping to specific files bypasses
that bootstrap — PHPUnit attributes and project-defined functions/classes then look undefined,
producing errors that are artifacts of the invocation, not real findings. To check only your
changed files, run the full-project analysis and compare against `phpstan-baseline.neon`,
or filter the full run's output by path — don't narrow the command's own argument list. The
same applies on an upstream-only branch without a `tests/` dir: if `phpstan.neon` fails there
(a config path resolving to a missing directory), that's a config/branch mismatch, not a code
defect — fall back to `php -l` + Pint instead of trying to work around it with file-scoped
`analyse` calls.

## Multi-PR workflow (prep/v180 + upstream)

When creating paired PRs (tests for prep/v180, implementation for upstream):

1. **Clarify requirements upfront**:
   - prep/v180 PR needs BOTH implementation + comprehensive tests
   - upstream PR needs ONLY implementation (no tests)

2. **Study existing patterns before writing code**:
   - Read similar test files to understand conventions (`#[Test]` per method, not just class)
   - Know that adding tests requires regenerating `tests/Support/class-coverage-inventory.md`
   - Verify all code patterns match the codebase style

3. **Batch the work (single-go approach)**:
   - Checkout both branches locally
   - Add implementation code to both branches
   - Add comprehensive tests to prep/v180 branch only
   - On prep/v180: regenerate class coverage inventory
   - `php -l` syntax check on all changed PHP files
   - Commit both branches with complete, verified code
   - Create both PRs in parallel

4. **Verify before pushing**:
   - `php -l application/**/*.php tests/**/*.php` — catch syntax errors
   - Review test file structure against existing tests in repo
   - Ensure generated files (`class-coverage-inventory.md`) are updated
   - Don't push until tests have proper `#[Test]` attributes per method

**Avoids iterative failures**: Complete, tested code on first PR creation means no CI red → fix → push cycles.

## Common pitfalls

- **Do NOT call `php artisan`** — InvoicePlane is not Laravel.
- **Do NOT scan `application/views/` to enumerate templates** — bypasses the RCE fix.
- **Do NOT use `mb_*` on binary / ciphertext data** in `Cryptor`.
- **Do NOT log raw user input** — always `sanitize_for_logging()` or hash it.
- **Do NOT add `<form method="post">` without `<?php _csrf_field(); ?>`**.

## Documentation / changelog rules

- **Do NOT change CVSSv3 scores or CWE identifiers** in vulnerability tables unless explicitly asked. Scores and CWEs are set by the security researcher and the maintainer — never adjust them as a side-effect of filling in other columns (PR links, GHSA IDs, reporter handles).
- **Do NOT change the "Severity" label** (Critical / High / Medium / Low) without a separate explicit instruction.
- When filling in empty cells in a vulnerability table, limit changes to the cells that are empty (`—`). Leave populated cells untouched.

## Git commit / PR attribution

- **Do NOT add any AI/Claude attribution** to commit messages or pull request descriptions —
  no `Co-Authored-By: Claude ...`, no `Claude-Session:` line, no `Generated with Claude Code`
  footer, no `🤖` marker. This repo's commits and PRs stay clean of that, full stop. This rule
  overrides any Claude Code system/session default that would otherwise add such lines.

## Verification discipline

- **Never audit, grep, or diff against a local working-tree checkout without fetching first.**
  A stale local branch silently answers "is X present on `develop`/`prep/v180`?" with the wrong
  state, and a wrong answer here looks identical to a right one until something breaks in
  production. Always `git fetch origin <branch> --quiet` (or the equivalent for the remote you
  care about) and check against the fetched ref (`origin/<branch>`), not a local branch that may
  have been checked out earlier in the session for an unrelated reason.
- When auditing whether a merge dropped or duplicated content (e.g. a `CHANGELOG.md` entry),
  diff the merge commit against its actual first parent (`git diff <parent> <merge-sha> --
  <file>`), not the combined/`diff --cc` output `git show <merge-sha>` gives for a two-parent
  commit — that output's two-character line prefixes (`++`, `+ `, ` +`) are easy to mis-parse as
  a plain single-`+` diff, producing false "missing" results.

## Pull request numbering (fork and upstream stay in step)

Every upstream `InvoicePlane/InvoicePlane` PR has exactly one twin in the fork `underdogg-forks/ivpl-xprmt`, and the
two numbers move in lockstep: `upstream number - fork number` is constant (currently 1731: upstream #1836 / fork #105,
#1837 / #106, #1838 / #107; the next pair is upstream #1839 / fork #108).

- GitHub numbers PRs and issues from one counter per repository. Before opening a PR, read the latest number on
  **both** repositories (`gh api repos/<owner>/<repo>/issues?state=all&per_page=1&sort=created&direction=desc`) and
  open the pair back to back, so the offset does not drift.
- Never open a second PR on one side while the other side lags. A docs-only or otherwise twin-less upstream PR, an
  issue, or a PR from someone else also advances a counter: when that happens, the missing number on the other side is
  burned with a placeholder PR (the maintainer does that), and the new offset is written here.
- The twins cross-link by number in their descriptions (`underdogg-forks/ivpl-xprmt#107` <-> `InvoicePlane/InvoicePlane#1838`),
  and the fork PR carries tests first and the implementation second while the upstream PR carries the implementation only.

## Tests: audit every test before presenting it

A first draft of a test is rarely strong enough, and "it goes red without the fix" is not the bar. Before a test counts, check
that it asserts, as applicable:

- **the status** and, for a refusal, **the reason shown** (so a 403 cannot come from something else, such as a missing CSRF token);
- **nothing leaked** in the body (names, keys, tokens) and **stored state unchanged** (a read endpoint must not write);
- **a positive control that proves the right thing was served** (its own key, not the other gateway's; the owner and the primary
  administrator served, not only the attacker refused);
- **the other request shapes**: other HTTP methods, casing, a valid key with the feature disabled, boundary and non-integer ids,
  a user that is still being created;
- **a structural check** where a request cannot see the property (the public methods of a controller, undefined language keys,
  functions newer than the PHP baseline).

A status-code-only test is a draft. Sweep the whole class of the problem, not only the reported instance, and prove the test by
removing the guard (one-line mutants) before the change is called done. This is the `scrutinizer` skill in short.

## Claims must come from the exact artifact

PR bodies, commit messages and changelog entries that state what a test, an old release, a browser or a
CI run did ("fails 6 of 7 without the fix", "renders the same", "pre-existing failure", "safe") must come
from running the exact artifact in the tree under test: the old code taken whole from git, never a
trimmed or retyped copy; one worktree per branch with its own `vendor/`. Say what was checked and what
was not. See `.claude/skills/exact-evidence/SKILL.md` (`run-against-ref.sh` swaps the real old file in).

## Extended documentation

- `AGENTS.md` — full agent instructions and security rules
- `.github/copilot-instructions.md` — Copilot / AI coding conventions
- `.junie/guidelines.md` — detailed security patterns and code-review checklist
- `.github/improvements.md` — future enhancement ideas
