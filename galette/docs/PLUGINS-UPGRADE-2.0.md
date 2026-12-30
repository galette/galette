# Upgrading plugins to Galette 2.0 {#upgrade20}

This page lists what a plugin written for Galette 1.3 must change to run on
Galette 2.0. New features plugins can use are described in
[Plugin development](@ref plugins), and summed up [below](@ref upgrade20_new_possibilities).

A change that breaks plugins documents itself here, in the same pull request,
when plugins do use what it changes.

[TOC]

## Where to start

1. Set `compver` to `2.0.0`, in a [plugin definition](@ref upgrade20_plugin_definition):
   plugins still declaring `1.3.0` are disabled.
2. Replace [globals and direct instantiations](@ref upgrade20_services_instead_of_globals) with injected
   services and the object factory: this is most of the work.
3. Add the [nonce](@ref upgrade20_content_security_policy) to every `<script>` tag.
4. Run PHPStan [with the core configuration](@ref plugins_quality): it finds the
   removed methods and changed signatures this page does not list, because no
   known plugin uses them.

PHP 8.3 is the minimum, as for 1.3.

## Plugin definition {#upgrade20_plugin_definition}

`_define.php` returns a `Galette\Core\Plugins\PluginDefinition` instead of
calling `$this->register()`. Arguments are the same; CSRF exclusions move from
`$this->setCsrfExclusions()` to the `csrf_exclusions` argument.

Before:

```php
/** @var \Galette\Core\Plugins $this */
$this->register(
    name: 'Galette My Plugin',
    desc: 'My plugin description',
    author: 'Your Name',
    version: '1.0.0',
    compver: '1.3.0',
    route: 'myplugin',
    date: '2026-01-15',
    acls: ['myplugin_list' => 'member'],
    dbver: 1.0
);
$this->setCsrfExclusions(['/myplugin_notify/']);
```

After:

```php
use Galette\Core\Plugins\PluginDefinition;

return new PluginDefinition(
    name: 'Galette My Plugin',
    desc: 'My plugin description',
    author: 'Your Name',
    version: '1.1.0',
    compver: '2.0.0',
    route: 'myplugin',
    date: '2026-12-15',
    acls: ['myplugin_list' => 'member'],
    dbver: 1.0,
    csrf_exclusions: ['/myplugin_notify/']
);
```

Do not forget the `return`: without it, the plugin is disabled as invalid.
`$this->register()` still works, but is deprecated.

See [Registration](@ref plugins_define).

## Services instead of globals {#upgrade20_services_instead_of_globals}

The core no longer sets any of its globals: `$zdb`, `$preferences`, `$login`,
`$container`, `$routeparser`, `$i18n`, `$hist`, `$emitter`... Get services by
their class name, from the constructor or with `#[Inject]`:

```php
// Before
public function getMenus(): array
{
    global $login;
    //...
}

// After
#[Inject]
protected Login $login;
```

The string aliases of the container, deprecated since 1.2.1, are removed as
well: `$container->get('login')` becomes
`$container->get(\Galette\Core\Login::class)`, and so on for `zdb`,
`preferences`, `history`, `plugins`...

### Building objects

Core entities and repositories receive their services from their constructor.
Do not build them with `new`: use `Galette\Core\ObjectFactory`, available in
controllers as `$this->factory` and injected elsewhere. Give it runtime values
only, by name; services are injected:

```php
// Before
$group = new Group($id);
$member = new Adherent($this->zdb, $id, ['groups' => true]);
$members = new Members($filters);

// After
$group = $this->factory->make(Group::class, ['args' => $id]);
$member = $this->factory->make(Adherent::class, ['args' => $id, 'deps' => ['groups' => true]]);
$members = $this->factory->make(Members::class, ['filters' => $filters]);
```

This is the case for `Adherent`, `Group`, `Contribution`, `Members`, `Groups`,
`GaletteMail` and `Texts` among others. The classes of the plugin can be built
the same way, and receive services too.

Two parent constructors changed:

- `Galette\Entity\AbstractEntity` takes `Db`: call
  `parent::__construct($zdb)`, and use `$this->zdb`;
- `Galette\IO\Pdf` takes `Preferences`, `I18n` and `Logo`, see [PDF](@ref upgrade20_pdf).

### Changed methods

| Before | After |
|--------|-------|
| `Members::getDropdownMembers($zdb, $login, $current)` | `getDropdownMembers($current)` |
| `Groups::loadGroups($id, $managed, false)` | `Groups::getMemberGroupIds($zdb, $id, $managed)` for identifiers; `loadGroups($id, $managed)` returns groups, and is no longer static |
| `Groups::getSimpleList()` | `Groups::getSimpleList($zdb)` |
| `Social::getListForMember($id_adh)` | `Social::getListForMember($zdb, $id_adh)` |
| `Picture::upload($files, $key)` | `upload($files, $key, $preferences)` |
| `GalettePlugin::getPublicMenuItems()` | `getPublicMenuItems($preferences, $login)` |

