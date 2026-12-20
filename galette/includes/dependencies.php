<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

/**
 * Container definitions
 *
 * Returned to Galette\Core\SlimApp, which adds the ones depending on runtime
 * values (application mode, plugins instance, Slim application itself).
 */

use Galette\Access\AccessControl;
use Galette\Access\Permissions;
use Galette\Access\RoleResolver;
use Galette\Access\Roles;
use Galette\Core\AclsFactory;
use Galette\Core\CachedGettextLoader;
use Galette\Core\Db;
use Galette\Core\FeatureFlagManager;
use Galette\Core\FlashMessages;
use Galette\Core\History;
use Galette\Core\I18n;
use Galette\Core\Login;
use Galette\Core\Logo;
use Galette\Core\Plugins;
use Galette\Core\Preferences;
use Galette\Core\PrintLogo;
use Galette\Core\SlimApp;
use Galette\Core\SystemClock;
use Galette\Core\Translator;
use Galette\Defaults\MembersFields;
use Galette\Defaults\MembersFieldsCategories;
use Galette\Defaults\Texts as DefaultTexts;
use Galette\Entity\Adherent;
use Galette\Entity\FieldsConfig;
use Galette\Entity\ListsConfig;
use Galette\Events\ContribListener;
use Galette\Events\MemberListener;
use Galette\Events\WebhookListener;
use Galette\Interfaces\PermissionResolverInterface;
use Galette\Middleware\Csrf;
use Galette\Navigation\ReleaseNotices;
use Galette\Repository\Webhooks;
use Galette\Twig\ViewFactory;
use Galette\Util\Release;
use Galette\Webhooks\DeliveryQueue;
use Galette\Webhooks\Dispatcher;
use Galette\Webhooks\Payload\PayloadBuilder;
use Galette\Webhooks\ShutdownDispatcher;
use Galette\Webhooks\TargetGuard;
use League\Event\EventDispatcher;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RKA\Session;
use Slim\App;
use Slim\Flash\Messages;
use Slim\Routing\RouteCollector;
use Slim\Routing\RouteParser;
use Slim\Views\Twig;

use function DI\autowire;
use function DI\create;
use function DI\factory;
use function DI\get;

