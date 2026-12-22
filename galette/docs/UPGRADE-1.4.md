# Upgrading plugins to Galette 1.4 {#upgrade14}

This page lists what a plugin must change to run on Galette 1.4. It is
updated with the code: every change that breaks plugins documents itself
here, in the same pull request.

For plugins development in general, see [Plugin development](@ref plugins).

[TOC]

## Requirements

PHP 8.3 minimum, as for 1.3.

The compatibility version is now `1.4.0`: plugins must declare ``compver: '1.4.0'``,
those still declaring `1.3.0` are disabled.

## Removed methods and classes

These were deprecated, unused by the core, or both. Search your plugin for
them and use the replacement when there is one.

| Removed | Use instead |
|---------|-------------|
| `PluginControllerTrait::getModuleRoute()` | ``$this->module_info['module']['route']`` |
| `Plugins::getDisabledModule($id)` | `$plugins->getDisabledModules()[$id] ?? null` |
| `Preferences::cleanHtmlValue($value)` | `Galette\Util\Html::clean($value)` |
| `Galette\Util\Text::convertHtmlToText($html)` | `Galette\Util\Html::convertToText($html)` |
| `Galette\IO\PdfMembersCardsAdaptative` | `Galette\IO\PdfMembersCards` |
| `AbstractEntity::getPkField()` | `static::PK`, or `MyEntity::PK` |
| `AbstractEntity::store($zdb)` | `save()` |
| `ScheduledPayments::getListFromContribution($id)` | set `$filters->from_contribution = $id`, then `getList(as_object: true)` |

Removed without replacement:

- `Picture::missingInDb()`
- `FieldsConfig::migrateRequired()`
- `Mailing::getAttachmentErrorMessage()`
- `Csv::getAcceptedSeparators()`, `Csv::getAcceptedQuotes()`
- `Reminder::isSuccess()`
- `FeatureFlagManager::getAccessedFlags()`
- `I18n::updateTranslation()` (protected trait method)
- `FakeData::addSuccess()`, `FakeData::addWarning()`
- `TwoFactorAuth::MODE_DISABLED` and `TwoFactorAuth::isEnabled()`: two-factor
  authentication can no longer be turned off, "optional" is the lowest policy

`config/local_acls.inc.php` is no longer looked for. It was never included,
so ACLs overrides must still be declared in the plugin `_define.php`.

## Templates and public files paths

Templates are layered: a theme may override some of them, so a plugin no
longer has one templates directory.

| Deprecated | Use instead |
|------------|-------------|
| `Plugins::getTemplatesPath($id)` | `$plugins->getTemplatesPaths($id)`, the directories by priority |
| `Plugins::getTemplatesPathFromName($name) . '/../../webroot/...'` | `$plugins->getWebrootPath($id) . '/...'` |
| `constant('GALETTE_THEME') ~ 'images/...'` in templates | `theme_asset('images/...')` |

The deprecated methods return the base templates directory,
`templates/default/`, whatever the theme.

Public files of the former `default` theme are now those of the `classic` one,
in `webroot/themes/classic/`: use `theme_asset()` or `Themes::assetPath()`
instead of a hardcoded `themes/default/` path. Templates do not move, base ones
are still in `templates/default/`, for the core as for plugins.

## Container aliases

Deprecated since 1.2.1, the string aliases of the container are removed.
Get services, or inject them, by their class name:

| Removed | Use instead |
|---------|-------------|
| `zdb` | `Galette\Core\Db` |
| `login` | `Galette\Core\Login` |
| `preferences` | `Galette\Core\Preferences` |
| `plugins` | `Galette\Core\Plugins` |
| `history` | `Galette\Core\History` |
| `i18n` | `Galette\Core\I18n` |
| `l10n` | `Galette\Core\L10n` |
| `logo` | `Galette\Core\Logo` |
| `print_logo` | `Galette\Core\PrintLogo` |
| `translator` | `Galette\Core\Translator` |
| `fields_config` | `Galette\Entity\FieldsConfig` |
| `lists_config` | `Galette\Entity\ListsConfig` |
| `flash` | `Slim\Flash\Messages` |
| `event_manager` | `League\Event\EventDispatcher` |

```php
// Before
$login = $container->get('login');

// After
$login = $container->get(\Galette\Core\Login::class);
```

`LightSlimApp` is removed as well.

## Entities built from the container

Entities and repositories receive the services they need from their
constructor instead of reading globals. Build them through the container,
giving only runtime values by name; services are injected:

```php
// Before
$group = new \Galette\Entity\Group($id);
$groups = new \Galette\Repository\Groups($zdb, $login);

// After, from a controller
$group = $this->factory->make(\Galette\Entity\Group::class, ['args' => $id]);
$groups = $this->factory->make(\Galette\Repository\Groups::class);
```

`$this->factory` is a `Galette\Core\ObjectFactory`, injected in every
controller; inject it wherever objects are built.

