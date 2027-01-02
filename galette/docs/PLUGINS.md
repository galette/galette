# Plugin development {#plugins}

A plugin extends Galette with additional features without modifying the
core code. For changes required by a new Galette version, see
[Upgrading plugins to Galette 2.0](@ref upgrade20).

[TOC]

## Plugin structure

A plugin is a directory placed in `galette/plugins/`; the directory name is
the plugin ID (`plugin-events` has ID `plugin-events`).

A plugin **must** contain:

- `_define.php`: plugin metadata and registration;
- `lib/{Namespace}/PluginGalette{Route}.php`: the main plugin class.

A plugin without `_define.php` is not loaded. Routes are declared with
attributes on controllers; `_routes.php` is optional since Galette 2.0.0.

Typical layout:

```
plugin-myplugin/
├── _define.php              # Plugin metadata (required)
├── _routes.php              # Routes not declared with attributes (optional)
├── _config.inc.php          # Constants, loaded with _define.php
├── _preferences.php         # Replacement of the adhesion form (optional)
├── lib/
│   └── GaletteMyPlugin/     # Plugin namespace
│       ├── PluginGaletteMyPlugin.php  # Main plugin class (required)
│       ├── PluginEventProvider.php    # Events listeners (optional)
│       ├── Fixtures.php               # Sample data (optional)
│       ├── Controllers/
│       ├── Entity/
│       ├── Repository/
│       └── Filters/
├── templates/
│   └── default/             # Twig templates
│       ├── headers.html.twig  # Auto-included in <head>
│       └── scripts.html.twig  # Auto-included before </body>
├── scripts/                 # Database scripts
│   ├── mysql.sql
│   ├── pgsql.sql
│   ├── upgrade-to-1.1-mysql.sql
│   ├── upgrade-to-1.1-pgsql.sql
│   ├── upgrade-to-1.2.php   # Update class
│   └── sql/                 # SQL scripts of update classes
├── lang/                    # Translations
├── webroot/                 # Public assets (CSS, JS, images)
└── tests/
```

## Registration: _define.php {#plugins_define}

Since Galette 2.0.0, `_define.php` returns a
`Galette\Core\Plugins\PluginDefinition`:

```php
<?php

declare(strict_types=1);

use Galette\Core\Plugins\PluginDefinition;

return new PluginDefinition(
    name: 'Galette My Plugin',     // Display name; also gives the namespace
    desc: 'My plugin description',
    author: 'Your Name',
    version: '1.0.0',              // Plugin version
    compver: '2.0.0',              // Galette compatibility version
    route: 'myplugin',             // Routes prefix and translation domain
    date: '2026-01-15',            // Release date
    acls: [                        // Routes access, see below
        'myplugin_list'   => 'member',
        'myplugin_edit'   => 'myplugin:edit',
        'myplugin_remove' => 'admin',
    ],
    dbver: 1.0                     // Database version, if the plugin has a scripts/ directory
);
```

The main plugin class is not loaded to read the definition, so an outdated
plugin is disabled before it breaks anything. A definition file that throws
an error, or that neither returns a definition nor calls the deprecated
`$this->register()`, disables the plugin as invalid.

- `compver` is mandatory: a plugin without it is disabled. It is not a
  minimum version but the Galette compatibility generation the plugin was
  written for. A plugin whose `compver` is older than the current
  `GALETTE_COMPAT_VERSION` is disabled. A newer one is accepted.
- `dbver` is mandatory as soon as the plugin has a `scripts/` directory;
  the plugin is disabled otherwise. When it is greater than the installed
  version, the plugin is marked for update; when it is lower, after a
  downgrade, the plugin is disabled.
- `priority` (default `1000`) sorts plugins, lowest first.
- `repository` (`owner/name`) is where new releases are looked for; it
  defaults to `galette-plugins/<plugin ID>`.
- `csrf_exclusions` lists routes excluded from CSRF checks, see
  [CSRF exclusions](@ref plugins_csrf).

### Deprecated: $this->register()

Before Galette 2.0.0, `_define.php` called `$this->register()` with the
same named arguments, except `csrf_exclusions`. It still works, but is
deprecated since 2.0.0: a notice is logged in debug mode. A plugin that
must still run on Galette 1.3 keeps it, `PluginDefinition` does not exist
there.

```php
<?php

declare(strict_types=1);

/** @var \Galette\Core\Plugins $this */
$this->register(
    name: 'Galette My Plugin',
    desc: 'My plugin description',
    author: 'Your Name',
    version: '1.0.0',
    compver: '1.3.0',
    route: 'myplugin',
    date: '2026-01-15',
    acls: [
        'myplugin_list' => 'member',
    ],
    dbver: 1.0
);
```

## Main plugin class

The main class extends `Galette\Core\GalettePlugin`. Its name is
`PluginGalette` followed by the capitalized `route`. Its namespace is the
plugin name without spaces: `Galette My Plugin` gives `GaletteMyPlugin`.
Classes of every namespace directory under `lib/` are autoloaded (PSR-4).

The class is built from the DI container: use `#[Inject]` to get services.

```php
<?php

declare(strict_types=1);

namespace GaletteMyPlugin;

use DI\Attribute\Inject;
use Galette\Core\Db;
use Galette\Core\GalettePlugin;
use Galette\Core\Plugins\InstallableInterface;

class PluginGaletteMyPlugin extends GalettePlugin implements InstallableInterface
{
    #[Inject]
    protected Db $zdb;

    /**
     * Is the plugin fully installed (database, configuration, ...)?
     */
    public function isInstalled(): bool
    {
        return $this->zdb->tableExists('myplugin_items');  // Without prefix
    }
}
```

Menus, dashboards, members actions and news come from the interfaces
below. Since Galette 2.0.0, `GalettePlugin` no longer defines their methods,
and the `*Contents()` static methods deprecated since 1.2.2 are no longer
called. `Plugins::getProviders($interface)` returns the installed plugins
implementing an interface.

## Plugin interfaces

All of them live in `Galette\Core\Plugins` and are implemented by the main
class, unless stated otherwise.

### PermissionsProviderInterface

Since Galette 2.0.0, declares the plugin permissions; see
[Permissions](@ref plugins_permissions).

### InstallableInterface

`isInstalled(): bool` tells if the plugin is fully installed.

`GalettePlugin::getLegacyDbVersion(): ?float` can also be overridden: for an
installation that predates plugins versions tracking (Galette 1.2), return
the version existing tables are at, so pending upgrade scripts are run.

### MenuProviderInterface

