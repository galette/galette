# Review guidelines

Guidelines for automated code review (CodeRabbit, Qodo). Development
instructions live in AGENTS.md.

Be concise and factual. Report only issues worth fixing; skip praise and
style preferences.

## All files

Report only what this pull request causes: a problem the change introduces,
breaks, or makes reachable where it was not before, pointing at the changed
line responsible. Do not report pre-existing problems the change does not touch.
If the pull request changes no logic, expect to report nothing.

Do not report failures that need an unlikely chain of events, such as
concurrent administration operations or file metadata collisions within the
same second. Do not ask for tests of a cache or an optimization that leaves
results unchanged.

Do not report what the CI already enforces: PHP-CS-Fixer, PHPCS, PHPStan and
Rector, with the configurations of the repository. PHPCS already enforces doc
blocks.

Security: if the change fixes a vulnerability exploitable in a released version
(missing rights check, IDOR, XSS, SQL injection, CSRF, authentication bypass),
post a single neutral sentence asking the author to close the pull request and
report it privately with GitHub's "Report a vulnerability" button, in the
Security tab of the repository. Never describe the vulnerability or how to
exploit it: review comments are public.

A change to PHP, JavaScript or Twig code that fixes a bug or adds a feature
should come with a test that fails without it. Documentation, configuration
and CI files need no test.

## Not to review

- `galette/vendor/`, `galette/lang/`, `galette/docs/apidocs/`
- `*.min.js`, `*.min.css`
- `composer.lock`, `package-lock.json`
- `tests/fixtures/`

## PHP code (`galette/lib/**/*.php`)

Galette supports both MySQL/MariaDB and PostgreSQL: SQL must work on both.

Laminas DB does not use prepared statements here; Db::execute() builds the SQL
string. User input must go through Laminas predicates or quoted values, never
string concatenation. A Laminas Sql\Expression passed to where() is silently
ignored. On PostgreSQL, an error aborts the whole transaction; nested Laminas
transactions have no savepoint, so an inner rollback cancels the outer one.

Check the return value of load() before any rights check such as canShow():
those return true on an object that was not loaded.

The session object ($this->session, RKA\Session) implements __isset() with
array_key_exists(): unlike a plain array, a key set to null is still isset().
Read session values with ??, clear them with unset(), never by assigning null.

Html::clean() is meant for rich HTML; a plain text field needs strip().

Translatable strings use _T(), _Tn(), _Tx() or _Tnx() with numbered placeholders
(%1$s, never named ones), preceded by a //TRANS: comment explaining them.

## Routes (#[Route] attributes on controllers)

Routes are declared with #[Route] attributes on controller methods, or on the
class for an inherited method (handler: names it). Access control is set there:
requiresAuth (true by default) adds Authenticate, which then requires a matching
entry in includes/core_acls.php; middleware: adds others (PublicPages...). Flag
any new or changed route whose access level differs from the controller intent.

## Templates (`galette/templates/**/*.twig`)

Twig strict_variables is only enabled in debug mode: a variable the template
uses but the controller does not pass silently renders empty in production,
and kills the page in debug. Check every new variable is passed.

Flag output marked |raw unless its content is sanitized before.

## Database changes

Every schema change must be in `galette/lib/Galette/Core/Db/Schema/CoreSchema.php`
(new instances) and in a migration, in `galette/lib/Galette/Migrations/` (existing
ones). A migration can run again when interrupted, and never reads `CoreSchema`.
Scripts in `galette/install/scripts/` are frozen. Table names always use the configured prefix.
Upgrades are only supported from the last stable release.

## Tests (`tests/`)

Tests run on both MySQL and PostgreSQL. Tests that assert on messages must not
depend on the locale of a fixture member (some of them are not English).