| Class | Constructor change |
|-------|--------------------|
| `Galette\Entity\Group` | `Db`, `History`, `EventDispatcher` and `AccessControl` come before `$args` |
| `Galette\Repository\Groups` | `AccessControl` and `ObjectFactory` added after `Db` and `Login` |
| `Galette\Entity\AbstractEntity` | takes `Db`: subclasses call `parent::__construct($zdb)`; `getDB()` is removed, use `$this->zdb` |
| `Galette\Access\Role` | `Db` comes before `$args` |
| `Galette\Entity\Title` | `Db` comes before `$args` |
| `Galette\Entity\Transaction` | `Preferences`, `EventDispatcher`, `AccessControl` and `ObjectFactory` added after `Db` and `Login` |
| `Galette\Entity\Contribution` | `Preferences`, `History`, `EventDispatcher`, `AccessControl` and `ObjectFactory` added after `Db` and `Login` |
| `Galette\Repository\Contributions` | `AccessControl` and `ObjectFactory` added after `Db` and `Login`, before `$filters` |
| `Galette\Repository\Transactions` | `AccessControl` and `ObjectFactory` added after `Db` and `Login`, before `$filters` |
| `Galette\Entity\ScheduledPayment` | `Login`, `Preferences` and `ObjectFactory` added after `Db` |
| `Galette\Repository\ScheduledPayments` | `AccessControl` and `ObjectFactory` added after `Db` and `Login`, before `$filters` |
| `Galette\IO\ScheduledPaymentsCsv` | `ObjectFactory` added after `Db` and `Login` |
| `Galette\IO\ContributionsCsv` | `ObjectFactory` added after `Db` and `Login` |
| `Galette\Repository\Members` | `Db`, `Login`, `Preferences`, `History`, `EventDispatcher`, `AccessControl`, `ObjectFactory` and the members fields come before `$filters` |
| `Galette\Repository\Reminders` | `Db`, `Preferences` and `ObjectFactory` come before `$selected` |
| `Galette\IO\MembersCsv` | `ObjectFactory` and `AccessControl` added after `Status` |
| `Galette\Entity\Adherent` | `Login`, `Preferences`, `History`, `EventDispatcher`, `AccessControl`, `ObjectFactory`, `I18n`, `FieldsConfig`, `RouteParser` and the members fields added after `Db`, before `$args` |
| `Galette\Entity\Group` | `ObjectFactory` added before `$args` |
| `Galette\Events\ContribListener` | `ObjectFactory` added after `Db` |
| `Galette\IO\CsvIn` | `ObjectFactory` and `I18n` added after `Status`, `Preferences` after `Db` |
| `Galette\IO\News` | `I18n` added after `$requested_url` |
| `Galette\Navigation\NewsFeed` | `I18n` added after `Plugins` |
| `Galette\Entity\PdfModel` and its subclasses | `Login`, `I18n` and `RouteParser` added after `Preferences` |
| `Galette\IO\Pdf` | `I18n` and `Logo` added after `Preferences`, before `$model` |
| `Galette\IO\PdfContribution` | `Db` removed; `I18n`, `Logo` and `ObjectFactory` follow `Preferences` |
| `Galette\IO\PdfAdhesionForm` | `I18n`, `Logo` and `ObjectFactory` added after `Preferences` |
| `Galette\IO\PdfAttendanceSheet` | `Db` removed; `I18n`, `Logo` and `ObjectFactory` follow `Preferences`, before `$data` |
| `Galette\IO\PdfGroups` | `I18n` and `Logo` added after `Preferences` |
| `Galette\IO\PdfMembersCards` | `I18n`, `Logo` and `Db` added after `Preferences` |
| `Galette\IO\PdfMembersLabels` | `I18n` and `Logo` added after `Preferences` |
| `Galette\Core\GaletteMail` | `I18n`, `RouteParser`, `Db` and `ObjectFactory` added after `Preferences` |
| `Galette\Core\Mailing` | `I18n`, `RouteParser`, `Db` and `ObjectFactory` added after `Preferences`, before `$members` |
| `Galette\Core\MailingQueue` | `History`, `RouteParser` and `ObjectFactory` added after `Preferences`; `setReminderContext()` is removed |
| `Galette\Core\SysInfos` | takes `ObjectFactory` |
| `Galette\Events\MemberListener` | `ObjectFactory` added after `Db` |
| `Galette\Maps\Coordinates` | `AccessControl` added after `Login` |
| `Galette\Entity\Reminder` | `Db`, `Preferences` and `ObjectFactory` come before `$args` |
| `Galette\Entity\Texts` | `Db` comes before `Preferences`, `Login` and `I18n` after, before the now last `$routeparser` |
| `Galette\IO\Charts` | `Db` and `Preferences` come before `$types` |
| `Galette\Entity\SavedSearch` | `Preferences` added after `Login`, before `$args` |
| `Galette\Repository\SavedSearches` | `Preferences` added after `Login`, before `$filters` |

`Galette\Repository\Groups::exists()` checks a group exists without building it.

A member is checked against the login it was built with, the current one unless
another is given as `current_login`; replacing the `$login` global no longer changes it.

The `$container`, `$hist`, `$emitter` and `$routeparser` globals are no longer
set: get the object factory, `History`, `EventDispatcher` or `RouteParser` from
the constructor, or from the container a controller is given.
`Social::$member` is removed: build the member from `Social::$id_adh`.