```php
public function getMenus(): array
{
    $menus = [];
    if ($this->login->isLogged()) {
        $menus['plugin_myplugin'] = [
            'title' => _T('My Plugin', 'myplugin'),
            'icon'  => 'star',  // Fomantic UI icon name
            'items' => [
                [
                    'label' => _T('List', 'myplugin'),
                    'route' => [
                        'name'    => 'myplugin_list',
                        'aliases' => ['myplugin_add', 'myplugin_edit'],
                    ],
                ],
            ],
        ];
    }
    return $menus;
}

public function getPublicMenus(): array
{
    return [
        [
            'label' => _T('My Plugin', 'myplugin'),
            'route' => ['name' => 'myplugin_public'],
            'icon'  => 'star',
        ],
    ];
}
```

`$this->login` is a `Galette\Core\Login` injected with `#[Inject]`.

A menu named after a core one (`myaccount`, `members`, `contributions`,
`management`, `configuration`) adds its items to it.

#### Settings in the configuration menu {#plugins_settings_menu}

Since Galette 2.0.0, settings pages of a plugin belong to the `configuration`
menu. Entries with a `route` go to its "Plugin settings" section; an entry with
`children` and no `route` becomes a section of its own. Name them after the
plugin, not just "Settings" or "Preferences":

```php
$menus['configuration'] = [
    'items' => [
        [
            'label' => _T('My plugin', 'myplugin'),
            'title' => _T('My plugin preferences', 'myplugin'),
            'route' => ['name' => 'myplugin_preferences'],
        ],
    ],
];
```

The menu search also finds an entry by its `keywords`, a list of words that are
never displayed, and by its `shortcuts`, entries the menu does not display, such
as the tabs of a page (``'route' => ['name' => ..., 'query' => ['tab' => 'mails']]``).

### DashboardProviderInterface

```php
public function getDashboards(): array
{
    return [
        [
            'label' => _T('My Feature', 'myplugin'),
            'title' => _T('Access my feature', 'myplugin'),
            'route' => ['name' => 'myplugin_list'],
            'image' => 'images/myplugin.svg',
        ],
    ];
}

public function getMyDashboards(): array
{
    return [];  // Entries of the "My information" section
}
```

Since Galette 2.0.0, `image` replaces `icon`, the name of an emoji, which is no longer
displayed: it is a square drawing, preferably SVG, from the `webroot/` directory of the
plugin. A default one is used if the file is missing. A light outline is added in dark mode.

### MemberActionProviderInterface

Actions on members lists, member details, and batch actions:

```php
public function getListActions(Adherent $member): array
{
    return [
        [
            'label' => _T('Do something', 'myplugin'),
            'route' => [
                'name' => 'myplugin_member_action',
                'args' => ['id_adh' => $member->id],
            ],
            'icon'  => 'star grey',
        ],
    ];
}

public function getDetailedActions(Adherent $member): array
{
    return $this->getListActions($member);
}

public function getBatchActions(): array
{
    return [];
}
```

### NewsProviderInterface

```php
use Galette\IO\News\Entry;
use Galette\IO\News\Post;

public function getNews(): ?Entry
{
    return new Entry(
        _T('My Plugin News', 'myplugin'),
        [new Post(title: 'Something happened', url: 'https://example.org', date: '2026-01-15')]
    );
}
```

### PreferencesProviderInterface

Stores the plugin settings in Galette preferences rather than in a table of
its own: they get a type, validation, the usual `$preferences->name` access,
and a row on the advanced configuration page.

`getPreferences()` returns entries keyed `pref_<route>_<name>`; values are
`PreferencesSchema` entries: a known `type`, a scalar `default`, and
optionally `min`, `max`, `error`, `sensitive`, `acl`. Anything else is
dropped and reported.

#### Replacing the adhesion form {#plugins_adhesion_form}

A plugin can print its own adhesion form instead of the core one, with a
`_preferences.php` file at its root:

```php
<?php

declare(strict_types=1);

$_preferences = [
    'pref_adhesion_form' => \GaletteMyPlugin\PdfMyForm::class,
];
```

The class extends `Galette\IO\PdfAdhesionForm`. `pref_adhesion_form` is the only
preference that can be replaced this way, others are ignored.

### PublicPagesProviderInterface

Gives each public page of the plugin its own visibility, set on the
settings page next to the core public pages.

- `getPublicPages()` returns pages keyed by an identifier (lowercase
  letters, digits, underscores; never change it once released), each with
  the `routes` making the page and an optional `default`, a
  `Galette\Enums\PublicPageVisibility` value.
- `getPublicPageLabel(string $id)` returns the label shown in settings;
  `getPublicPages()` is read before translations are loaded.

Declaring a page does not protect it: its routes still need the
`Galette\Middleware\PublicPages` middleware.

### ConsoleCommandsProviderInterface {#plugins_console}

Adds commands of the plugin to `bin/console`, to be run from a cron job for
instance. `getConsoleCommands()` returns the commands classes, which extend
`Galette\Console\Command\AbstractCommand` and are built from the container.
Their names start with the plugin route and a colon, as
`myplugin:reminders`; a command named otherwise, or whose name is already
used, is ignored and logged.

A command runs without a logged in member, and without a request to guess
the instance URL from: check `pref_galette_url` is set before sending links.

### ScheduledTasksProviderInterface

Adds tasks of the plugin to the `cron` command, so the single cron job of
the instance runs them too, after those of Galette. `getScheduledTasks()`
returns the tasks classes, which implement
`Galette\Core\ScheduledTasks\ScheduledTaskInterface` and are built from the
container. Their names start with the plugin route and a colon, as
`myplugin:reminders`; a task named otherwise, or whose name is already used,
is ignored and logged.

`cron` may run every few minutes: a task decides itself whether something is
due, and keeps what it needs for that (the date of its last daily run, for
instance). It stays silent when everything went fine, writing only with
`OutputInterface::VERBOSITY_VERBOSE`, and returns `Command::FAILURE` when
something went wrong; the next tasks run anyway. It runs logged in as the
cron user, without a request to guess the instance URL from.

A task sending messages to people should not do it in the middle of the
night: let it take `Galette\Core\ScheduledTasks\SendingHour` in its
constructor, and send only once `isReached($hour)` is true, `$hour` coming
from a preference. `cron --now` makes it true whatever the time.

### TextsProviderInterface {#plugins_texts}

Adds emails of the plugin to the "Emails content" page: they are edited, and
sent through `Galette\Entity\Texts`, like core ones.