### Session

Entities hold services, and can no longer be stored in session. To display a
form again after a failed submission, keep the submitted values instead:

```php
// on failure, in the store action
$this->keepFormValues('myplugin_thing_' . ($id ?? 'new'), $post);

// in the form page: null, or the values to check and display again
$kept = $this->pullFormValues('myplugin_thing_' . ($id ?? 'new'));
```

The core no longer stores its own there: the `member`, `contribution`,
`transaction` and `mailing` entries are gone.

## List filters

`Galette\Core\Pagination` and the filters of the core are given `Preferences`
when built:

```php
// Before
$filters = new ThingsList();

// After
$filters = new ThingsList($this->preferences);
```

A filter extending `Pagination` must not redefine the constructor just to call
`reinit()`: remove it. If it does something else, it calls the parent one:

```php
public function __construct(Preferences $preferences)
{
    parent::__construct($preferences);
    //...
}
```

## Permissions

Roles made of permissions replace group managers preferences, which are
removed: reading one of them fails. Check the permission instead.

| Removed preference | Permission |
|--------------------|------------|
| `pref_bool_create_member` | `member:create-child` |
| `pref_bool_groupsmanagers_create_member` | `member:create` |
| `pref_bool_groupsmanagers_edit_member` | `member:edit` |
| `pref_bool_groupsmanagers_edit_groups` | `group:edit` |
| `pref_bool_groupsmanagers_mailings` | `mailing:send` |
| `pref_bool_groupsmanagers_exports` | `member:export`, `member:print`, `group:export` |
| `pref_bool_groupsmanagers_create_contributions` | `contribution:create` |
| `pref_bool_groupsmanagers_see_contributions` | `contribution:read` |
| `pref_bool_groupsmanagers_create_transactions` | `transaction:create` |
| `pref_bool_groupsmanagers_see_transactions` | `transaction:read` |

Permissions cover administrators and staff members as well, so the whole
condition goes:

```php
// Before
if (
    !$this->login->isAdmin()
    && !$this->login->isStaff()
    && !$this->preferences->pref_bool_groupsmanagers_exports
) {
    // access denied
}

// After
if (!$this->accessControl->can('member:export')) {
    // access denied
}
```

In templates, use `can('member:export')`. Without a subject, `can()` accepts a
group manager who has the permission on at least one group; pass the object to
check it against its own groups.

ACLs levels (`member`, `groupmanager`, `staff`, `admin`, `superadmin`) and
methods such as `$login->isStaff()` still work, but do not follow what
administrators set in roles: a plugin should declare its own permissions. See
[Permissions](@ref plugins_permissions).

## Routes

`_routes.php` still works, but is optional: routes can be declared with
`#[Route]` attributes on the controllers of `lib/{Namespace}/Controllers/`.

Before, in `_routes.php`:

```php
$app->get(
    '/list',
    [MyController::class, 'list']
)->setName('myplugin_list')->add(Authenticate::class);
```

After, on the controller method:

```php
use Galette\Controllers\Attributes\Route;

#[Route(name: 'myplugin_list', pattern: '/list')]
public function list(Request $request, Response $response): Response
```

Authentication is required by default: set `requiresAuth: false` on public
routes. See [Routes](@ref plugins_routes).

## Menus, dashboards and actions

The `MenuProviderInterface`, `DashboardProviderInterface`,
`MemberActionProviderInterface` and `NewsProviderInterface` methods do not
change. Static methods deprecated since 1.2.2 are no longer called; implement
the interfaces instead:

| No longer called | Interface |
|------------------|-----------|
| `getMenusContents()`, `getPublicMenusItemsList()` | `MenuProviderInterface` |
| `getDashboardsContents()`, `getMyDashboardsContents()` | `DashboardProviderInterface` |
| `getListActionsContents()`, `getDetailedActionsContents()` | `MemberActionProviderInterface` |

Entries are now checked: one without a `label`, or with neither a `route` name
nor `children`, throws an `\InvalidArgumentException`.

Dashboard cards display a drawing, no longer an emoji: replace `icon` with `image`,
the path of a square SVG file in the `webroot/` directory of the plugin.
Galette no longer provides Twemoji: `<em data-emoji="...">` displays nothing.

Move the settings pages of the plugin to the `configuration` menu, the menu of
the plugin being best kept for what it manages. See
[Settings in the configuration menu](@ref plugins_settings_menu).

