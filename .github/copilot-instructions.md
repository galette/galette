# Galette Copilot Agent Instructions

## Project Overview
Galette is a membership management web application for non-profit organizations, released under GPLv3. It provides features for managing members, contributions, transactions, mailings, and more. The project is primarily written in PHP with Twig templates and includes JavaScript/CSS frontend assets.

**Repository:** https://github.com/galette/galette/
**Documentation:** https://doc.galette.eu/
**Documentation Repo:** https://github.com/galette/galettedoc (reStructuredText, Sphinx, ReadTheDocs)
**Main Branch:** `develop` (development), `master` (stable releases)

See also `AGENTS.md` for project instructions.

## Technology Stack
- **Backend:** PHP (see `galette/includes/sys_config/versions.inc.php` for `GALETTE_PHP_MIN`) with Slim Framework
- **Frontend:** JavaScript, Gulp for asset compilation, Semantic UI
- **Templating:** Twig
- **Database:** MySQL/MariaDB or PostgreSQL (see `GALETTE_MYSQL_MIN`, `GALETTE_PGSQL_MIN` in versions.inc.php)
- **Dependency Management:**
  - PHP: Composer (note: `vendor/` is at `galette/vendor/`, not project root)
  - JavaScript: npm
- **Testing:** PHPUnit with pcov for coverage
- **Code Quality:** PHPStan, PHP-CS-Fixer, PHPCS, Rector

## Repository Structure

### Root Directory Files
- `composer.json` - PHP dependencies
- `package.json` - Node.js dependencies
- `gulpfile.js` - Build tasks for frontend assets
- `.php-cs-fixer.dist.php` - PHP-CS-Fixer configuration
- `.phpcs.xml` - PHP CodeSniffer configuration
- `phpstan.neon` - PHPStan static analysis configuration
- `rector.php` - Rector refactoring configuration
- `semantic.json` - Semantic UI configuration
- `composer-dependency-analyser.php` - Dependency analysis tool
- `CONTRIBUTING.md` - Contribution guidelines
- `LICENSE.md` - GPL-3.0 license
- `README.md` - Project readme
- `SECURITY.md` - Security policy

### Key Directories
- **`galette/`** - Main application code
  - `galette/lib/` - Core PHP libraries
  - `galette/templates/` - Twig templates
  - `galette/webroot/` - Public web root (entry point)
  - `galette/config/` - Configuration files
  - `galette/data/` - Data storage (writable)
  - `galette/lang/` - Translations
- **`tests/`** - PHPUnit test suite
- **`ui/`** - Frontend source files (Semantic UI customization)
- **`bin/`** - Executable scripts
  - `bin/install_deps` - Install all dependencies (Composer + npm) - **USE THIS**
  - `bin/console` - Galette console tool (includes `install` command for database setup)
- **`patches/`** - Patches applied to Composer dependencies
- **`stubs/`** - IDE helper stubs
- **`.github/`** - GitHub workflows and CI/CD configuration

## Build & Development Setup

### Prerequisites
- **PHP:** see `GALETTE_PHP_MIN` in `galette/includes/sys_config/versions.inc.php`
- **PHP Extensions Required:**
  - ctype, dom, fileinfo, filter, gd, gettext, iconv, intl, mbstring, pdo (pdo_mysql or pdo_pgsql), session, SimpleXML (optional: curl, openssl)
  - **pcov** (for code coverage - optional): `pecl install pcov`
- **Node.js:** Latest LTS recommended (for npm/gulp)
- **Composer:** 2.x
- **Database:** MySQL/MariaDB or PostgreSQL (see versions.inc.php)

### Initial Setup Commands

**IMPORTANT: The project provides a convenient script for dependency installation:**

```bash
# Install all dependencies (Composer + npm) - RECOMMENDED
bin/install_deps

# This script is used in CI and handles both:
# - composer install --no-interaction
# - npm install
```

**Note:** If you encounter permission errors, do NOT use `sudo`. Instead, check directory permissions for `vendor/` and `node_modules/` directories.