- `getTexts()` returns the default texts, translated in the current
  language: `tref`, `tsubject`, `tbody` and `tcomment` (its label on the
  page). Use `\n` for line breaks. References are 20 characters at most, and are prefixed with
  something of the plugin so they collide with no other; a text whose
  reference is too long or taken is ignored and logged. Never change a
  reference once released.
- `getTextsPatterns()` returns the patterns the plugin texts may use besides
  core ones, keyed by replacement key: ``['object_name' => ['title' => ...,
  'pattern' => '/{OBJECT_NAME}/']]``. They are shown in the variables legend
  of the plugin texts.

Only customized texts are stored in the database: the others are always those
`getTexts()` returns, so new translations apply as soon as the plugin is
updated. Customized texts of a disabled plugin stay in the database, unlisted.
To send one:

```php
$texts = $this->factory->make(Texts::class, ['preferences' => $this->preferences]);
$texts->setMember($member)->setNoContribution();
$texts->getTexts('myplugin_done', $member->language);
$texts->setReplacements(['object_name' => $object->name]);
$mail->setSubject($texts->getSubject());
$mail->setMessage($texts->getBody());
```

### DynamicFormsProviderInterface {#plugins_dynamic_fields}

Gives the plugin objects dynamic fields: each declared form gets a tab on
the dynamic fields configuration page, next to the core forms, and its
fields are checked, stored and displayed by the core.

- `getDynamicForms()` returns the class of the objects of each form, keyed by
  the form name: at most 50 lowercase letters, digits or underscores,
  the plugin route name alone or followed by `_` (such as `auto_vehicle`
  for the `auto` plugin), so fields and values stay with their plugin.
  Only a plugin whose route name holds lowercase letters and digits only can
  declare forms: otherwise, its forms could also belong to another plugin.
  Never change it once released: stored values refer to it.
  A class belongs to a single form. A form that does not match, whose class
  does not implement `Galette\Interfaces\DynamicsInterface`, does not use
  the `Galette\Features\Dynamics` trait (directly, through a parent or
  another trait) or already belongs to a form, is dropped and reported.
- `getDynamicFormLabel(string $form)` returns the label of the form tab.
- `getDynamicFormObject(string $form, int $id, Login $login)` returns the
  object, as a `DynamicsInterface`, or null when it does not exist or the user cannot see it. The core
  calls it before sending a file of a dynamic field, then checks the
  permission of the field itself.
- `getDynamicFormReturnUrl(string $form, int $id, RouteParser $routeparser)`
  returns the page to go back to when such a file cannot be sent, such as
  the list of the plugin objects: the object may not exist, or the user may
  not see it.

The class gets `$zdb`, `$errors` and `$id` properties, which the trait uses,
and implements its `getDynamicsLogin()` and `getDynamicsPreferences()`
methods: the login fields are checked against, and the preferences uploaded
files follow. `$id` must be set before values are stored, so a new object
gets it once inserted. Build objects through the container
(`Galette\Core\ObjectFactory::make()`), which injects those services. Subclasses belong to the form of their declared
parent. `getFormName()` throws a `LogicException` when no active plugin declares
the class. The plugin then calls the trait methods itself:

```php
class Thing implements \Galette\Interfaces\DynamicsInterface
{
    use \Galette\Features\Dynamics;

    /** @var array<string> */
    private array $errors = [];

    public function __construct(
        private Db $zdb,
        private Login $login,
        private Preferences $preferences,
        private ?int $id = null
    ) {
    }

    private function getDynamicsLogin(): Login
    {
        return $this->login;
    }

    private function getDynamicsPreferences(): Preferences
    {
        return $this->preferences;
    }

    public function check(array $values, array $files): bool
    {
        $this->errors = [];
        //...the plugin own checks
        return $this->dynamicsCheck($values, required: [], disabled: [], files: $files);
    }

    public function store(): bool
    {
        //...store the object first: values need its identifier
        return $this->dynamicsStore();
    }
}
```

Given the uploaded files, `dynamicsCheck()` refuses files not fully
received, too big, or which extension or content is not allowed, before
anything is stored. It also returns false, without any error, when nothing at
all is posted, such as a form larger than PHP `post_max_size`: rely on its
result, not only on `getErrors()`.
`dynamicsFiles($request->getUploadedFiles())` stores files once the object
is stored; it adds to the object errors the files it cannot store, disk and
database failures included, while other values are already stored: check
`getErrors()` afterwards, and tell the user which files are missing.
`dynamicsRemove()` drops values along with the object.

Objects that do not use every field of their form, or require some of them
only, override `isDynamicFieldHidden(DynamicField $field)` and
`isDynamicFieldRequired(DynamicField $field)`. A hidden field is neither
displayed nor checked, and keeps its stored value; it stays in the form with
the `displaynone` class, in a column whose `data-dynfield` attribute is the
field identifier, for scripts to show it again.
Templates include `components/dynamic_fields.html.twig` in the form (which
needs `enctype="multipart/form-data"` for file fields) and
`elements/display_dynamic_fields.html.twig` on the display page, both with
`{object: thing}`.

Mails and PDF of a plugin object get its dynamic fields with
`setDynamicObject($thing)`, on any class using the
`Galette\Features\Replacements` trait (texts, PDF models…). Their patterns
are named after the form, `{DYNFIELD_<field id>_<FORM>}` and
`{LABEL_DYNFIELD_<field id>_<FORM>}`; `getDynamicPatterns($form)` lists
them, to display a legend.

### ContentSecurityPolicyProviderInterface

Declares other sites the plugin pages load files from, or send forms to; see
[Content Security Policy](@ref plugins_csp).

### ExportableTablesProviderInterface {#plugins_exportable_tables}

Since Galette 2.0.0, the exports page only offers core management data: a
plugin table can be exported once the plugin declares it.

```php
use Galette\Core\Plugins\ExportableTable;
use Galette\Core\Plugins\ExportableTablesProviderInterface;

public function getExportableTables(): array
{
    return [
        new ExportableTable(name: 'myplugin_things', permission: 'myplugin:read'),
        new ExportableTable(
            name: 'myplugin_places',
            permission: 'myplugin:read',
            excluded_columns: ['access_code']
        ),
    ];
}
```

- `name` is the table name, without Galette prefix.
- `permission` is required to export the table, on all groups since the whole
  table is exported. It can be one [of the plugin](@ref plugins_permissions),
  or of the core.
- `excluded_columns` are never exported.
- Only declare management data; never settings, tokens nor credentials. Core
  tables are ignored.

### InstallInitInterface

Creates default data on install; see [Default data](@ref plugins_default_data).