## Templates and public files

Templates are layered, since a theme may override some of them. Do not build
the path of public files from the templates one:

```php
// Before
$this->plugins->getTemplatesPathFromName('Galette My Plugin') . '/../../webroot/images/default.png'

// After
$this->plugins->getWebrootPath($plugin_id) . '/images/default.png'
```

For files of the core theme, use `theme_asset('images/...')` in templates
rather than the `GALETTE_THEME` constant. See [Templates](@ref plugins_templates).

## Content Security Policy {#upgrade20_content_security_policy}

Galette sends and enforces a Content Security Policy: what does not follow it is
blocked, and reported in the browser console and in Galette logs.

- Every `<script>` tag needs `nonce="{{ csp_nonce() }}"`, those of fragments
  loaded with AJAX included.
- Inline handlers (`onclick="..."`) and `javascript:` URLs do not work anymore:
  use event listeners.
- Other sites the plugin loads scripts or frames from, or sends forms to, such
  as a payment page, must be declared with
  `ContentSecurityPolicyProviderInterface`.

See [Content Security Policy](@ref plugins_csp).

## Database

Existing Laminas queries run unchanged: nothing has to be rewritten. Doctrine
DBAL is available for new ones, see [Doctrine DBAL](@ref plugins_dbal).

Nested transactions now use savepoints: a `rollback()` inside a nested
transaction only cancels what was done since the matching
`beginTransaction()`. The outer transaction goes on, and its caller decides
whether to commit it or not: do not ignore the failure.

In tests, integers are now read from the database as integers, as they are in
production: `assertSame('12', $row->id)` becomes `assertSame(12, $row->id)`.

## Parents of members {#upgrade20_members_parents}

A member can be attached to several parents. The `parent_id` column of the
members table is removed: each link is a row of `Adherent::PARENTS_TABLE`
(`members_parents`), with the member in `id_adh` and its parent in
`id_parent`. Queries that read `parent_id`, or join on it, have to be
rewritten.

| Before | After |
|--------|-------|
| `$member->parent` | `$member->getParents()`, members by identifier |
| `$member->parent_id` | `$member->getParentIds()` |
| `$member->setParent($id)` | `$member->setParents([$id])` |

The three still work and are deprecated. Both properties give the parent the
member was attached to first, and log a warning; `setParent()` leaves the
member with that only parent. `hasParent()` and the `parent` dependency are
unchanged.

To know whether a user is a member or one of its parents, do not read links:
inject `Galette\Access\Ownership`.

```php
// Before
if ($member->id === $login->id || $member->parent_id === $login->id) {
    // own card, or the card of a child
}

// After
if ($this->ownership->owns($this->login, $member->id)) {
    // own card, or the card of a child
}
```

`ownedIds()` gives the identifiers of these members, and `predicate()`
restricts a query to them.

Each link tells whether the parent can change their child, or only see it
(`can_edit`). Pass `write: true` when it is about changing something: a child
its parent can only see is then not owned.

```php
if ($this->ownership->owns($this->login, $member->id, write: true)) {
    // own card, or the card of a child the user can change
}
```

A permission granted to members on what they own (`owner: true`) follows the
same rule: parents who can only see their child are not granted, unless the
permission is declared with `readonly: true`. Declare so the permissions that
only let see data, as `member:read` or `contribution:read` are.

```php
new Permission(
    name: 'myplugin:read',
    label: _T('Display things', 'myplugin'),
    owner: true,
    readonly: true
)
```

A member without email address is written to through all its parents. A
message sent to a member goes to each address `getEmails()` returns, one message
per address: `getEmail()` only gives the first one.

```php
// Before
$mail->setRecipients([$member->getEmail() => $member->sname]);
$mail->send();

// After
foreach ($member->getEmailRecipients() as $email => $parent_id) {
    // contact details the member does not have are the ones of that parent
    $member->setContactParent($parent_id);
    $mail = $this->factory->make(GaletteMail::class);
    $mail->setRecipients([$email => $member->sname]);
    // ...
    $mail->send();
}
$member->setContactParent(null);
```

Pass `editors: true` to both methods when the message gives access to the
account of the member, as a link to set a password does: parents who can only
see their child are then left out. `getPostalAddresses()` does the same for
postal mail.

`getEmail()`, `getAddress()`, `getZipcode()`, `getTown()`, `getRegion()` and
`getCountry()` still give a single value: the one of the parent attached first
that has any. A parent who is logged in only gets their own contact details
this way, never the ones of another parent, unless they manage the member.

`Galette\Core\MailingRecipient` has an `emails` property, and `getEmails()` and
`getValidEmails()` methods: `email` is the first address only.