**After dependencies are installed, build frontend assets:**
```bash
# Build production assets
npm run build

# OR for development with watch mode:
npm run dev
```

## Build Commands

### Composer (PHP Dependencies)

**Important:** When updating dependencies or adding new ones, use the correct PHP version.
`php --version` will give you the information. You can also check for the presence of the `php82`, `php83`, `php84` etc commands.

Composer files are at the root of the project, but the `vendor/` directory is located at `galette/vendor/`.

```bash
# Install dependencies (production)
composer install --no-dev --optimize-autoloader

# Install dependencies (development)
composer install

# Update dependencies
composer update

# Update a specific package
composer update vendor/package-name
```

### NPM/Gulp (Frontend Assets)
```bash
# Install Node dependencies
npm install

# Build production assets (minified)
npm run build

# Build development assets with watch mode
npm run dev

# Alternative: using gulp directly
npx gulp build      # Production build
npx gulp watch      # Development with file watching
```

**Build Artifacts:** Built assets are output to `galette/webroot/themes/classic/ui/` and `galette/webroot/themes/classic/plugins/`.

## Testing

### Running PHPUnit Tests

**Prerequisites:** A database is **required** to run tests. Galette supports both MySQL/MariaDB and PostgreSQL.

**Database Setup for Tests:**

```bash
# Install/configure database using command line installer
bin/console install [options]

# Required parameters (check bin/console install or .github/workflows/*.yml for exact usage):
# - Database type (mysql or pgsql)
# - Database host
# - Database name
# - Database user
# - Database password
# - Admin username and password
# See GitHub Actions workflows for example parameters
```

**Running Tests:**

```bash
# Run all tests on MySQL/MariaDB
DB=mysql galette/vendor/bin/phpunit --test-suffix=.php tests/Galette/

# Run all tests on PostgreSQL
DB=pgsql galette/vendor/bin/phpunit --test-suffix=.php tests/Galette/

# Run specific test file
DB=mysql galette/vendor/bin/phpunit --test-suffix=.php tests/Galette/Core/SpecificTest.php

# Run with coverage (requires pcov extension) - for local development
DB=mysql galette/vendor/bin/phpunit --test-suffix=.php --coverage-filter galette/lib --coverage-html tests/coverage tests/Galette/

# Run with coverage for CI (clover format for Codecov)
DB=mysql galette/vendor/bin/phpunit --test-suffix=.php --coverage-filter galette/lib --coverage-clover tests/clover.xml tests/Galette/
```

**Test Configuration:** `phpunit.xml` in root directory

**Important Notes:**
- The `DB` environment variable is **required** - it specifies which database type to test against
- Always use `--test-suffix=.php` flag when running tests
- Tests use the configured database - ensure it's accessible and properly initialized
- Database must be installed via `bin/console install` before running tests
- Database user needs full privileges: CREATE, DROP, INSERT, UPDATE, DELETE, SELECT
- **Code Coverage:** Galette uses **pcov** (not Xdebug) for coverage. Install with: `pecl install pcov`
  - Coverage is filtered to `galette/lib` directory only
  - Use `--coverage-html tests/coverage` for local HTML reports
  - Use `--coverage-clover tests/clover.xml` for CI integration with Codecov

**Known Issues:**
- Tests require a properly configured and initialized database - they will fail without it
- If tests fail with "Class not found" errors, run `composer dump-autoload`
- Make sure the database user has sufficient privileges (CREATE, DROP, INSERT, UPDATE, DELETE, SELECT)
- For code coverage, **pcov** is required (not Xdebug). Install with `pecl install pcov` if needed
- Coverage output directory (`tests/coverage` or location of `tests/clover.xml`) should be writable

## Code Quality & Linting

### PHP-CS-Fixer (Code Style)
```bash
# Check code style (dry-run)
vendor/bin/php-cs-fixer fix --dry-run --diff

# Fix code style issues
vendor/bin/php-cs-fixer fix

# Fix specific directory
vendor/bin/php-cs-fixer fix galette/lib/
```