### FixturesProviderInterface

Lets `dev:seed-fixtures` create sample data tied to core fixture members
and groups. It is implemented by a `Fixtures` class in the plugin namespace,
not by the main class.

- `seedFixtures(FixturesContext $context): string` creates data and returns
  a one line summary; use dates relative to the current day.
  `$context->getMemberId($position)` and `getGroupId($position)` give core
  fixtures identifiers.
- `cleanFixtures(FixturesContext $context): void` removes only what
  `seedFixtures()` creates, and works when nothing has been seeded.

### ApiProviderInterface

Since Galette 2.0.0, adds endpoints of the plugin to the REST API; see
[REST API](@ref plugins_api).

## Routes {#plugins_routes}

Since Galette 2.0.0, routes are declared with
`Galette\Controllers\Attributes\Route` attributes on controllers methods.
Controllers of `lib/{Namespace}/Controllers/` are scanned; patterns are
relative to the plugin group, `/plugins/<route>`.

```php
use Galette\Controllers\Attributes\Route;

class MyController extends AbstractPluginController
{
    #[Route(name: 'myplugin_list', pattern: '/list[/{option:page|order}/{value:\d+}]')]
    public function list(Request $request, Response $response): Response
    {
        // ...
    }

    #[Route(name: 'myplugin_edit', pattern: '/edit/{id:\d+}')]
    public function edit(Request $request, Response $response, int $id): Response
    {
        // ...
    }

    #[Route(name: 'myplugin_do_edit', pattern: '/edit/{id:\d+}', methods: 'POST')]
    public function doEdit(Request $request, Response $response, int $id): Response
    {
        // ...
    }
}
```

- `methods` is `GET` by default; a string or a list.
- `requiresAuth` (`true` by default) adds the authentication middleware:
  the route must then have an [ACL](@ref plugins_acls). Set it to `false`
  for public routes.
- `middleware` lists extra middlewares classes, run after authentication.
- `handler` names the method, for a `Route` set on the class to call an
  inherited method.
- `fallback: true` registers the route after the others, for a pattern
  that would shadow some of them.
- The attribute is repeatable: one method can serve several routes.

### _routes.php

Routes that cannot be declared with attributes still go in `_routes.php`,
with Slim 4. It is optional since Galette 2.0.0, and was required before.

```php
<?php

declare(strict_types=1);

use Galette\Middleware\Authenticate;
use GaletteMyPlugin\Controllers\MyController;

$app->get(
    '/list[/{option:page|order}/{value:\d+}]',
    [MyController::class, 'list']
)->setName('myplugin_list')->add(Authenticate::class);
```

Routes without the `Authenticate` middleware are public.

Variables available in `_routes.php`:

- `$app`: the route collector of the plugin group;
- `$module`: plugin information (`root`, `name`, `route`, …);
- `$module_id`: plugin ID, kept for compatibility;
- `$container`: the DI container, kept for compatibility.

### Access control (ACLs) {#plugins_acls}

Each authenticated route name must be listed in the `acls` of the plugin
definition, with what it requires:

- `member`: any logged-in member;
- `groupmanager`: group managers and above;
- `staff`: staff members and above;
- `admin`: administrators;
- `superadmin`: super administrator only;
- since Galette 2.0.0, a permission name, `domain:action`; several
  permissions separated with a pipe mean any of them. See
  [Permissions](@ref plugins_permissions).

A key can also be a regular expression matching route names. A route that
is not listed raises an error when it is accessed. Core ACLs take
precedence over plugins ones.

```php
acls: [
    'myplugin_list'   => 'member',
    'myplugin_edit'   => 'myplugin:edit',
    'myplugin_remove' => 'myplugin:remove',
    'myplugin_export' => 'member:export|member:print',  // core permissions work too
]
```

### Permissions {#plugins_permissions}

Since Galette 2.0.0, roles made of permissions replace access levels and
group managers preferences. A plugin can declare its own permissions,
named `domain:action`, from its main class implementing
`Galette\Core\Plugins\PermissionsProviderInterface`:

```php
use Galette\Access\Permission;
use Galette\Core\Authentication;
use Galette\Core\Plugins\PermissionsProviderInterface;

class PluginGaletteMyPlugin extends GalettePlugin implements PermissionsProviderInterface
{
    public function getPermissions(): array
    {
        return [
            new Permission(
                name: 'myplugin:edit',
                label: _T('Edit things', 'myplugin'),
                level: Authentication::ACCESS_STAFF,
                managers: true,
                owner: true
            ),
            new Permission('myplugin:remove', _T('Remove things', 'myplugin'), Authentication::ACCESS_ADMIN),
        ];
    }
}
```

- The domain is the plugin route, `myplugin` here. Permissions of another
  domain are ignored, and a plugin cannot use a core domain.
- Names are stored in roles: never change them once released.
- `level` is the lowest access level whose system role gets the
  permission: `ACCESS_STAFF` gives it to the staff member role, which
  administrators inherit; `ACCESS_ADMIN` (the default) to the administrator
  role only.
- `managers: true` grants the group manager role, on managed groups;
  `members: true` grants the member role.
- `owner: true` grants members on what they own, or what their children own.
  A parent may only be allowed to see their child: they are then granted
  only if the permission is declared with `readonly: true`, as those that
  only let see data should be.
- `group: false` marks a permission that does not apply to members data
  (settings, logs, …): it cannot be granted for a group.
- These rules are what system roles get when the permission is first
  known; administrators then change roles as they see fit.
- `getPermissions()` is called once translations are loaded: labels are
  translated in the plugin domain.

Permissions are checked with `Galette\Access\AccessControl`, available in
controllers as `$this->accessControl`, and with the `can()` Twig function.
The second parameter is the object the permission applies to:

```php
if (!$this->accessControl->can('myplugin:edit', $thing)) {
    // redirect with an error
}
```

```twig
{% if can('myplugin:edit', thing) %}
    <a href="{{ url_for('myplugin_edit', {'id': thing.getId()}) }}">{{ _T('Edit', 'myplugin') }}</a>
{% endif %}
```

Owners and group managers rules need to know who owns an object and which
groups it belongs to: plugin objects implement
`Galette\Interfaces\AccessSubjectInterface`:

```php
use Galette\Interfaces\AccessSubjectInterface;

class Thing implements AccessSubjectInterface
{
    public function getOwnerId(): ?int
    {
        return $this->member_id;  // Member the object belongs to, if any
    }

    public function getGroupsIds(): ?array
    {
        return null;  // Groups the object belongs to; null for those of its owner
    }
}
```