## Pictures

Pictures are no longer stored in the database: the file on disk is the only
copy. For a class extending `Galette\Core\Picture`:

- remove the `TABLE` and `PK` constants, and the `$tbl_prefix` property;
- `delete()` has no parameter anymore;
- `upload()` applies the size limit set by the administrator for pictures,
  replacing the one given to the constructor. A class with a limit of its own
  overrides `setUploadLimits()`:

```php
public function setUploadLimits(int $maxlength, ?array $extensions = null): void
{
    parent::setUploadLimits($this->plugin_maxlength ?? $maxlength, $extensions);
}
```

Drop the pictures table, from the install scripts and with an
[update class](@ref plugins_updates). It first writes the pictures missing on
disk, from `update()`, which runs before its SQL script: if one cannot be
written, the update stops and the table is kept.

```php
protected function update(): bool
{
    return $this->restorePictures(
        MYPLUGIN_PREFIX . 'pictures',   //table, without Galette prefix
        'object_id',                    //id column
        GALETTE_PHOTOS_PATH . 'myplugin/'
    );
}
```

## PDF {#upgrade20_pdf}

TCPDF is replaced by [tc-lib-pdf](https://github.com/tecnickcom/tc-lib-pdf),
without any compatibility layer: classes extending `Galette\IO\Pdf` must be
ported to the methods it provides. Build them with the object factory.

Positions are absolute, in millimeters from the top left corner of the page.
tc-lib-pdf has no current position; `Galette\IO\Pdf` keeps one, so documents
can still be written sequentially.

| TCPDF | Galette 2.0 |
|-------|-------------|
| `AddPage()` | `newPage(?string $orientation = null)` |
| `SetMargins()`, `setPageOrientation()` | `setPageMargins()`, `$this->orientation`, in `init()` |
| `SetAutoPageBreak()` | `setAutoPageBreak(bool)`; text cells never break pages, call `checkPageBreak(?float $height)` |
| `SetFont($family, $style, $size)` | `setFont(?string $style, ?float $size)`, the font is always DejaVu Sans |
| `SetTextColor(r, g, b)`, `SetDrawColor()`, `SetFillColor()` | ``setTextColor('#rrggbb')``, ``setDrawColor('#rrggbb')``, `fill` argument of `text()` |
| `Cell()`, `MultiCell()`, `Write()` | `text()`; `wrap: false` keeps it on a single line, as `Cell()` did |
| `writeHTML()`, `writeHTMLCell()`, `MultiCell(..., ishtml: true)` | `writeHTML(string $html, ?float $x, ?float $y, float $w, float $h)` |
| `Image()`, `Rect()`, `Line()` | `image()`, `rect()`, `line()` |
| `GetStringWidth()` | `stringWidth()` |
| `GetX()`, `GetY()`, `SetX()`, `SetY()`, `SetXY()`, `Ln()` | `getX()`, `getY()`, `setXY()`, `ln()` |
| `Header()`, `Footer()` overrides | `drawPageHeader(int $page, int $total)`, drawn once all pages exist; the footer comes from the models |
| ``Output($name, 'D')``, ``Output($name, 'S')`` | `getContents()`, the controller writes it in the response |

PHP methods names are case insensitive: a private `addHtmlCell()` in a plugin
class now clashes with the `addHTMLCell()` of tc-lib-pdf.

In HTML contents, images must be given as `data:` URIs (see `Pdf::getDataUri()`);
TCPDF `@` prefixed sources are not supported. Tables are not mirrored for
right-to-left languages, `Pdf::getHTMLTable()` builds a table that is.

A class set in `pref_adhesion_form` is built with the object factory too, with
the member given as `adh`, and must extend `Galette\IO\PdfAdhesionForm`.

## Discontinued plugins

The maps plugin is part of Galette: it is disabled, and members positions are
taken over on update. The `fullcard` and `paypal` plugins are discontinued, and
have not been ported.

## New possibilities {#upgrade20_new_possibilities}

Nothing to change for these, but a plugin may gain from them:

- [permissions](@ref plugins_permissions) of its own, granted from roles;
- [commands and scheduled tasks](@ref plugins_console), run by the single cron
  job of the instance;
- [emails](@ref plugins_texts), edited along with those of the core;
- [amounts](@ref plugins_currency) written with the currency of the instance;
- [colors](@ref plugins_colors) of the theme, dark mode included;
- [dynamic fields](@ref plugins_dynamic_fields) on its own objects;
- [geographic positions](@ref plugins_positions) of its own objects;
- [tables](@ref plugins_exportable_tables) offered on the exports page, where
  those of plugins no longer are by default.