The `$zdb`, `$preferences` and `$login` globals are no longer set either: get
`Db`, `Preferences` and `Login` from constructors or with `#[Inject]` instead.
Nor are the `$i18n`, `$translator`, `$l10n`, `$language` and `$installer`
globals: get `I18n` from constructors as well; `_T()` and the other translation
functions rely on translation services the application registers in
`Galette\Core\Translation`, which also gives dynamic translations through
`Translation::dynamic()`.

Some methods lose the services they were given, now injected:

| Method | Change |
|--------|--------|
| `Members::getDropdownMembers($zdb, $login, $current)` | `getDropdownMembers($current)` |
| `Reminders::getList($zdb, $nomail)` | `getList($nomail)` |
| `MailingQueue::getSendingSelect()`, `getSendingMailingIds($ids)` | static, `Db` added first |
| `Groups::getSimpleList($as_groups)` | `getSimpleList($zdb)`, names only; `getAll()` gets every group |
| `Groups::loadGroups($id, $managed, $as_group)`, `loadManagedGroups($id, $as_group)` | not static, return groups; `Groups::getMemberGroupIds($zdb, $id, $managed)` returns identifiers |
| `Reminder::send($texts, $hist, $zdb)` | `send($texts, $hist)`; `Reminder` no longer uses the `Replacements` trait, whose setters it ignored |
| `MailingHistory::loadFrom($zdb, $id, $mailing, $new)` | `Members` added after `$mailing`, to load recipients |
| `Mailing::loadFromHistory($rs, $new)` | `Members` added after `$rs` |
| `MailingHistory::canAccess($zdb, $id, $login)` | `AccessControl` added after `$zdb` |
| `Preferences::getMailSignature($mail, $as_text)` | `RouteParser` added after `$mail` |
| `Adherent::setDependencies()` | removed, services come from the constructor |
| `Adherent::getFields()` | no longer public nor static |
| `Adherent::getSponsors($zdb, $ids)` | `Preferences` added after `$zdb` |
| `CsvIn::import()` | `History` parameter removed |
| `PdfMembersCards::getWidth()`, `getHeight()`, `getCols()`, `getRows()` | `Preferences` parameter added |
| `CsvOut::runParametedExport($id)` | `Db` added before `$id` |
| `CsvIn::import($zdb, $preferences, ...)` | `Db` and `Preferences` removed, given to the constructor |
| `Picture::upload($files, $key, $callback, $cropping)` | `Preferences` added after `$key` |
| `Document::store($post, $files)`, `handleFiles($files)` | `Preferences` added last |
| `Documents::getSystemTypes()` | static |
| `PaymentTypes::getAll($schedulable)` | removed, use `getList($schedulable)` on a `PaymentTypes` instance, or the `payment_types()` Twig function in templates |
| `Groups::addMemberToGroups(...)` | not static, on a `Groups` instance |
| `Groups::removeMembersFromGroups($ids)`, `removeMemberFromGroups($id)` | `Db` added first |
| `GalettePlugin::getPublicMenuItems()` | `Preferences` and `Authentication` added |
| `TwoFactorAuth::isRequiredAvailable()`, `clampMode($mode)` | `Preferences` added last |
| `Social::getListForMember($id_adh, $type)` | `Db` added first |
| `ImportModel::load()` | `Db` added |

A mailing keeps its recipients as `Galette\Core\MailingRecipient`, not as
members: `Mailing::$recipients` and `Mailing::$unreachables` hold objects with
`id`, `name`, `fullname` and `email` properties, the email being the parent's
one for a child without address. `Mailing::setRecipients()` still accepts
members, and `MailingQueue::enqueue()` takes recipients. The session no longer
holds a `labels` entry.

Such entities cannot be serialized, as the services they receive hold
closures: do not store them in session. To display a form again after a
failed submission, controllers keep the submitted values with
`keepFormValues()`; the form page builds the entity, then checks the values
returned by `pullFormValues()` again:

```php
// on failure, in the store action
$this->keepFormValues('transaction_' . ($id ?? 'new'), $post);

// in the form page
$kept = $this->pullFormValues('transaction_' . ($id ?? 'new'));
if ($kept !== null) {
    $transaction->check(values: $kept, required: $required, disabled: [], quiet: true);
}
```

The session no longer holds `transaction`, `contribution`,
`scheduled_payment`, `member` and `mailing` entries; a member to duplicate is
kept by its identifier only. The mailing being composed is kept as data with
`keepMailing()`, and `getKeptMailing()` builds it again from
`Mailing::toDraft()` data. `Galette\Entity\Transaction::check()`,
`Galette\Entity\Contribution::check()` and `Galette\Entity\Adherent::check()`
get a `$quiet` parameter, which logs errors of values checked again as
information.

## List filters

List filters are kept in session, so they hold values and no service. They no
longer read globals: `Galette\Core\Pagination` and the classes of
`Galette\Filters` are given `Preferences` when built, read their defaults from
it and only keep these values.