To restrict a list, `AccessControl::getGroupScope()` gives the groups a
permission is granted on: `null` for all of them, an empty array when it
is not granted at all. The `permission_scope()` Twig function does the
same. Objects can use the `Galette\Features\AccessControlled` trait, which
provides `isGranted()` and `getGroupScope()`.

`Galette\Access\MembersScope` applies that scope to a list of objects
belonging to members:

```php
use Galette\Access\MembersScope;

$scope = new MembersScope(
    $this->zdb,
    $this->login,
    $this->accessControl->getGroupScope('myplugin:read')
);

$select = $this->zdb->select('myplugin_items', 'i');
if ($member_filter !== null) {
    // Falls back to the current member, and logs, when the filtered
    // member is out of scope
    $select->where(['i.id_adh' => $scope->filteredMember($member_filter, 'items')]);
} else {
    // Members the permission is granted on, and the current member
    $scope->restrict($select, 'i.id_adh');
}
```

`allows()` tells if a single member is in scope, the current member's
children included. `restrict()` lists the children of the member passed as
third parameter, as the contributions list filtered on children does: they
are added to the members in scope, and are the only ones listed when the
permission is granted on every member.

Core permissions are listed on the roles administration page; among them
`member:read`, `member:edit`, `member:export`, `member:print`,
`contribution:read`, `contribution:create`, `group:read`, `mailing:send`.

### CSRF exclusions {#plugins_csrf}

A route receiving external callbacks (payment notifications, for example)
can be excluded from CSRF protection with the `csrf_exclusions` of the
plugin definition, a list of route names patterns:

```php
return new PluginDefinition(
    // ...
    csrf_exclusions: ['/myplugin_(success|notify|cancelled)/']
);
```

Before Galette 2.0.0, `_define.php` called
`$this->setCsrfExclusions([...])` next to `$this->register()`.

## Controllers

Controllers extend `Galette\Controllers\Crud\AbstractPluginController`
(CRUD) or `Galette\Controllers\AbstractPluginController`. Plugin
information is injected under the `Plugin <plugin name>` key:

```php
<?php

declare(strict_types=1);

namespace GaletteMyPlugin\Controllers;

use DI\Attribute\Inject;
use Galette\Controllers\Crud\AbstractPluginController;
use Slim\Psr7\Request;
use Slim\Psr7\Response;

class MyController extends AbstractPluginController
{
    /** @var array<string, mixed> */
    #[Inject("Plugin Galette My Plugin")]
    protected array $module_info;

    public function list(Request $request, Response $response): Response
    {
        $this->view->render(
            $response,
            $this->getTemplate('list'),  // @PluginGaletteMyPlugin/list.html.twig
            [
                'page_title' => _T('My Plugin List', 'myplugin'),
                'module_id'  => $this->getModuleId(),
            ]
        );
        return $response;
    }
}
```

CRUD controllers, removal with its confirmation page, and PDF or CSV files work as in
the core: see [Controllers](@ref development_controllers).

``$this->module_info['module']['route']`` gives the plugin route.
Other services are injected the same way, with `#[Inject]` on typed
properties.

Core entities and repositories, and those of the plugin that need services, are
built with the `Galette\Core\ObjectFactory`, available in controllers as
`$this->factory`. Only runtime values are given, by name:

```php
$member = $this->factory->make(Adherent::class, ['args' => $id]);
```

## REST API {#plugins_api}

Since Galette 2.0.0, a plugin can add endpoints to the REST API of Galette,
so that applications read its data the way they read members or
contributions. The API is experimental, and only reads for now.

The main class implements `Galette\Core\Plugins\ApiProviderInterface`:

```php
use Galette\Core\Plugins\ApiProviderInterface;

class PluginGaletteMyPlugin extends GalettePlugin implements ApiProviderInterface
{
    public function getApiVersion(): int
    {
        return 1;
    }
}
```

`getApiVersion()` is the version of the plugin answers. Raise it when they
change in a way existing applications cannot cope with (a property removed
or renamed, another meaning); a new endpoint or a new property does not
need it. Applications read it, with the plugin version, from
`/api/v1/plugins`, which only lists the installed plugins that implement the
interface: that is how they know what they can ask for.

Endpoints are actions: one class each, extending
`Galette\Api\Actions\AbstractAction`, with its route declared on
`__invoke()`. Actions of `lib/{Namespace}/Api/Actions/` are scanned;
patterns are relative to the plugin group, `/api/v1/plugins/<route>`.

```php
namespace GaletteMyPlugin\Api\Actions;

use Galette\Api\Actions\AbstractAction;
use Galette\Controllers\Attributes\Route;
use Galette\Core\Login;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class ListItems extends AbstractAction
{
    public function __construct(private readonly Login $login)
    {
    }

    //served at /api/v1/plugins/myplugin/items
    #[Route(name: 'api.myplugin.items', pattern: '/items', methods: ['GET'])]
    public function __invoke(Request $request, Response $response): Response
    {
        // ...
        return $this->json($response, ['data' => $data]);
    }
}
```

- Route names start with `api.<route>.`, and routes all need a token:
  Galette refuses to load anything else.
- Requests are authenticated with the token before the action is called,
  and the injected `Login` is its owner. A `GET` request needs the `read`
  scope of the token, which the core checks.
- **Nothing else is checked for you**: [ACLs](@ref plugins_acls) of web
  routes do not apply. Each action checks what the token owner may read,
  with `AccessControl` and the plugin [permissions](@ref plugins_permissions),
  as the web pages do, and answers `404` for an object the owner cannot
  see, as for a missing one.
- `AbstractAction` gives `json()`, `problem()` for errors
  (`application/problem+json`), and `getPagination()`, `paginate()` and
  `listPage()` for lists; `Galette\Api\Actions\Contribution\ListContributions`
  is a good model. An `{id, label}` object found in the data gets a
  `translated_label`, in the language of the token owner.
- No session, no flash message, no template and no web route exist while
  the API answers: do not rely on `urlFor()` of a web route.
- Send only what the token owner may see on the web interface, and keep
  answers stable: applications cannot be updated along with the plugin.

### Description of the endpoints {#plugins_api_description}

Galette serves an OpenAPI description of its API at `/api/v1/openapi.json`,
which `/api/v1/explorer` displays. A plugin describes its endpoints in
`lib/{Namespace}/Api/openapi.yaml`, a fragment of such a description, merged
into the one of the instance while the plugin is installed:

```yaml
tags:
  - name: items
    description: Items of my plugin

paths:
  /items:                    # relative to /plugins/myplugin
    get:
      operationId: listItems
      tags: [items]
      summary: List items
      parameters:
        - $ref: '#/components/parameters/page'
        - $ref: '#/components/parameters/per_page'
      responses:
        '200':
          description: A page of items
          content:
            application/json:
              schema:
                type: object
                required: [data, meta]
                additionalProperties: false
                properties:
                  data:
                    type: array
                    items:
                      $ref: '#/components/schemas/Item'
                  meta:
                    $ref: '#/components/schemas/PageMeta'
        '400':
          $ref: '#/components/responses/BadRequest'
        '401':
          $ref: '#/components/responses/Unauthorized'
        '403':
          $ref: '#/components/responses/Forbidden'
        '404':
          $ref: '#/components/responses/NotFound'
        '429':
          $ref: '#/components/responses/TooManyRequests'

components:
  schemas:
    Item:
      type: object
      required: [id, name]
      additionalProperties: false
      properties:
        id:
          type: integer
        name:
          type: string
```

- Only `tags`, `paths` and `components.schemas` are read.
- Paths are relative to the plugin group. Schemas and `operationId` are
  named after the plugin once merged (`myplugin.Item`,
  `myplugin.listItems`), so they cannot clash with others.
- A reference to a schema the fragment defines follows it; any other
  reference is left as it is, and reaches the core description:
  `Problem`, `PageMeta`, `Label`, the `id`, `page` and `per_page`
  parameters, and the `BadRequest`, `Unauthorized`, `Forbidden`, `NotFound`
  and `TooManyRequests` answers. Every operation documents the last four:
  any endpoint answers 401 or 429 for a token that is refused, 403 while
  the API is disabled, and 404 while the plugin is.
- A fragment that cannot be read is ignored, and logged.

Tests extending `Galette\Tests\GaletteApiTestCase` check each answer
`apiRequest()` gets against the description, the fragment included: an
answer that does not match it, or a status it does not document, fails the
test. `assertPluginDocumented('plugin-myplugin')` checks every endpoint of
the plugin is described, and nothing else is. Only the part of JSON Schema
the core description uses is supported there: `type`, `enum`, `properties`,
`required`, `additionalProperties`, `items`, `oneOf` and local `$ref`.

## Templates {#plugins_templates}

Templates are in `templates/default/`, in the `@PluginGalette{Route}`
Twig namespace, and usually extend the core layout:

```twig
{% extends "page.html.twig" %}

{% block content %}
    <div class="ui segment">
        {# Your content here #}
    </div>
{% endblock %}
```

When they exist, `headers.html.twig` is included in `<head>` and
`scripts.html.twig` before `</body>` of every page.

`templates/default/` holds the base templates. A theme may override some of
them in a directory named after it (`templates/<theme>/`): Twig takes the
template from the theme directory when it exists there, from the base one
otherwise. A plugin with base templates only works with every theme.
`Plugins::getTemplatesPaths($id)` gives these directories, by priority.

Public files of the plugin are in its `webroot/` directory, given by
`Plugins::getWebrootPath($id)`; do not build it from templates paths.

Public files of the current theme, such as images, are given by
`theme_asset()`, which falls back to the base theme:

```twig
<img src="{{ base_path() }}/{{ theme_asset('images/galette.webp') }}" alt=""/>
```

`Galette\Core\Themes::assetPath()` gives the file path of the same file from PHP.

The address ends with the version of the file (`?v=...`), so browsers load it
again once it has changed: add nothing after it. `asset()` does the same for
scripts and stylesheets of the core:

```twig
<script nonce="{{ csp_nonce() }}" src="{{ base_path() }}/{{ asset('js/chartjs.min.js') }}"></script>
```

Static files of `webroot/` are served by the `plugin_res` route:

```twig
<link rel="stylesheet" href="{{ url_for('plugin_res', {'plugin': module_id, 'path': 'myplugin.css'}) }}">
<script nonce="{{ csp_nonce() }}" src="{{ url_for('plugin_res', {'plugin': module_id, 'path': 'myplugin.js'}) }}"></script>
```

### Content Security Policy {#plugins_csp}