**Configuration:** `.php-cs-fixer.dist.php` (PSR-12 based)
**Important:** ALWAYS run PHP-CS-Fixer before committing PHP code changes.

### PHPCS (PHP CodeSniffer)

Some changes done by Rector/PHP-CS-Fixer can cause PHPCS issues. Run `phpcbf` as last step.

```bash
# Check code standards
vendor/bin/phpcs

# Check specific directory
vendor/bin/phpcs galette/lib/

# Auto-fix where possible (run as last step)
vendor/bin/phpcbf
```

**Configuration:** `.phpcs.xml`

### PHPStan (Static Analysis)
```bash
# Run static analysis
vendor/bin/phpstan analyse

# Run with specific level (0-9, or max)
vendor/bin/phpstan analyse --level=max

# Generate baseline for existing issues
vendor/bin/phpstan analyse --generate-baseline
```

**Configuration:** `phpstan.neon`
**Note:** PHPStan errors should be fixed, not ignored, unless adding to baseline for legacy code

### Rector (Automated Refactoring)
```bash
# Dry-run (preview changes)
vendor/bin/rector process --dry-run

# Apply refactoring
vendor/bin/rector process

# Process specific directory
vendor/bin/rector process galette/lib/
```

**Configuration:** `rector.php`
**Warning:** Always review Rector changes before committing. Run tests after applying Rector rules.

## GitHub Actions CI/CD

### Workflow Files Location
`.github/workflows/` directory contains CI configurations:
- `ci-linux.yml` - Main CI pipeline for Linux
- Other workflow files for specific checks

### CI Pipeline Overview
The CI runs on every push and pull request. It performs:
1. **PHP Compatibility Check** (multiple PHP versions: 8.3 → 8.5)
2. **Install Dependencies** - Via `bin/install_deps`
3. **Database Setup** - Using `bin/console install` with test database
4. **NPM Build** - Build frontend assets
5. **PHPUnit Tests** - Run test suite with `DB=mysql galette/vendor/bin/phpunit --test-suffix=.php tests/Galette/`
6. **Code Quality Checks:**
   - PHPStan static analysis
   - PHP-CS-Fixer style check
   - PHPCS code standard check

### Running CI Checks Locally (Recommended Before Push)
```bash
# 1. Install dependencies
bin/install_deps

# 2. Set up test database
bin/console install [options]
# See .github/workflows/*.yml for example parameters

# 3. Build assets
npm run build

# 4. Run tests (choose your database)
DB=mysql galette/vendor/bin/phpunit --test-suffix=.php tests/Galette/
# OR for PostgreSQL:
# DB=pgsql galette/vendor/bin/phpunit --test-suffix=.php tests/Galette/

# 5. Check code quality
vendor/bin/phpstan analyse
vendor/bin/php-cs-fixer fix --dry-run
vendor/bin/phpcs
```

**Critical:** If any of these commands fail locally, the CI will also fail. Fix all issues before pushing.

## Common Workflows & Patterns

### Adding a New Feature
1. Create feature branch from `develop`: `git checkout -b feature/my-feature develop`
2. Install dependencies: `bin/install_deps`
3. Set up test database: `bin/console install [options]` (if not already done)
4. Make code changes in appropriate directory (`galette/lib/`, `galette/templates/`, etc.)
5. If modifying frontend: Update files in `ui/` and run `npm run build`
6. Add/update tests in `tests/`
7. Run quality checks: PHPStan, PHP-CS-Fixer, PHPCS (`phpcbf` last)
8. Run tests: `DB=mysql galette/vendor/bin/phpunit --test-suffix=.php tests/Galette/`
9. Commit with meaningful message following project conventions

### Fixing a Bug
1. Create bugfix branch from appropriate base (`develop` or `master`)
2. Add regression test in `tests/` that reproduces the bug
3. Fix the bug
4. Verify test now passes: `DB=mysql galette/vendor/bin/phpunit --test-suffix=.php tests/Galette/`
5. Run full test suite and quality checks
6. Commit and create PR