```php
// Before
$filters = new \Galette\Filters\MembersList();
$advanced = new \Galette\Filters\AdvancedMembersList($filters);

// After
$filters = new \Galette\Filters\MembersList($preferences);
$advanced = new \Galette\Filters\AdvancedMembersList($preferences, $filters);
```

A plugin filter extending `Pagination` must not redefine the constructor
just to call `reinit()`: remove it, or call the parent one.

```php
// Before
public function __construct()
{
    $this->reinit();
}

// After, if the constructor does something else
public function __construct(Preferences $preferences)
{
    parent::__construct($preferences);
    //...
}
```

`reinit(): void` keeps its signature, and goes back to the values the filter
was built with. A filter that was not given preferences, or that comes from a
session stored before this change, uses `Pagination::FALLBACK_SHOW` records
per page and logs a warning. To clear a filter, build a new one: it reads the
current preferences.

Repositories build their default filter themselves: `Members`,
`Contributions`, `Transactions`, `ScheduledPayments`, `SavedSearches`,
`History` and `MailingHistory` take `?…List $filters = null`. `Documents`
lists every document, oldest first, when it is not given a filter.

Setting a criteria of `MembersList` or `AdvancedMembersList` only checks its
form. Criteria that come from a user or from storage must go through
`validate()`, which removes the ones referring to something that does not
exist (group, status, contribution or payment type, dynamic field, relative
date that cannot be resolved) and returns their description:

```php
$discarded = $filters->validate($zdb, $preferences, $login);
```

`getDiscarded()` is removed. `AdvancedMembersList::resolveDate()` takes
`Preferences` as second argument, and the `r*_date_begin` and `r*_date_end`
virtual properties are replaced with
``getResolvedDate('birth_date_begin', $preferences)``.

## Dynamic fields

Since Galette 1.3.3, `DynamicField::check()` requires a non blank
`field_name` for every field type, separators included. A plugin creating dynamic fields from code must
give them a name.

`DynamicFieldsHandle` only loads values for a `Galette\Interfaces\DynamicsInterface`.
A class using the `Galette\Features\Dynamics` trait must implement it; the trait
already provides its `getFormName()` and `getID()` methods:

```php
use Galette\Features\Dynamics;
use Galette\Interfaces\DynamicsInterface;

class Auto implements DynamicsInterface
{
    use Dynamics;
}
```

Plugins can give their own objects dynamic fields, by implementing
`Galette\Core\Plugins\DynamicFormsProviderInterface`; see the plugin
development guide. Routes of dynamic fields match the forms the core and
active plugins declare, and only them: their patterns use the
`DynamicFieldsSet::FORMS_PLACEHOLDER` placeholder, which routes loading
replaces with the declared form names once all routes are registered.
`DynamicFieldsSet::getClasses()` and `DynamicField::getFormsNames()` list the
plugin forms as well. `Replacements::setDynamicObject()` replaces the dynamic
fields of a plugin object in mails and PDF.
The `field_form` columns of `galette_field_types` and `galette_dynamic_fields`
hold up to 50 characters instead of 10.

`dynamicsCheck()` refuses uploaded files when it is given them, as
`dynamicsFiles()` does, and `dynamicsFiles()` reports files it cannot store
in the object errors. Objects can hide fields of their form, or require them,
by overriding `isDynamicFieldHidden()` and `isDynamicFieldRequired()`.
`DynamicsInterface` declares them, along with `getDynamicFields()`: the trait
provides all three.

## Uploaded files

Since Galette 1.3.4, files a web server could run are refused on every upload
going through `FileTrait`, whatever the plugin allows.

Galette 1.4 adds a list of allowed extensions, set by the administrator from
the advanced configuration, that documents, mailings attachments and dynamic
fields files follow. A plugin storing files of the same kind can follow it too:

```php
$this->init(
    dest: $this->store_path,
    extensions: \Galette\IO\UploadExtensions::get($preferences),
    maxlength: \Galette\IO\UploadSize::Documents->get($preferences)
);
```

Both read the `Preferences` instance they are given, and fall back to the
defaults without one: they no longer read the `$preferences` global. A class
built before preferences are at hand sets them when files are uploaded, with
`FileTrait::setUploadLimits($maxlength, $extensions)`.

`UploadExtensions::get()` returns an empty array when the administrator
emptied the list, which `FileTrait` reads as any extension. A plugin with a
fixed list of its own, such as pictures, keeps passing it.

A class using the `Galette\Features\Dynamics` trait implements
`getDynamicsLogin()` and `getDynamicsPreferences()`, which return the login
fields are checked against and the preferences uploaded files follow.

## Plugin definition

