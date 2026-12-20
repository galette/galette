<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

/**
 * Feature Flags Registry with Dependencies Support
 *
 * This file contains the official registry of all feature flags in Galette.
 *
 * IMPORTANT:
 * - Adding a flag to this registry is MANDATORY when developing a new feature
 * - Flags should be removed from this registry only when the feature is considered stable
 * - Every registered flag can be turned on by the super administrator, from
 *   the advanced configuration page or the console; GALETTE_FEATURE_FLAGS in
 *   behavior.inc.php takes precedence
 *
 * Format (simple flag without dependencies):
 *   'flag_name' => 'Description of the feature'
 *
 * Format (flag with dependencies):
 *   'flag_name' => [
 *       'description' => 'Description of the feature',
 *       'requires' => ['dependency1', 'dependency2'], // Optional
 *   ]
 *
 * Existing statuses (informal):
 * - Planning: The feature is planned but not yet implemented.
 * - In Development: The feature is currently being developed (not available).
 * - Experimental: The feature is implemented but not yet stable; it may have bugs or incomplete functionality (can be enabled).
 * - Testing: The feature is implemented and considered stable for testing purposes; it may still have some issues (can be enabled).
 * - Stable: The feature is fully implemented and considered stable for production use (cannot be disabled).
 */

/** @var array<string, string|array{description: string, requires?: array<string>}> $feature_flags_registry */
$feature_flags_registry = [
    /**
     * REST API
     *
     * Read access to members over HTTP, under /api/v1, authenticated with
     * personal access tokens (galette:api:token:* console commands).
     * Without this flag every /api/ URL answers 404. With it, the API still
     * has to be enabled in the settings (pref_api_enabled).
     *
     * Status: Testing
     * Added: 2026-12-17
     * Target: 1.4.0
     */
    'api' => 'REST API',

    /**
     * Access to the REST API for third party applications
     *
     * OAuth 2 authorization code grant: members sign in on Galette and agree,
     * the application gets tokens of its own (Galette\OAuth).
     * Without this flag its pages and endpoints answer 404.
     *
     * Status: Testing
     * Added: 2026-12-18
     * Target: 1.4.0
     */
    'api-oauth2' => [
        'description' => 'Access to the REST API for third party applications, with OAuth 2',
        'requires' => ['api'],
    ],

    /**
     * Sign in on other sites with a Galette account
     *
     * OpenID Connect provider (Galette\OAuth\OpenIdProvider), on the same OAuth 2
     * server as "api-oauth2"; it does not open the REST API.
     * Without this flag its endpoints answer 404; with it, signing in still has
     * to be enabled in the settings (pref_openid_enabled).
     *
     * Status: Testing
     * Added: 2026-12-18
     * Target: 1.4.0
     */
    'openid-connect' => 'Sign in on other sites with a Galette account, with OpenID Connect',

    /**
     * Mandatory two-factor authentication policies
     *
     * The second factor itself ships since 1.3.0, disabled by default; it is
     * no longer experimental since 1.3.4. Making it compulsory -- for administrators and staff, or
     * for everyone.
     * The galette:twofactor:reset console command is the way back.
     * Without this flag both policies read as "optional", so a member already
     * enrolled keeps being asked for their code.
     *
     * Status: Testing
     * Added: 2026-09-06
     * Target: 1.4.0
     */
    'two-factor-required' => 'Mandatory two-factor authentication policies',

    /**
     * Add new feature flags below following this format:
     *
     * Simple flag without dependencies:
     * 'flag-name' => 'Short description of the feature',
     *
     * Flag with dependencies:
     * 'flag-name' => [
     *     'description' => 'Short description',
     *     'requires' => ['dependency-flag-1', 'dependency-flag-2'],
     * ],
     */
];

return $feature_flags_registry;