### Modifying Database Schema
1. Change the structure in `galette/install/scripts/mysql.sql` and `pgsql.sql`, and in `galette/lib/Galette/Core/Db/Schema/CoreSchema.php`; `CoreSchemaTest` fails when they differ
2. Add the update to `galette/install/scripts/sql/upgrade-to-<version>-mysql.sql` and `-pgsql.sql`, run by `galette/install/scripts/upgrade-to-<version>.php`
3. Test migration on clean database and on existing database with data
4. Update relevant model classes
5. Add tests for new schema changes
6. Test on both MySQL and PostgreSQL if possible

### Modifying Frontend
1. Edit files in `ui/` directory (NOT in `galette/webroot/`)
2. Build: `npm run build`
3. Test in browser
4. For development, use watch mode: `npm run dev`
5. Built files appear in `galette/webroot/themes/classic/ui/`

## File Permissions & Directories

**Writable Directories Required:**
- `galette/config/` - During installation only (remove write access after install)
- `galette/data/` - Must always be writable (attachments, cache, logs, photos, exports, imports, files, tempimages)

**Security Note:** In production, expose ONLY `galette/webroot/` to the web server. All other directories should be outside the web root or protected by .htaccess.

## Common Issues & Solutions

### Composer Install Fails
**Issue:** `composer install` fails with memory limit error
**Solution:** `php -d memory_limit=512M $(which composer) install`

### NPM Build Fails
**Issue:** `npm run build` fails with "Cannot find module"
**Solution:** Delete `node_modules/` and `package-lock.json`, then run `npm install` again

### PHPUnit Tests Fail with Database Errors
**Issue:** Tests fail with "Connection refused", "Access denied", or "Database not found"
**Solution:**
1. Ensure database server is running (MySQL/MariaDB or PostgreSQL)
2. Install/initialize the test database: `bin/console install [options]`
3. Grant necessary permissions to database user (CREATE, DROP, INSERT, UPDATE, DELETE, SELECT)
4. Verify the `DB` environment variable matches your database type: `DB=mysql` or `DB=pgsql`

### PHP-CS-Fixer Changes Too Many Files
**Issue:** PHP-CS-Fixer wants to modify many files after checkout
**Solution:** This is expected if switching branches. Run `vendor/bin/php-cs-fixer fix` and commit the style fixes

### Coverage Doesn't Work
**Solution:** Install pcov (not Xdebug): `pecl install pcov` then verify with `php -m | grep pcov`

## Development Best Practices

### Code Style
- Follow PSR-12 coding standard
- Use type declarations for all method parameters and return types
- Document classes and public methods with PHPDoc blocks
- Keep methods focused and under 50 lines when possible

### Testing
- Write tests for all new features
- Aim for high coverage on business logic
- Use meaningful test names: `testMethodDoesExpectedThingWhenCondition()`
- Mock external dependencies in unit tests

### Git Workflow
- Branch from `develop` for new features
- Use descriptive branch names: `feature/add-member-export`, `fix/email-validation`
- Write clear commit messages explaining WHY, not just WHAT
- Squash commits before merging if there are many small "fix" commits
- Keep PRs focused - one feature or fix per PR

### Storing Renderable Values

Any value a user or an administrator types and that Galette later renders — a page, a PDF, an e-mail — is sanitized **on the way in**, not only at output. `Galette\Util\Html` has one method per nature of field:

- **`Html::clean()`** when the value *may* contain HTML markup — a mailing body, a document comment, a PDF model header, `pref_footer`, `pref_mail_sign`. The markup is purified: what comes back is safe to render, and the template may keep its `|raw`.
- **`Html::strip()`** when the value must *not* contain HTML markup — a text preference, a mail subject or body. The markup is removed and the text comes back as text, never as entities: Twig escapes it on output, and escaping it here too would show `&amp;` to the reader.

Three things to know before picking a call site:
- `clean()` drops every `id` attribute. Pass `keep_ids: true` where they are load-bearing — a PDF model's CSS selects on them.
- CSS is not HTML. Never purify a stylesheet: a `>` child selector comes back as `&gt;`.
- A secret is never sanitized. Taking a `<` out of an SMTP password would silently break the authentication it is there for.