`_define.php` now returns a `Galette\Core\Plugins\PluginDefinition`
instead of calling `$this->register()`, which is deprecated (a notice is
logged in debug mode). Arguments are the same; CSRF exclusions move from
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
    version: '1.0.0',
    compver: '1.4.0',
    route: 'myplugin',
    date: '2026-01-15',
    acls: ['myplugin_list' => 'member'],
    dbver: 1.0,
    csrf_exclusions: ['/myplugin_notify/']
);
```

Do not forget the `return`: a definition file that neither returns a
definition nor calls `$this->register()` disables the plugin as invalid,
as does a definition file that throws an error. A plugin that must still
run on Galette 1.3 keeps calling `$this->register()`.

See [Registration](@ref plugins_define).

## Permissions

Roles made of permissions replace access levels and group managers
preferences. Plugins ACLs levels (`member`, `groupmanager`, `staff`,
`admin`, `superadmin`) still work, but:

- a route can require a permission instead, `domain:action`, or several
  separated with a pipe;
- a plugin can declare its own permissions, implementing
  `Galette\Core\Plugins\PermissionsProviderInterface`, and check them with
  `AccessControl::can()` in PHP or `can()` in Twig;
- plugin objects implement `Galette\Interfaces\AccessSubjectInterface` so
  that owners and group managers rules apply to them.

Checks such as `$login->isGroupManager()` or `$login->isStaff()` still
exist, but prefer permissions: they follow what administrators set in
roles.

The rights preferences are removed from `Preferences`: reading one of
them now fails on an undefined property. Their values are only read when
upgrading, to set the system roles permissions. Check the permission
instead:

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

Without a subject, `can()` grants a group manager who has the permission
on at least one group; pass the object to check it against its groups.

A class using the `Galette\Features\AccessControlled` trait implements
`getAccessControl()`, returning the `AccessControl` service it receives from
its constructor; the trait no longer reads it from the container.

See [Permissions](@ref plugins_permissions).

## Routes

Routes can be declared with `#[Route]` attributes on the plugin
controllers, under `lib/{Namespace}/Controllers/`, with patterns relative
to the plugin route. `_routes.php` becomes optional; it is still included
when present, with `$app`, `$module`, `$module_id` and `$container`.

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

Authentication is required by default (`requiresAuth: true`); routes still
need their ACL in the plugin definition. See [Routes](@ref plugins_routes).

Core routes are only declared from attributes: the `includes/routes/`
files have been removed.

## Menus, dashboards, actions and news

The static methods of `Galette\Core\Galette` building menus, dashboards,
members actions, news and release notices are removed. Services of the
`Galette\Navigation` namespace replace them: inject the one you need, or
call its Twig function from templates.

| Removed | Service method | Twig function |
|---------|----------------|---------------|
| `Galette::getAllMenus()` | `MainMenu::getAllMenus()` | `main_menus()` |
| `Galette::getMenus($public)` | `MainMenu::getMenus($public)` | |
| `Galette::getPublicMenus()` | `PublicMenu::getMenus()` | `public_menus()` |
| `Galette::getDashboards()` | `Dashboards::getEntries()` | `dashboards()` |
| `Galette::getMyDashboards()` | `Dashboards::getMyEntries()` | `my_dashboards()` |
| `Galette::getListActions($member)` | `MemberActions::getListActions($member)` | `member_list_actions(member)` |
| `Galette::getDetailedActions($member)` | `MemberActions::getDetailedActions($member)` | `member_detailed_actions(member)` |
| `Galette::getBatchActions()` | `MemberActions::getBatchActions()` | `members_batch_actions()` |
| `Galette::getNews()` | `NewsFeed::getEntries()` | |
| `Galette::hasNews()` | `NewsFeed::hasEntries()` | |
| `Galette::getNewRelease()` | `ReleaseNotices::getNewRelease()` | `new_release()` |
| `Galette::getPluginsUpdates()` | `ReleaseNotices::getPluginsUpdates()` | |

In a template, before:

```twig
{% set menus = callstatic('\\Galette\\Core\\Galette', 'getAllMenus') %}
```

After:

```twig
{% set menus = main_menus() %}
```

Menus, entries and actions are now objects, no longer arrays:

- `Menu`: `title`, `icon` and `items`, a list of `MenuEntry`;
- `MenuEntry`: `label`, `route`, `title`, `icon`, `badge`, `children`,
  `extraClass`, `keywords` and `shortcuts`, for menu items, dashboard cards
  and members actions;
- `RouteTarget`: `name`, `args`, `aliases` and `query`;
- `BatchAction`: `name`, `label`, `icon` and `title`.

Templates read their properties as they read the arrays keys
(`entry.label`, `entry.route.name`), except:

- `extra_class` is now `extraClass`;
- an entry grouping children has a null `route`. Check `entry.route` or
  `entry.children`: `is defined` is always true on an object property,
  null or not.

Plugin interfaces do not change: `MenuProviderInterface`,
`DashboardProviderInterface` and `MemberActionProviderInterface` still
return arrays, the core builds the objects from them. Invalid entries now
throw an `\InvalidArgumentException`, where they used to break, or not,
when the template was rendered:

- a menu entry, dashboard card or member action needs a `label`, and a
  `route` with a `name` or `children`;
- a batch action needs a `name`, a `label` and an `icon`;
- route `args` keys must be strings, other ones are ignored.

A plugin menu named after a core one (`myaccount`, `members`,
`contributions`, `management`, `configuration`) adds its items to it;
its `title` and `icon` are only used for a menu of its own.

### Plugins settings in the configuration menu

