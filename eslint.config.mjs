/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

import js from '@eslint/js';
import globals from 'globals';
import { defineConfig } from 'eslint/config';

export default defineConfig([
    {
        // concatenated by gulp into plain scripts, next to jQuery and Fomantic
        files: ['ui/js/*.js'],
        extends: [js.configs.recommended],
        languageOptions: {
            sourceType: 'script',
            globals: {
                ...globals.browser,
                ...globals.jquery,
                // loaded by the maps bundle, before maps.js
                L: 'readonly'
            }
        },
        rules: {
            // top-level functions are called from the templates
            'no-unused-vars': ['error', { vars: 'local' }]
        }
    },
    {
        files: ['ui/js/common.js'],
        languageOptions: {
            globals: {
                // dropdown-a11y.js, concatenated before common.js
                _dropdownA11y: 'readonly',
                // js-cookie, in the same bundle
                Cookies: 'readonly'
            }
        }
    },
    {
        // bundled by esbuild
        files: ['ui/js/maps/*.js'],
        extends: [js.configs.recommended],
        languageOptions: {
            sourceType: 'module',
            globals: globals.browser
        }
    },
    {
        files: ['ui/js/maps/leaflet-global.js'],
        languageOptions: {
            sourceType: 'commonjs'
        }
    },
    // Plugins, linted from here by their CI: npx eslint galette/plugins/plugin-xxx
    {
        ignores: [
            'galette/plugins/*/node_modules/',
            'galette/plugins/*/vendor/',
            'galette/plugins/*/tests/',
            // bundled dependencies
            'galette/plugins/*/webroot/js/',
            'galette/plugins/*/webroot/**/*.min.js'
        ]
    },
    {
        // plain scripts, loaded by the plugin templates
        files: ['galette/plugins/*/webroot/**/*.js'],
        extends: [js.configs.recommended],
        languageOptions: {
            sourceType: 'script',
            globals: {
                ...globals.browser,
                ...globals.jquery
            }
        },
        rules: {
            // top-level functions are called from the templates
            'no-unused-vars': ['error', { vars: 'local' }]
        }
    },
    {
        // sources of the plugin bundles
        files: ['galette/plugins/*/js/**/*.js'],
        extends: [js.configs.recommended],
        languageOptions: {
            sourceType: 'module',
            globals: globals.browser
        }
    },
    {
        // build tools; parsed as ES modules, which reads CommonJS too, as the
        // Node globals provide require() and module
        files: ['galette/plugins/*/*.config.js', 'galette/plugins/*/gulpfile.js'],
        extends: [js.configs.recommended],
        languageOptions: {
            sourceType: 'module',
            globals: globals.node
        }
    }
]);
