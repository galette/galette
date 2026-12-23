/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * Password strength gauge, under a password field
 *
 * The server checks the password, and tells which rules are met. The bar has one
 * part for each strength rule; themes draw it their own way.
 *
 * @param {Object}          options           Options
 * @param {string}          options.input     Selector of the password field
 * @param {string|jQuery}   options.container Element the gauge is added to
 * @param {string}          options.url       URL that checks the password
 * @param {function}        options.data      Returns the data to send along with the password
 * @param {Object}          options.labels    Translated texts: valid, invalid and group
 * @param {function}        [options.error]   Called when the password cannot be checked
 */
var galettePasswordStrength = function(options) {
    var _input = $(options.input);
    var _container = $(options.container);
    var _wrapper = _input.closest('.ui.input').length ? _input.closest('.ui.input') : _input;
    var _block = $(
        '<div class="password-strength" hidden>'
        + '<div class="password-strength-summary">'
        + '<div class="password-strength-bar" aria-hidden="true"><span></span><span></span><span></span><span></span></div>'
        + '<output class="password-strength-text" aria-live="polite"></output>'
        + '</div>'
        + '<ul class="password-strength-rules"></ul>'
        + '</div>'
    );
    _container.append(_block);

    var _timer = null;
    var _sequence = 0;

    var _rule = function(label, state) {
        var _icons = {
            met: 'check circle green',
            missing: 'times circle red',
            optional: 'circle outline grey'
        };
        var _li = $('<li></li>').addClass(state);
        _li.append($('<i class="ui icon" aria-hidden="true"></i>').addClass(_icons[state]));
        _li.append($('<span></span>').text(label));
        return _li;
    };

    var _render = function(res) {
        var _bar = _block.find('.password-strength-bar');
        var _txt = _block.find('.password-strength-text');
        var _rules = _block.find('.password-strength-rules');

        //a valid password is "good" once it reaches the required level, and at least 3 rules
        var _status = 'bad';
        if (res.valid) {
            _status = res.score >= Math.max(res.required, 3) ? 'good' : 'fair';
        }

        _bar.attr('class', 'password-strength-bar ' + _status);
        _bar.toggleClass('complete', res.score === _bar.children().length);
        _bar.find('span').each(function(index) {
            $(this).toggleClass('filled', index < res.score);
            $(this).toggleClass('threshold', index + 1 === res.required);
        });

        _txt.empty();
        //a refused password may meet every rule but length: do not call it strong
        if (res.valid) {
            _txt.append($('<strong class="password-strength-level"></strong>').addClass(_status).text(res.level));
        }
        var _message = $('<span></span>');
        if (res.valid) {
            _message.append($('<i class="ui check circle green icon" aria-hidden="true"></i>'));
            _message.append(document.createTextNode(options.labels.valid));
        } else {
            _message.append($('<i class="ui times circle red icon" aria-hidden="true"></i>'));
            _message.append(document.createTextNode(options.labels.invalid));
        }
        _txt.append(_message);

        _rules.empty();
        for (var i = 0; i < res.others.length; i++) {
            _rules.append(_rule(res.others[i], 'missing'));
        }
        if (res.rules.length) {
            _rules.append(_rule(res.rules.length.label, res.rules.length.met ? 'met' : 'missing'));
        }

        var _strength = res.rules.strength;
        if (_strength.length) {
            var _enough = res.score >= res.required;
            var _list = $('<ul></ul>');
            for (var j = 0; j < _strength.length; j++) {
                var _state = _strength[j].met ? 'met' : (_enough ? 'optional' : 'missing');
                _list.append(_rule(_strength[j].label, _state));
            }

            if (res.required > 0) {
                var _head = $('<li class="password-strength-group"></li>');
                _head.append($('<span></span>').text(
                    options.labels.group.replace('%1$s', res.required)
                ));
                _head.append(_list);
                _rules.append(_head);
            } else {
                _rules.append(_list.children());
            }
        }

        _block.prop('hidden', false);

        //on inline fields, align with the input rather than with the label
        _block.css('padding-left', '');
        if (_container.hasClass('inline')) {
            _block.css('padding-left', Math.max(0, _wrapper.offset().left - _container.offset().left));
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