The configuration menu is now made of titled sections, and a menu search
finds its entries. Settings pages of a plugin belong there rather than in a
menu of its own, which is best kept for what the plugin manages: add them to
the `configuration` key. Entries with a `route` go to the "Plugin settings"
section; an entry with `children` and no `route` becomes a section of its
own. Name the entries after the plugin: an entry labelled just "Settings" or
"Preferences" is renamed after the `title` given with the key, if any.

```php
$menus['configuration'] = [
    'title' => _T("My plugin", "myplugin"),
    'items' => [
        [
            'label' => _T("My plugin", "myplugin"),
            'title' => _T("Preferences", "myplugin"),
            'route' => ['name' => 'myplugin_preferences']
        ],
        [
            'label' => _T("My plugin lists", "myplugin"),
            'children' => [
                ['label' => _T("Colors", "myplugin"), 'route' => ['name' => 'myplugin_colors']]
            ]
        ]
    ]
];
```

The menu search also finds entries by their `keywords`, never displayed, and
their `shortcuts`, entries the menu does not display, such as the tabs of a
page; `query` adds query string parameters to a route:

```php
[
    'label' => _T("My plugin", "myplugin"),
    'route' => ['name' => 'myplugin_preferences'],
    'keywords' => ['SMTP'],
    'shortcuts' => [
        [
            'label' => _T("Mails", "myplugin"),
            'route' => ['name' => 'myplugin_preferences', 'query' => ['tab' => 'mails']]
        ]
    ]
]
```

Methods deprecated since 1.2.2 are no longer called: implement the
interfaces instead.

| No longer called | Interface |
|------------------|-----------|
| `getMenusContents()`, `getPublicMenusItemsList()` | `MenuProviderInterface` |
| `getDashboardsContents()`, `getMyDashboardsContents()` | `DashboardProviderInterface` |
| `getListActionsContents()`, `getDetailedActionsContents()` | `MemberActionProviderInterface` |
| `getNews()` without the interface | `NewsProviderInterface` |

`GalettePlugin` no longer defines `getMenus()`, `getDashboards()`,
`getMyDashboards()`, `getListActions()`, `getDetailedActions()` nor
`getBatchActions()`: do not call their parent implementation.

To work with the plugins implementing an interface, use
`Plugins::getProviders()`; it returns the installed ones only:

```php
foreach ($plugins->getProviders(MenuProviderInterface::class) as $plugin) {
    $menus = $plugin->getMenus();
}
```

## Database scripts

`scripts/upgrade-to-<version>.php` update classes now work for plugins
(they used to overwrite Galette database version). The class is
`<PluginNamespace>\Updates\UpgradeTo<version without dots>`, and its SQL
scripts live in the `scripts/sql/` directory of the plugin.

A plugin can create default data on install by implementing
`Galette\Core\Plugins\InstallInitInterface`.

`Install::updateDbVersion()` and `Install::getSqlScriptsPath()` are new;
`AbstractUpdater::setSqlScripts()` no longer checks the scripts exist: a
missing one makes the update fail when it runs.

See [Database](@ref plugins_database).

## Reference data read once per request

Statuses, titles, contribution and payment types, dynamic field types, fields
configuration, association social networks and dynamic translations are read
once per request by `Galette\Core\RowsCache`. Writes run with `Db::execute()`,
with DBAL, or prepared from `$zdb->sql`, forget the cached rows of their table; `Db::rollback()`
forgets everything, and so does a rollback run on `$zdb->connection`.

A plugin writing to one of these tables with a raw SQL string through
`$zdb->db->query()` forgets them itself:

```php
\Galette\Core\RowsCache::forget(PREFIX_DB . \Galette\Entity\Status::TABLE);
```

Its own small tables can be read the same way, with `RowsCache::get()`,
`RowsCache::all()`, `RowsCache::query()` or `RowsCache::remember()`.

A plugin listing members calls `Members::setListData()` on the list, so that
`Adherent::isSponsor()` and `Adherent::managesGroups()` do not run queries for
each member. `Adherent::getSNames()` returns names of several members at once.

`AbstractController::$print_logo` is no longer injected: it is built the first
time it is read. A plugin controller defining its own constructor must call
the parent one.

## Doctrine DBAL and nested transactions