Since Galette 2.0.0, a [Content Security Policy](https://developer.mozilla.org/docs/Web/HTTP/Guides/CSP)
is sent and enforced with every page.

Every `<script>` tag, inline or not, carries the nonce of the request:

```twig
<script nonce="{{ csp_nonce() }}">
    $('#my_button').on('click', function () { /* ... */ });
</script>
```

So do scripts of HTML fragments loaded with jQuery or the Fomantic API: Galette
sends the nonce of the page along with these requests. Fragments loaded with
`fetch()` must send it themselves, in the `X-Galette-Csp-Nonce` header.

Inline event handlers (`onclick="..."`), `javascript:` URLs, `eval()` and
`setTimeout()` with a string cannot be allowed: use event listeners.

Images can come from any `https:` origin. Any other content from outside of
Galette must be declared by the main class of the plugin, implementing
`Galette\Core\Plugins\ContentSecurityPolicyProviderInterface`: scripts and
frames of a payment provider, APIs called from the browser, the site a form
posts or redirects to...

```php
public function getCspSources(): array
{
    return [
        'form-action' => ['https://checkout.example.org'],
    ];
}
```

Directives are those of `Galette\Core\Csp::PLUGIN_DIRECTIVES`. Sources are
`https://` or `wss://` origins, with an optional wildcard on the first label
(`https://*.example.org`) and an optional path, or `data:` and `blob:` (except
for `script-src`). Invalid ones are logged and ignored.

To check a plugin, open the browser console on its pages: each violation is
reported there, and in Galette logs, as a warning.

### Colors {#plugins_colors}

Rather than hardcoded colors, stylesheets of plugins use the main colors of
the theme, exposed as CSS variables, with the current color as a fallback:

```css
.myplugin-box {
    color: var(--galette-ink, #606060);
    border: 1px solid var(--galette-line, #adadad);
}
```

| Variable | Use |
|----------|-----|
| `--galette-primary` | Main color (custom primary color if set) |
| `--galette-primary-text` | Text on the main color |
| `--galette-secondary` | Secondary color (custom secondary color if set) |
| `--galette-bg` | Page background |
| `--galette-ink` | Text |
| `--galette-line` | Borders |
| `--galette-link` | Links |

Each theme has a dark stylesheet of its own, which gives these variables their
dark values: a stylesheet using them follows the dark mode, hardcoded colors
stay as they are.

### Amounts and currency {#plugins_currency}

The `amount` filter writes an amount with the currency of the instance, in the
language of the user:

```twig
{{ activity.getPrice()|amount }}
```

Use it only for what is read: form fields and scripts need the raw number.

In a form, the amount component adds the symbol of the currency to the input:

```twig
{% include "components/forms/amount.html.twig" with {id: "price", value: activity.getPrice()} only %}
```

From PHP, get `Galette\Util\Currency` from the container, or inject it:

```php
$currency->format(12.5);       // 12,50 €
$currency->format(12.5, 'en_US');
$currency->getCode();          // EUR, or null when it is not set
$currency->getSymbol();
$currency->checkDecimals(12.345, $stored);  // error message, or null
```

`getFractionDigits()` tells how amounts are usually written, which is not always
the minor unit of ISO 4217: do not rely on it to send amounts to a payment
provider.

## Database {#plugins_database}

### Scripts

A plugin needing tables ships `scripts/mysql.sql` and `scripts/pgsql.sql`,
run from the plugins management interface. Tables use the `galette_`
prefix (replaced by the instance prefix).

Upgrades are `scripts/upgrade-to-<version>-mysql.sql` and
`scripts/upgrade-to-<version>-pgsql.sql` (or `upgrade-to-<version>.php`);
scripts with a version greater than the installed one are run, in order.
Bump `dbver` in `_define.php` accordingly.

### Update classes {#plugins_updates}

When SQL is not enough (translated values, data depending on the instance…),
`scripts/upgrade-to-<version>.php` declares an update class, in the
`Updates` sub-namespace of the plugin, named after the version without dots:

```php
<?php

declare(strict_types=1);

namespace GaletteMyPlugin\Updates;

use Galette\Updater\AbstractUpdater;

class UpgradeTo12 extends AbstractUpdater
{
    protected ?string $db_version = '1.2';

    public function __construct()
    {
        parent::__construct();
        //runs scripts/sql/upgrade-to-1.2-mysql.sql or scripts/sql/upgrade-to-1.2-pgsql.sql
        $this->setSqlScripts($this->db_version);
    }

    protected function update(): bool
    {
        return true;
    }

    protected function postUpdate(): bool
    {
        $insert = $this->zdb->insert('myplugin_kinds');
        $insert->values(['label' => _T('Default kind', 'myplugin')]);
        $this->zdb->execute($insert);
        return true;
    }
}
```

`preUpdate()`, `update()`, the SQL scripts (if any) and `postUpdate()` run in
that order. SQL scripts of an update class live in `scripts/sql/`: a
`scripts/upgrade-to-<version>-<engine>.sql` file would be taken for a script
of its own, and replaced by the update class of the same version.

The constants of `_config.inc.php` are available, and plugin translations are
loaded, in the language of the user running the update.
The plugin version is stored once all scripts have run.

### Default data {#plugins_default_data}

A plugin creating data on install implements
`Galette\Core\Plugins\InstallInitInterface`; its `installInit()` runs once
`scripts/mysql.sql` or `scripts/pgsql.sql` has created the tables, with plugin
translations loaded:

```php
class PluginGaletteMyPlugin extends GalettePlugin implements InstallInitInterface
{
    public function installInit(Db $zdb): void
    {
        $insert = $zdb->insert('myplugin_kinds');
        $insert->values(['label' => _T('Default kind', 'myplugin')]);
        $zdb->execute($insert);
    }
}
```

An exception is reported; the plugin is installed all the same, without
its default data.

### Laminas-Db

`Galette\Core\Db` builds and runs queries; table names are given without
prefix:

```php
$select = $this->zdb->select('myplugin_items');
$select->where(['id_adh' => $this->login->id]);
$results = $this->zdb->execute($select);

$insert = $this->zdb->insert('myplugin_items');
$insert->values(['name' => $name, 'id_adh' => $id_adh]);
$this->zdb->execute($insert);
$id = $this->zdb->getLastGeneratedValue($this);  // From the entity
```

Store a date that is not set as `NULL`. Data written by old versions may
hold `Galette\Core\Db::UNSET_DATE` (`1901-01-01`) instead: compare to the
constant rather than to the literal when reading it.

### Doctrine DBAL {#plugins_dbal}

Since Galette 2.0.0, [Doctrine DBAL](https://www.doctrine-project.org/projects/dbal.html)
is available on the same connection, and in the same transactions, as Laminas
queries. Prefer it for new code: Laminas queries will be deprecated, then
removed in a later major version, announced beforehand.

`$zdb->qb()` returns a query builder, and `$zdb->dbal` runs plain SQL. Values are
always bound as parameters, never concatenated; unlike with Laminas, tables are
not prefixed for you:

```php
$name = $this->zdb->qb()
    ->select('i.name')
    ->from(PREFIX_DB . 'myplugin_items', 'i')
    ->where('i.id_item = :id')
    ->setParameter('id', $id)
    ->fetchOne();

$this->zdb->dbal->insert(PREFIX_DB . 'myplugin_items', ['name' => $name]);
```

`$zdb->rows($query)` runs a select query and returns the same kind of result as
`$zdb->execute()`. `Pagination::setLimits()` accepts both kinds of queries.

Transactions are started from `Galette\Core\Db` (`beginTransaction()`,
`commit()`, `rollback()`), not from `$zdb->dbal`. They can be nested: a
`rollback()` only cancels what was done since the matching `beginTransaction()`.

### AbstractEntity

`Galette\Entity\AbstractEntity` (since 1.3.0) provides CRUD operations from
PHP attributes:

```php
<?php

declare(strict_types=1);

namespace GaletteMyPlugin\Entity;

use Galette\Entity\AbstractEntity;
use Galette\Entity\Attributes\Column;

class Item extends AbstractEntity
{
    public const TABLE = 'myplugin_items';  // Without prefix
    public const PK = 'id_item';

    #[Column(name: 'id_item')]
    protected int $id;

    #[Column]
    protected string $name;

    #[Column(name: 'creation_date', insertable: true, updatable: false)]
    protected string $creationDate;

    protected function preInsert(): bool
    {
        $this->creationDate = date('Y-m-d');
        return true;  // false cancels the operation
    }
}
```

`#[Column]` accepts `name` (defaults to the property name), `type` (one of
`Column::TYPE_STRING`, `TYPE_INT`, `TYPE_BOOL`, `TYPE_DATE`,
`TYPE_DATETIME`, `TYPE_TIMESTAMP`, `TYPE_FLOAT`, `TYPE_JSON`; inferred from
the PHP type otherwise), `insertable` and `updatable` (both `true` by
default).

Entities are handled with `save()` (insert or update), `load(int $id)`,
`loadFromRS()` and `delete()`; `preInsert()`, `postInsert()`,
`preUpdate()`, `postUpdate()`, `preDelete()` and `postDelete()` hooks can
be overridden.

### Geographic positions {#plugins_positions}

Since Galette 2.0.0, a plugin can store positions of its own objects, under a
type prefixed with its name:

```php
$positions = $this->factory->make(\Galette\Maps\Positions::class);
$positions->set('myplugin_place', $id, $latitude, $longitude);
$position = $positions->get('myplugin_place', $id);  // null, or latitude and longitude
```

Nothing removes a position along with its object: the plugin calls
``$positions->remove('myplugin_place', $ids)``.

## Events

Galette dispatches events with
[league/event](https://event.thephpleague.com/). Each is a
`Galette\Events\GaletteEvent`, whose `getObject()` returns the object
concerned:

| Object | Events |
|--------|--------|
| Member | `member.add`, `member.edit`, `member.before_remove`, `member.remove` |
| Contribution | `contribution.add`, `contribution.edit`, `contribution.remove` |
| Transaction | `transaction.add`, `transaction.edit`, `transaction.remove` |
| Group | `group.add`, `group.edit`, `group.before_remove`, `group.remove` |

To listen to them, add a `PluginEventProvider` class to the plugin
namespace, implementing `League\Event\ListenerSubscriber`. It is built
from the container, so `#[Inject]` works:

```php
<?php

declare(strict_types=1);

namespace GaletteMyPlugin;

use DI\Attribute\Inject;
use Galette\Core\Db;
use Galette\Entity\Adherent;
use Galette\Events\GaletteEvent;
use League\Event\ListenerRegistry;
use League\Event\ListenerSubscriber;

class PluginEventProvider implements ListenerSubscriber
{
    #[Inject]
    protected Db $zdb;

    public function subscribeListeners(ListenerRegistry $acceptor): void
    {
        $acceptor->subscribeTo(
            'member.add',
            function (GaletteEvent $event): void {
                /** @var Adherent $member */
                $member = $event->getObject();
                // ...
            }
        );
    }
}
```

`Galette\Events\MemberListener` and `ContribListener` are core examples.

## Translations

Plugins use gettext; the domain is the plugin `route`:

```php
_T('My string', 'myplugin');
```

```twig
{{ _T('My string', 'myplugin') }}
```

Sources are `lang/<domain>.pot` and `lang/<domain>_<locale>.utf8.po`; MO files
are compiled by `bin/console dev:compile-locales` and are not
versioned.

Strings are extracted from Galette, with the plugin directory name:

```bash
bin/console dev:extract plugin-myplugin
```

It reads the PHP files of the plugin root and of `lib/`, and the templates of
`templates/default/`, then writes `lang/<domain>.pot` and
`lang/<domain>_en_US.po`. The domain is the name of the POT file, or the plugin
`route` the first time. `xgettext` and `msginit`, from gettext tools, are
required. Plugins no longer need their own extraction scripts; a
`lang/Makefile` may only call the command.

Plurals, contexts and placeholders are explained in
[Translations](@ref development_translations); give the plugin domain as last
parameter: ``_Tn($singular, $plural, $count, 'myplugin')``.

## Third-party libraries {#plugins_libraries}

A plugin that needs a PHP library Galette does not have requires it in a
`composer.json` file of its own, and loads it from the plugin, at the top of
`_routes.php` for example:

```php
require_once __DIR__ . '/vendor/autoload.php';
```

`vendor/` is not versioned: run `composer install` in the plugin directory after a
checkout, and ship `vendor/` in the release archives, as users do not have
Composer. Do not require a library Galette already ships, two versions of it
would conflict. `plugin-stripe` is an example.

## Code quality {#plugins_quality}

A plugin is checked with the core tools and rules, from its directory under
`galette/plugins/`; the core development dependencies must be installed.

- PHP_CodeSniffer finds the core `.phpcs.xml` from the plugin directory: a
  plugin has no configuration of its own;
- Rector is run from the core root, with the core `rector.php` and the
  plugin paths;
- ESLint is run from the core root, whose `eslint.config.mjs` knows the
  plugin layout: `npx eslint galette/plugins/plugin-myplugin`;
- php-cs-fixer and PHPStan read the core configuration from the plugin one:

```php
<?php

// .php-cs-fixer.dist.php
$finder = (new PhpCsFixer\Finder())
    ->in([
        __DIR__ . '/lib',
        __DIR__ . '/tests',
    ])
;

/** @var PhpCsFixer\Config $config */
$config = require __DIR__ . '/../../../.php-cs-fixer.common.php';

return $config
    ->setCacheFile(sys_get_temp_dir() . '/php-cs-fixer.plugin-myplugin.cache')
    ->setFinder($finder)
;
```

```neon
# phpstan.neon
parameters:
    level: 6
    paths:
        - lib/
        - tests/
    scanFiles:
        - _config.inc.php
includes:
    - ../../../phpstan-plugins.neon
```

`phpstan-plugins.neon` brings the core stubs and extensions (Safe functions,
deprecations, PHPUnit, cognitive complexity). Errors that cannot be fixed
right away go in a baseline, generated with
`../../vendor/bin/phpstan analyze --generate-baseline` and included from
`phpstan.neon`.

The `plugin-lint.yml` reusable workflow of
[galette/.github](https://github.com/galette/.github) runs all these checks,
plus Twig CS and the headers check, on a plugin repository.

## License {#plugins_license}

Official plugins are released under GPL version 3 or later, like Galette. Put the
text of the license in the plugin directory (`LICENSE` or `COPYING`), and a header
in each PHP file:

```php
/**
 * This file is part of Galette My Plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */
```

From the core root, this command checks headers, and writes them with `--fix`:

```bash
bin/console dev:headers --directory=galette/plugins/plugin-myplugin \
    --project-name="Galette My Plugin" --start-year=2026
```

`--owner` and `--project-url` replace the copyright owner and the address.

## Disabling a plugin

Plugins are enabled and disabled from the plugins management interface,
which writes a `plugin_<id>_disabled` file in the plugins data directory.
An `_disabled` file in the plugin directory still works, but is deprecated
and migrated automatically.

## Examples

Existing plugins, on [galette-plugins](https://github.com/galette-plugins),
are the best examples:

- `plugin-events`: CRUD, permissions, public pages, emails, console commands, fixtures;
- `plugin-objectslend`: PDF, pictures, update classes, scheduled tasks;
- `plugin-stripe`: payments, public pages, external origins.
