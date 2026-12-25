/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * Password strength gauge, under a password field
 *
 * The server checks the password: it scores how hard it is to guess, and tells
 * what makes it weak. The bar has one part for each level. Password fields also get a button that shows what is being typed.
 *
 * @param {Object}          options           Options
 * @param {string}          options.input     Selector of the password field
 * @param {string|jQuery}   options.container Element the gauge is added to
 * @param {string}          options.url       URL that checks the password
 * @param {function}        options.data      Returns the data to send along with the password
 * @param {Object}          options.labels    Translated texts: accepted and show
 * @param {string}          [options.confirm] Selector of the confirmation field, shown along with the password
 * @param {function}        [options.error]   Called when the password cannot be checked
 */
var galettePasswordStrength = function(options) {
    var _input = $(options.input);
    var _container = $(options.container);
    var _wrapper = _input.closest('.ui.input').length ? _input.closest('.ui.input') : _input;
    var _block = $(
        '<div class="password-strength" hidden>'
        + '<div class="password-strength-bar" aria-hidden="true"><span></span><span></span><span></span><span></span></div>'
        + '<output class="password-strength-text" aria-live="polite"></output>'
        + '</div>'
    );
    _container.append(_block);

    var _timer = null;
    var _sequence = 0;

    //the test field of the settings is already readable
    if (_input.attr('type') === 'password' && options.labels.show) {
        if (!_wrapper.is('.ui.input')) {
            _wrapper = _input.wrap('<div class="ui input"></div>').parent();
        }
        var _fields = _input.add(options.confirm ? $(options.confirm) : null);
        var _toggle = $('<button type="button" class="password-toggle" aria-pressed="false"></button>')
            .attr('aria-label', options.labels.show)
            .append('<i class="eye icon" aria-hidden="true"></i>');
        var _show = function(shown) {
            _fields.attr('type', shown ? 'text' : 'password');
            _toggle.attr('aria-pressed', shown ? 'true' : 'false');
            _toggle.find('i').toggleClass('slash', shown);
        };
        _toggle.on('click', function() {
            _show(_toggle.attr('aria-pressed') !== 'true');
            _input.trigger('focus');
        });
        _wrapper.addClass('password-toggle-input').append(_toggle);

        //browsers remember what text fields are sent
        _input.closest('form').on('submit', function() {
            _show(false);
        });
    }

    var _render = function(res) {
        var _bar = _block.find('.password-strength-bar');
        var _txt = _block.find('.password-strength-text');

        //a valid password is "good" once it reaches the required level, and is at least a strong one
        var _status = 'bad';
        if (res.valid && res.score >= Math.max(res.required, 3)) {
            _status = 'good';
        } else if (res.valid || res.score >= 2) {
            _status = 'fair';
        }

        _bar.attr('class', 'password-strength-bar ' + _status);
        _bar.find('span').each(function(index) {
            $(this).toggleClass('filled', index < res.score);
        });

        var _level = $('<strong class="password-strength-level"></strong>').addClass(_status).text(res.level);
        if (res.valid) {
            _level.prepend($('<i class="ui check icon" aria-hidden="true"></i>'));
        }
        var _summary = res.valid ? [options.labels.accepted].concat(res.summary) : res.summary;
        _txt.empty().append(
            $('<span></span>').append(_level, document.createTextNode(' · ' + res.guess_time)),
            $('<span class="password-strength-advice"></span>').text(_summary.join(' '))
        );
        _block.toggleClass('accepted', res.valid);

        _block.prop('hidden', false);

        //on inline fields, align with the input rather than with the label
        _block.css('padding-left', '');
        if (_container.hasClass('inline')) {
            _block.css('padding-left', Math.max(0, _wrapper.offset().left - _container.offset().left));
            _block.find('.password-strength-bar').css('max-width', _wrapper.outerWidth());
        }
    };

    var _check = function() {
        var _current = ++_sequence;
        if (_input.val() === '') {
            _block.prop('hidden', true);
            return;
        }

        $.ajax({
            url: options.url,
            type: 'POST',
            data: $.extend({value: _input.val()}, options.data()),
            success: function(res) {
                //ignore responses to outdated values
                if (_current === _sequence) {
                    _render(res);
                }
            },
            error: options.error
        });
    };

    _input.on('input', function() {
        clearTimeout(_timer);
        _timer = setTimeout(_check, 300);
    });

    //no need to check a password that is being submitted
    _input.closest('form').on('submit', function() {
        clearTimeout(_timer);
    });
};
