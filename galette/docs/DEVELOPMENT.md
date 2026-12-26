# Contributing code {#development}

What to know before changing the code of Galette itself. To write a plugin, see
[Plugin development](@ref plugins); most of this page applies to plugins too.

[TOC]

## Getting started {#development_start}

You need Git, PHP with [Composer](https://getcomposer.org), and
[Node.js](https://nodejs.org) with npm. With Docker Compose too, two commands are
enough to get a working instance:

```bash
bin/install_deps    # dependencies and assets
bin/serve           # database, sample data, web server
```

`bin/serve` prints the address of the instance, and never touches your own databases.
Log in with `admin` / `admin`;
`bin/serve --help` lists the options, such as `--db=pgsql` or `--fresh`.

The user manual tells more about
[the source code and its dependencies](https://doc.galette.eu/en/develop/source_code.html).

Check your pages in
[debug mode](https://doc.galette.eu/en/develop/usermanual/avancee.html#debug):
Twig then fails on undefined variables, which are silently empty otherwise.

## Branches and pull requests {#development_branches}

| Branch | Content |
|--------|---------|
| `develop` | Next major or minor version |
| `X.Y.x` (`1.3.x`, for example) | Fixes for the next bugfix release |
| `master` | Latest released version; never work on it |

Start from the `X.Y.x` branch to fix a bug of the released version, from `develop`
for anything else, and open the pull request against the same branch. Maintainers
bring fixes over to `develop`.

A pull request:

- is about one thing only;
- comes with tests, when it fixes a bug or adds a feature;
- says `Fixes #123` in its description when it closes an issue;
- adds a line to `galette/docs/CHANGES` when users will notice the change, unless
  it fixes something that was never released;
- is rebased on its base branch, never merged with it: the history is linear.

Before starting something big, talk about it in an
[issue](https://github.com/galette/galette/issues) first. Never open an issue or a
pull request for a security problem: use the "Report a vulnerability" button of the
[Security tab](https://github.com/galette/galette/security).

## Where things are {#development_tree}

```
bin/                    # Command line tools
galette/
├── config/             # Configuration of the instance
├── data/               # Logs, photos, cache...
├── docs/               # CHANGES, and these pages
├── includes/           # Startup, services, access rules
├── install/scripts/    # Database creation and updates
├── lang/               # Translations
├── lib/Galette/        # PHP classes, see below
├── plugins/            # Installed plugins
├── templates/default/  # Twig templates
└── webroot/            # Public files; assets are built
tests/                  # PHPUnit tests; Playwright in e2e/
ui/                     # Sources of scripts and styles
```

Other directories of `galette/templates/` override some templates for a theme. Never
edit the scripts and styles in `galette/webroot/`: change their sources in `ui/`, then
run `npm run build`.

Main directories of `galette/lib/Galette/`:

- `Access`: roles and permissions;
- `Console`: commands of `bin/console`;
- `Controllers`: one method per page or action; those in `Crud` handle an object from
  its list to its removal;
- `Core`: database, preferences, login, plugins, logs, mails...;
- `Entity`: one object: a member, a contribution, a group...;
- `Repository`: lists of these objects;
- `Filters`: filters, sort order and page of the lists, kept in session;
- `IO`: PDF, CSV and uploaded files;
- `Updater`: base class of the updates.

## Controllers {#development_controllers}

A controller extends `Galette\Controllers\AbstractController`, which provides the
usual services: `$this->zdb`, `$this->login`, `$this->preferences`,
`$this->view`, `$this->routeparser`, `$this->accessControl`... Get any
other one with `#[Inject]` on a typed property, and build objects with
`$this->factory->make()`.

Routes are attributes of the methods:

```php
#[Route(
    name: 'editTitle',
    pattern: '/titles/edit/{id:\d+}',
    methods: ['GET']
)]
public function edit(Request $request, Response $response, int $id): Response
```

Unless it has `requiresAuth: false`, a route needs an entry in
`galette/includes/core_acls.php`, which says who can use it.

That entry only opens the page. When rights depend on the object, check them in
the method, once the object is loaded:
``$this->accessControl->can('member:edit', $member)``.

### CRUD controllers {#development_crud}

A controller that lists, adds, edits and removes objects extends
`Galette\Controllers\CrudController`, and writes these methods:

| Methods | Role |
|---------|------|
| `list()`, `filter()` | Show the list; store its filters |
| `add()`, `doAdd()` | Show the form; handle what it sends |
| `edit()`, `doEdit()` | Same, for an existing object |
| `confirmRemoveTitle()`, `formUri()`, `redirectUri()`, `doDelete()` | Removal, see below |

`doAdd()` and `doEdit()` usually both call a common `store()` method.
`TitlesController` is a short and complete example.

### Removal {#development_removal}

Something is always removed in two steps, both already written in
`CrudController`:

1. `confirmDelete()` shows the confirmation page, or dialog;
2. `delete()` checks the confirmation, calls your `doDelete()`, reports the result
   and redirects.

As both methods are inherited, their routes are declared on the class, with
`handler`:

```php
#[Route(
    name: 'removeTitle',
    pattern: '/titles/remove/{id:\d+}',
    methods: ['GET'],
    handler: 'confirmDelete'
)]
#[Route(
    name: 'doRemoveTitle',
    pattern: '/titles/remove/{id:\d+}',
    methods: ['POST'],
    handler: 'delete'
)]
class TitlesController extends CrudController
{
    // Question asked on the confirmation page
    public function confirmRemoveTitle(array $args): string
    {
        $title = $this->factory->make(Title::class, ['args' => (int)$args['id']]);
        return sprintf(
            //TRANS: %1$s is the short form of a title
            _T('Remove title %1$s'),
            $title->short
        );
    }

    // Where the confirmation is sent
    public function formUri(array $args): string
    {
        return $this->routeparser->urlFor('doRemoveTitle', ['id' => $args['id']]);
    }

    // Where to go next; also used on cancel, unless cancelUri() is overridden
    public function redirectUri(array $args): string
    {
        return $this->routeparser->urlFor('titles');
    }

    // The removal itself
    protected function doDelete(array $args, array $post): bool
    {
        $title = $this->factory->make(Title::class, ['args' => (int)$args['id']]);
        return $title->remove($this->zdb);
    }

    // ...
}
```

To remove several objects at once, `getIdsToRemove()` finds the identifiers in the
submitted form, then in the address, then in the selection of the list kept in
session. Override it when they are somewhere else. `MembersController` handles both
cases.

### PDF and CSV files {#development_files}

`PdfController` and `CsvController` have a `sendResponse()` method that sends a
file with the right headers. Add your method to one of them, or extend it in a
plugin:

```php
// PdfController: a Galette\IO\Pdf object
return $this->sendResponse($response, $pdf);

// CsvController: path of the file, and its name for the user
return $this->sendResponse($request, $response, $filepath, $filename);
```

## Database {#development_database}

Galette runs on MySQL or MariaDB, **and** on PostgreSQL: write and test every
change for both. Queries are described in
[Database](@ref plugins_database), on the plugins page.

A change of the structure needs:

1. the new structure in `galette/install/scripts/mysql.sql` and `pgsql.sql`, and in
   `Galette\Core\Db\Schema\CoreSchema`, for new instances;
2. a migration, in `galette/lib/Galette/Migrations/`, for existing ones.

A migration is written once, in PHP, for both engines. Its class and its file are
named after the date and time it is written, such as `Version202701151030`:

```php
class Version202701151030 extends AbstractMigration
{
    protected function getTitle(): string
    {
        return _T('Members nicknames');
    }

    protected function migrate(): void
    {
        $this->addColumn('adherents', static fn(TableBuilder $table) => $table
            ->string('nickname', 100, nullable: true));
    }
}
```

`Galette\Core\Db\Migrations\AbstractMigration` provides what is needed to create and
drop tables, and to add, change and drop columns, indexes and foreign keys. All of
these can be run again: MySQL cannot roll back a change of structure, so an
interrupted migration starts over. Changes of data must follow the same rule: remove
what they rely on last.

Describe tables as they are when the migration is written, never from `CoreSchema`,
which will change after it. Once released, a migration does not change anymore: add
another one.

Scripts in `galette/install/scripts/` update instances older than 1.3; do not add any.
Bugfix releases normally do not change the database.

## Translations {#development_translations}

Texts are written in English in the code, and translated with gettext. These
functions exist in PHP and in Twig:

| Function | Use |
|----------|-----|
| `_T($string)` | Any text |
| `_Tn($singular, $plural, $count)` | Text that depends on a number |
| `_Tx($context, $string)` | Short or ambiguous word, translated differently elsewhere |
| `_Tnx($context, $singular, $plural, $count)` | Both |

All of them take a domain as next parameter, the one of the plugin for a plugin.

Values go in numbered placeholders, never in named ones such as `%name`, which
end up translated. Tell translators what they are, in a `TRANS` comment just above
the text:

```php
$message = sprintf(
    //TRANS: %1$s is the name of a member, %2$s a date
    _T('%1$s is a member until %2$s'),
    $name,
    $date
);
```

Use single quotes: PHP would replace `$s` between double ones. Never build a
sentence from several translated pieces.

Do not touch the files of `galette/lang/` in a pull request: maintainers extract
the new texts with `bin/console dev:extract`, and translations are made on
[Weblate](https://hosted.weblate.org/projects/galette/).
`bin/console dev:compile-locales` compiles them, after a `git pull` for example.

## Errors and user input {#development_input}

- Log an exception with ``Galette\Core\Logs::exception($e, 'what was being done')``,
  never its message alone: the helper adds what is needed to understand the
  problem. Pass `Analog::INFO` as third parameter for an expected case, such as a wrong
  input.
- Clean what users type before storing it: `Galette\Util\Html::clean()` for a field
  that accepts HTML, `Html::strip()` for plain text.
- Never put a value directly in an SQL query.

## Tests and code quality {#development_quality}

[README.tests.md](https://github.com/galette/galette/blob/develop/README.tests.md)
explains how to run the PHPUnit and Playwright tests. All the tools below run on
each pull request; run those related to your change before sending it:

```bash
galette/vendor/bin/rector process          # modernizes the code
galette/vendor/bin/php-cs-fixer fix        # fixes the code style
galette/vendor/bin/phpcbf                  # fixes what remains, run it last
galette/vendor/bin/phpcs                   # checks the code style
galette/vendor/bin/phpstan analyse         # finds errors without running the code
galette/vendor/bin/twigcs galette/templates/default --severity error
npm run lint:js                            # checks scripts of ui/js
bin/console dev:headers                    # checks files headers; --fix adds them
bin/console dev:routes                     # checks names and addresses of routes
```

`phpstan-baseline.neon` lists old errors: do not add new ones to it.

Every PHP file starts with the license header, which `dev:headers --fix` writes:

```php
/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */
```