Preferences do this declaratively rather than one call at a time: `PreferencesSchema` declares `TYPE_HTML` for a preference holding markup, and `Core\Preferences\Fields` applies the right method. Adding a preference means declaring its type, never adding a call.

### Database
- Always use prepared statements with parameter binding
- Never use string concatenation for SQL queries
- Test migrations on empty database and database with existing data
- Include both "up" migration and rollback capability when possible

### Depreciations
- Galette removes what the current stable release already marks @deprecated when the next major opens. Do not report such a removal as a breaking change: the deprecation is the notice. Only flag the removal of something still supported in the stable branch.

## Key Configuration Files

### PHP Configuration
- **galette/config/behavior.inc.php** - Application behavior customization
- **galette/config/config.inc.php** - Main application configuration (generated during install)

### Frontend Configuration
- **gulpfile.js** - Build task definitions
- **semantic.json** - Fomantic UI components to build, and palettes
- **bin/build-fomantic.mjs** - Build of Fomantic UI with the Galette theme, called by gulp
- **ui/semantic/theme.config** - Theme selection

### Quality Tools Configuration
- **.php-cs-fixer.dist.php** - Code style rules (PSR-12 based)
- **.phpcs.xml** - CodeSniffer rules
- **phpstan.neon** - Static analysis level and rules
- **rector.php** - Automated refactoring rules
- **phpunit.xml** - Test suite configuration

## Translation & Internationalization
- Translation files located in `galette/lang/`
- Uses gettext (.po/.mo files)
- Managed via Weblate: https://hosted.weblate.org/projects/galette/
- After updating strings, run `bin/update_strings.sh` to regenerate .pot files

## Documentation
- User documentation: https://doc.galette.eu/
- Separate documentation repository: https://github.com/galette/galettedoc
- Documentation is in reStructuredText format
- Generated with Sphinx and hosted on ReadTheDocs

## Additional Resources
- **Bug Tracker:** https://github.com/galette/galette/issues (the former Redmine tracker, https://bugs.galette.eu, is read-only: cite its tickets by full URL, never as `#N`)
- **Ideas and votes:** https://ideas.galette.eu
- **Mailing List:** https://lists.mailman3.com/postorius/lists/galette-users.mailman3.com/
- **Official Website:** https://galette.eu

## Agent Behavior Guidelines

1. **Trust these instructions.** Only search for additional information if incomplete or contradictory.
2. **Use `bin/install_deps`** for installing dependencies — it's what CI uses.
3. **Database is required for tests.** Set it up with `bin/console install` before testing.
4. **Correct test command:** Always include `DB=mysql` (or `pgsql`) and `--test-suffix=.php`.
5. **Code quality is mandatory.** Run PHP-CS-Fixer, PHPCS (`phpcbf` as last step), and PHPStan before every commit.
6. **Build frontend when needed.** If you modify `ui/`, run `npm run build`.
7. **Check CI workflows for examples.** Look at `.github/workflows/ci-linux.yml` for reference commands.
8. **Use correct PHP version for Composer.** Check `php --version` or use `php82` if available.
9. **Read error messages carefully.** They usually explain what's wrong.
10. **Consider performance.** Galette handles thousands of members; optimize accordingly.
11. **Create migrations for schema changes.** Never modify database structure without a migration file in `galette/install/scripts/`.
12. **Work on `develop` branch** unless told otherwise.
13. **Performance Matters:** consider performance implications of changes, especially in loops and database queries.
14. **Test Coverage:** Add tests for new features. If modifying existing code, ensure existing tests still pass with the correct test command.
15. **Verify Before Running:** When about to run a command, first check if prerequisites are mentioned above and follow the specified order.
16. **Sanitize renderable values before storing them.** `Html::clean()` when the value may contain HTML markup, `Html::strip()` when it must not. See *Storing Renderable Values* above.