return [
    // -------------------------------------------------------------------------
    // Slim
    // -------------------------------------------------------------------------
    //App is registered by DI\Bridge\Slim\Bridge::create()
    RouteCollector::class => factory(fn(App $app) => $app->getRouteCollector()),
    RouteParser::class => factory(fn(App $app) => $app->getRouteCollector()->getRouteParser()),
    Twig::class => factory([ViewFactory::class, 'create']),
    Messages::class => autowire(FlashMessages::class),

    // -------------------------------------------------------------------------
    // Core services
    // -------------------------------------------------------------------------
    Db::class => autowire(),
    Preferences::class => autowire(),
    Logo::class => autowire(),
    PrintLogo::class => autowire()->constructorParameter('logo', get(Logo::class)),
    History::class => autowire(),
    //code depending on "now" takes a clock rather than calling time() itself
    ClockInterface::class => autowire(SystemClock::class),
    //Analog handler is set while booting; a logger without its own handler writes there
    LoggerInterface::class => create(\Analog\Logger::class),

    //plugins classes may need the permissions catalog while plugins are being loaded
    Permissions::class => factory(
        fn(ContainerInterface $c): Permissions => new Permissions(fn(): Plugins => $c->get(Plugins::class))
    ),
    RoleResolver::class => autowire()->constructorParameter('repository', get(Roles::class)),
    //permissions come from roles
    PermissionResolverInterface::class => get(RoleResolver::class),
    AccessControl::class => autowire(),
    //preferences are optional in the constructor: autowiring would leave them
    //out, and flags turned on from the interface or the console would be ignored
    FeatureFlagManager::class => factory(
        fn(Preferences $preferences): FeatureFlagManager => new FeatureFlagManager($preferences)
    ),
    ReleaseNotices::class => autowire()->constructorParameter(
        'release',
        factory(fn(ContainerInterface $c): Closure => fn(): Release => $c->get(Release::class))
    ),
    //optional constructor parameters are not autowired
    Release::class => autowire()->constructorParameter('plugins', get(Plugins::class)),

    //I18n and Login are kept in session
    I18n::class => factory(function (Session $session): I18n {
        $i18n = $session->i18n;
        if (!$i18n || !$i18n->getId() || isset($_GET['ui_pref_lang']) && $_GET['ui_pref_lang']) {
            $i18n = new I18n($_GET['ui_pref_lang'] ?? false);
            $session->i18n = $i18n;
        }
        return $i18n;
    }),
    Login::class => factory(
        //accounts cannot be read until database is up to date
        fn(Session $session, Db $zdb, I18n $i18n, ContainerInterface $c): Login
            => in_array($c->get('galette.mode'), [SlimApp::MODE_INSTALL, SlimApp::MODE_NEED_UPDATE], strict: true)
                || defined('GALETTE_INSTALLER')
                    ? new Login($zdb, $i18n)
                    : Login::fromSession($session, $zdb, $i18n)
    ),

    Translator::class => factory(function (I18n $i18n): Translator {
        $translator = new Translator();

        $domains = ['galette'];
        foreach ($domains as $domain) {
            //load translation file for domain
            $translator->addTranslationFilePattern(
                type: CachedGettextLoader::class,
                baseDir: GALETTE_ROOT . '/lang/',
                pattern: '/%s/LC_MESSAGES/' . $domain . '.mo',
                textDomain: $domain
            );

            //check if a local lang file exists and load it
            $translator->addTranslationFilePattern(
                type: 'phparray',
                baseDir: GALETTE_ROOT . '/lang/',
                pattern: $domain . '_%s_local_lang.php',
                textDomain: $domain
            );
        }

        $translator->setLocale($i18n->getLongID());
        return $translator;
    }),

    // -------------------------------------------------------------------------
    // Events; plugins subscribe their own listeners when loaded
    // -------------------------------------------------------------------------
    EventDispatcher::class => create()
        ->method('subscribeListenersFrom', get(MemberListener::class))
        ->method('subscribeListenersFrom', get(ContribListener::class))
        ->method('subscribeListenersFrom', get(WebhookListener::class)),
    TargetGuard::class => factory(fn(Preferences $preferences): TargetGuard => new TargetGuard(
        allow_local: $preferences->pref_webhooks_allow_local
    )),
    WebhookListener::class => factory(fn(ContainerInterface $c): WebhookListener => new WebhookListener(
        zdb: $c->get(Db::class),
        webhooks: $c->get(Webhooks::class),
        queue: $c->get(DeliveryQueue::class),
        //built on first use only: it loads fields configuration
        payload_builder: fn(): PayloadBuilder => $c->get(PayloadBuilder::class),
        shutdown: $c->get(ShutdownDispatcher::class)
    )),
    ShutdownDispatcher::class => factory(fn(ContainerInterface $c): ShutdownDispatcher => new ShutdownDispatcher(
        preferences: $c->get(Preferences::class),
        dispatcher: fn(): Dispatcher => $c->get(Dispatcher::class)
    )),

    // -------------------------------------------------------------------------
    // ACLs and CSRF
    // -------------------------------------------------------------------------
    'acls' => factory([AclsFactory::class, 'create']),
    'CsrfExclusions' => factory(fn(Plugins $plugins): array => $plugins->getCsrfExclusions()),
    Csrf::class => factory(
        fn(ContainerInterface $c): Csrf => new Csrf([...Csrf::CORE_EXCLUSIONS, ...$c->get('CsrfExclusions')])
    ),

    // -------------------------------------------------------------------------
    // Fields definitions
    // -------------------------------------------------------------------------
    'texts_fields' => factory(fn(): array => DefaultTexts::get()),
    'members_fields' => factory(fn(): array => MembersFields::get()),
    'members_form_fields' => factory(function (ContainerInterface $c): array {
        $fields = $c->get('members_fields');
        foreach ($fields as $k => $field) {
            if (!FieldsConfig::isColumn($field)) {
                unset($fields[$k]);
            }
        }
        return $fields;
    }),
    'members_fields_cats' => factory(fn(): array => MembersFieldsCategories::get()),
    FieldsConfig::class => factory(fn(ContainerInterface $c): FieldsConfig => new FieldsConfig(
        zdb: $c->get(Db::class),
        table: Adherent::TABLE,
        defaults: $c->get('members_fields'),
        cats_defaults: $c->get('members_fields_cats')
    )),
    ListsConfig::class => factory(fn(ContainerInterface $c): ListsConfig => new ListsConfig(
        zdb: $c->get(Db::class),
        table: Adherent::TABLE,
        defaults: $c->get('members_fields'),
        cats_defaults: $c->get('members_fields_cats')
    )),
];