The database connection is opened by [Doctrine DBAL](https://www.doctrine-project.org/projects/dbal.html),
available from `$zdb->dbal`. Existing queries (`$zdb->select()`, `$zdb->execute()`,
`$zdb->sql`, `$zdb->db`) run unchanged on the very same connection, in the very same
transaction.

Laminas queries are kept so that plugins have time to migrate. They will be deprecated, then
removed in a later major version, which will be announced beforehand: nothing has to be
rewritten for Galette 1.4.

New code should write its queries with DBAL: `$zdb->qb()` returns a query builder, and
`$zdb->dbal` runs plain SQL. Values are always bound as parameters, never concatenated; tables
are not prefixed for you:

```php
$label = $zdb->qb()
    ->select('t.long_label')
    ->from(PREFIX_DB . \Galette\Entity\Title::TABLE, 't')
    ->where('t.short_label = :short')
    ->setParameter('short', $short)
    ->fetchOne();

$zdb->dbal->insert(PREFIX_DB . MYPLUGIN_PREFIX . 'items', ['name' => $name]);
```

`$zdb->rows($query)` runs a DBAL select query and returns a Laminas result set: rows are
`ArrayObject` instances read as `$row->column`, with `current()` and `count()`, so existing code
can switch its queries to DBAL without changing how it reads results.
`Pagination::setLimits()` accepts a DBAL query builder as well as a Laminas select.

Entities extending `AbstractEntity` are read and written with DBAL: nothing to change, unless a
test replaces `Db::execute()` to make one of them fail.

DBAL queries go to the SQL debug log and to the debug bar like the others; a failing one is
logged, bound values hidden. A write with DBAL forgets cached rows of its table (see above) when its
SQL starts with `INSERT INTO`, `UPDATE` or `DELETE FROM`, as the query builder writes it. After any
other form (leading comment, `WITH`, `REPLACE`, ...), call `\Galette\Core\RowsCache::clear()`.

Tests no longer set `PDO::ATTR_STRINGIFY_FETCHES`: integers are read as integers, as they are
in production. A plugin test comparing an id with `assertSame('12', ...)` must compare with an
integer.

DBAL errors are typed (`Doctrine\DBAL\Exception\UniqueConstraintViolationException`,
`ForeignKeyConstraintViolationException`, `TableNotFoundException`), and
`Db::isDuplicateException()`, `Db::isForeignKeyException()` and `Db::isMissingTableException()`
recognize them as well; the first one accepts `null` instead of a Laminas query.

Nested transactions now use savepoints. A `rollback()` inside a nested transaction only
cancels what was done since the matching `beginTransaction()`: the outer transaction goes on,
and its caller decides whether to commit or roll back. Transactions started directly on
`$zdb->connection` follow the same rule. Do not run transactions on `$zdb->dbal` itself: callbacks
registered with `Db::afterCommit()` would not follow them.

## Content Security Policy

Galette sends and enforces a [Content Security Policy](https://developer.mozilla.org/docs/Web/HTTP/Guides/CSP)
with its pages: a script that does not follow the rules below is not run.
Violations show up in the browser console and in Galette logs.

Administrators can turn `pref_csp_enforce` off from the advanced configuration
while a page is broken: framing, plugins (`object-src`) and `base-uri` remain
enforced, the complete policy is then sent as `Content-Security-Policy-Report-Only`.

### Scripts

Every `<script>` tag must carry the nonce of the request. Inline scripts
without it are not run; files served by Galette are, but give them the nonce
as well:

```twig
<script nonce="{{ csp_nonce() }}">
    $('#my_button').on('click', function () { /* ... */ });
</script>
<script nonce="{{ csp_nonce() }}" src="{{ url_for('plugin_res', {'plugin': module_id, 'path': 'myplugin.js'}) }}"></script>
```

Scripts from other sites, such as a payment library, are only run when their
origin is declared in `script-src` (see below), and so are the files these
scripts load in turn.

HTML loaded with jQuery (`$.ajax()`, `.load()`, Fomantic API...) and inserted
in the page runs its scripts only if they carry the nonce of the page: Galette
sends it along with jQuery requests to its own pages, in the
`X-Galette-Csp-Nonce` header, and renders the response with it. Template
fragments only have to carry `nonce="{{ csp_nonce() }}"`. Fragments loaded
with `fetch()` must send that header themselves; a script injected without
the nonce is not run, even once inserted by jQuery.

What cannot be allowed:

- inline event handlers (`onclick="..."`, `onchange="..."`): use
  `addEventListener()` or jQuery `on()` from a script carrying the nonce;
- `javascript:` URLs: use a `<button type="button">` and an event listener;
- `eval()`, `new Function()`, `setTimeout()` with a string.

### External origins

Images can come from any `https:` origin. Anything else outside of Galette
must be declared: frames of a payment provider, APIs called from the
browser, a checkout page a form posts or redirects to... Implement
`Galette\Core\Plugins\ContentSecurityPolicyProviderInterface` on the plugin
class:

```php
use Galette\Core\GalettePlugin;
use Galette\Core\Plugins\ContentSecurityPolicyProviderInterface;

class PluginGaletteMyplugin extends GalettePlugin implements ContentSecurityPolicyProviderInterface
{
    public function getCspSources(): array
    {
        return [
            'frame-src' => ['https://js.stripe.com', 'https://hooks.stripe.com'],
            'connect-src' => ['https://api.stripe.com'],
            'form-action' => ['https://checkout.example.org'],
        ];
    }
}
```

Directives plugins may add to are listed in `Galette\Core\Csp::PLUGIN_DIRECTIVES`:
`connect-src`, `font-src`, `form-action`, `frame-src`, `img-src`,
`media-src`, `script-src`, `style-src` and `worker-src`. Sources are
`https://` or `wss://` origins, with an optional wildcard on the first label
(`https://*.example.org`) and an optional path, or `data:` and `blob:`
(except for `script-src`). Keywords (`'unsafe-inline'`, `'unsafe-eval'`...)
and wildcards alone are refused: invalid sources are logged and ignored.

Declared sources are added on all pages.

An origin only known while handling a request, or needed on one page only,
is added from the controller with `Galette\Core\Csp::addSource()`, before the
page is rendered. Browsers apply `form-action` to the redirections that follow
a form submission too: a form posting to Galette, which redirects to another
site, needs that site in `form-action`.

```php
use DI\Attribute\Inject;
use Galette\Core\Csp;

#[Inject]
protected Csp $csp;

//origin of a redirect URI the plugin already validated
$this->csp->addSource('form-action', 'https://client.example.org');
```

Unlike declared sources, these are not checked: only add origins the plugin
trusts, never one taken as is from the request.

### Checking a plugin

Open the browser console on the plugin pages: each violation is reported
there, and the blocked script or request is the cause of a broken page.
Galette logs them too, as warnings:

```
CSP violation: frame-src blocked https://js.stripe.com/v3/ on https://galette.example.org/plugins/stripe/form
```

## PDF

TCPDF is replaced by [tc-lib-pdf](https://github.com/tecnickcom/tc-lib-pdf).
`Galette\IO\Pdf` now extends `Com\Tecnick\Pdf\Tcpdf`: TCPDF methods are gone,
and there is no compatibility layer. Classes extending `Galette\IO\Pdf` must be
ported to the methods it provides.

Positions are absolute, in millimeters from the top left corner of the page.
tc-lib-pdf has no current position; `Galette\IO\Pdf` keeps one, so documents
can still be written sequentially.

| TCPDF | Galette 1.4 |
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
| `getNumPages()` | `getNumPages()` |
| `Header()`, `Footer()` overrides | `drawPageHeader(int $page, int $total)`, drawn once all pages exist; the footer comes from the models |
| ``Output($name, 'D')``, ``Output($name, 'S')`` | `getContents()`, the controller writes it in the response |
| ``Output($path, 'F')`` | `storeAs(string $path)` |

Mind PHP methods names are case insensitive: a private `addHtmlCell()` in a
plugin class now clashes with tc-lib-pdf's `addHTMLCell()`.

In HTML contents, images must be given as `data:` URIs (see `Pdf::getDataUri()`);
TCPDF `@` prefixed sources are not supported. Tables are not mirrored for
right-to-left languages, `Pdf::getHTMLTable()` builds a table that is.

The `fullcard` plugin is deprecated and has not been ported.

PDF documents and models receive their services from the constructor, see
[Entities built from the container](#entities-built-from-the-container); build
them with `$this->factory->make()`. A class set in `pref_adhesion_form` is built
that way too, with the member given as `adh`, and must extend
`Galette\IO\PdfAdhesionForm`.

## Geographic positions

The maps plugin is now part of Galette: it is disabled, and its members
positions are taken over by the upgrade script.

Positions are stored for any kind of object, given by a type and an
identifier, with `Galette\Maps\Positions`; members positions use the `member`
type, through `Galette\Maps\Coordinates`. A plugin can store the positions of
its own objects, under a type of its own prefixed with its name, such as
`events_event`:

```php
$positions = new \Galette\Maps\Positions($zdb);
$positions->set('events_event', $event->getId(), $latitude, $longitude);
$position = $positions->get('events_event', $event->getId()); //null, or latitude and longitude
```

Nothing removes a position when its object is removed: the plugin calls
``$positions->remove('events_event', $ids)`` when it removes its objects.

## Pictures

Pictures are no longer stored in the database: the file on disk is the only
copy. `Galette\Core\Picture` no longer reads nor writes any table, and a
missing file is no longer restored from the database.

Removed from `Galette\Core\Picture` and its subclasses:

- the `TABLE` and `PK` constants, and the `$tbl_prefix` property, that told
  which table a subclass stored its pictures in;
- the `SQL_ERROR` and `SQL_BLOB_ERROR` error codes;
- the `$transaction` parameter of `delete()`: it only removes the file,
  call ``$picture->delete()``.

`Picture::getStoredIds()` returns the ids of members having a picture on disk.

A plugin that stored its pictures in a table drops it in its update SQL
scripts, and from its install scripts. Its update class writes first the
pictures missing on disk with `AbstractUpdater::restorePictures()`, from
`update()`, which runs before the SQL scripts: if a picture cannot be written,
the update stops and the table is kept.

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

A file is written only if none exists for that id, whatever its extension.
A fourth argument builds the file name from the id, when it is not the id
itself. A missing table is ignored.

`Picture::upload()` applies the pictures size limit of the administrator
(`UploadSize::Images`), replacing the one given to the constructor. A
subclass with a limit of its own overrides `setUploadLimits()` to keep it:

```php
public function setUploadLimits(int $maxlength, ?array $extensions = null): void
{
    parent::setUploadLimits($this->plugin_maxlength ?? $maxlength, $extensions);
}
```

## Currency

Galette has a currency for the whole instance, the `pref_currency` preference.
Nothing breaks, but a plugin displaying amounts should use it instead of its
own setting, or of a currency written in its code: see
[Amounts and currency](@ref plugins_currency).

The currency may not be set: an updated instance has none until an
administrator chooses it. `Currency::getCode()` is then `null`.

Contributions and transactions sent by webhooks have a new `currency` key.
