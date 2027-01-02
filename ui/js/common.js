/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
/* Whether animations are to be avoided, as asked on the device or from the
 * display settings */
var _prefersReducedMotion = function() {
    return document.documentElement.dataset.motion === 'reduce'
        || window.matchMedia('(prefers-reduced-motion: reduce)').matches;
}

/* Fomantic UI components */
var _bindFomanticComponents = function() {
    var
        $sidebar         = $('.ui.sidebar'),
        /* The debug bar has its own widgets: leave them alone */
        $dropdown        = $('.ui.dropdown:not(.navigation, .autosubmit), select').not('.phpdebugbar *'),
        $dropdownNav     = $('.ui.dropdown.navigation'),
        $accordion       = $('.ui.accordion'),
        $checkbox        = $('.ui.checkbox, .ui.radio.checkbox'),
        $tabulation      = $('.ui.tabbed .item[data-tab]'),
        $popup           = $('a[title], button[title], .tooltip').not('.phpdebugbar *, .row-actions, .menu-button, .row-actions-menu *'),
        $iconOnly        = $('.icon-only'),
        $inlinePopup     = $('.inline-tooltip'),
        $infoPopup       = $('i.circular.basic.question.icon.tooltip'),
        $menuPopupRight  = $('.ui.vertical.accordion.menu a[title], .ui.vertical.accordion.menu button[title]'),
        $menuPopupBottom = $('.ui.top.fixed.menu a.item[title], .ui.top.fixed.menu button.item[title]'),
        $menuPopupLeft   = $('.ui.dropdown.right-aligned a[title], .ui.dropdown.right-aligned button[title]')
    ;

    $sidebar.sidebar('attach events', '.toc.item');

    /* Make all dropdowns clickable when js is enabled for UX consistency.
     * Keep them hoverable only when js is disabled.
     */
    $('.simple.dropdown').removeClass('simple');
    /* Fomantic drops the required attribute of the selects it replaces;
     * put it back so the browser still refuses an empty value. */
    var $requiredSelects = $dropdown.filter('select[required]');
    $dropdown.dropdown();
    $requiredSelects.prop('required', true);
    /* A multiple select may cap how many values can be picked. */
    $dropdown.filter('select[multiple][data-maxselections]').each(function() {
        $(this).closest('.ui.dropdown').dropdown(
            'setting',
            'maxSelections',
            Number.parseInt($(this).attr('data-maxselections'), 10)
        );
    });

    /* Required for keyboard accessibility on dropdowns used in navigation.
     */
    $dropdownNav.dropdown({
        // Set default action : simply open the link selected.
        action: function(text, value, element) {
            /* a menu section only opens its entries */
            if (element?.[0]?.href) {
                location.href = element[0].href;
            }
        }
    });

    $accordion.accordion();

    $checkbox.checkbox();

    $tabulation.tab();

    /* Fomantic UI Tooltips */
    /* Hide all popups when a dropdown is shown. */
    $.fn.dropdown.settings.onShow = function() {
        $('body').popup('hide all');
    };
    /* Hide all popups when an accordion is opened. */
    $.fn.accordion.settings.onOpening = function() {
        $('body').popup('hide all');
    };
    /* Default behaviour for tooltips on links with a title attribute,
     * or other tags with the "tooltip" class.
     * The title (or data-html) attribute is appended to body and removed
     * from DOM after being hidden (inline: false).
     */
    $popup
        .popup({
            variation: 'inverted',
            inline: false,
            addTouchEvents: false,
        })
    ;
    $iconOnly.each(function() {
        const $this = $(this);
        $this.popup({
            variation: 'inverted',
            inline: false,
            addTouchEvents: false,
            content: $this.find('.visually-hidden').html(),
            });
        })
    ;
    /* Row actions of the lists: a "⋮" button opens a menu, moved under the
     * body so a scrolling table does not cut it; arrows walk the entries,
     * Escape and Tab close it and give the focus back to the button.
     * Set up on the first click, so rows loaded later work as well.
     * The "menu-button" class gives the same menu to buttons out of the lists. */
    const _rowActions = function($button) {
        const $menu = $button.next('.row-actions-menu').appendTo('body'),
            close = function() {
                $button.popup('hide');
                $button.trigger('focus');
            };
        /* Full labels, naming the row, as tooltips of the entries; shown
         * on focus too, for keyboard users.
         * No tooltip without a mouse, nor on small screens: it would cover
         * the next entry. */
        const $tooltips = window.matchMedia('(hover: hover) and (min-width: 768px)').matches
            ? $menu.find('.item[title]')
            : $();
        $tooltips.popup({
            variation: 'inverted',
            inline: false,
            position: 'left center',
            lastResort: true,
            addTouchEvents: false,
        });
        $tooltips
            .on('focus', function() {
                $(this).popup('show');
            })
            .on('blur', function() {
                $(this).popup('hide');
            })
        ;
        $button.popup({
            popup: $menu,
            on: 'click',
            position: 'bottom right',
            lastResort: $button.data('position') || 'bottom right',
            inline: false,
            /* Fomantic would move it in the cell, and ignore how far the table is scrolled */
            movePopup: false,
            exclusive: true,
            addTouchEvents: true,
            onShow: function() {
                $button.attr('aria-expanded', 'true');
            },
            onVisible: function() {
                /* the current choice, in a menu of choices; there may be several groups of them */
                const $checked = $menu.find('.item[aria-checked="true"]').first();
                ($checked.length ? $checked : $menu.find('.item').first()).trigger('focus');
            },
            onHide: function() {
                $tooltips.popup('hide');
            },
            onHidden: function() {
                $button.attr('aria-expanded', 'false');
            }
        });
        $menu.on('click', '.item', function() {
            /* applied at once: others may be changed next */
            if (this.dataset.displaySetting !== undefined) {
                return;
            }
            $button.popup('hide');
            /* the menu is gone: give the focus back to its button, as Escape does;
               a modal opened by the entry takes it next, and gives it back when closed */
            $button.trigger('focus');
        });
        $menu.on('keydown', function(event) {
            const $items = $menu.find('.item'),
                index = $items.index(document.activeElement);
            if (event.key === 'Escape') {
                event.preventDefault();
                close();
            } else if (event.key === 'Tab') {
                close();
            } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                const step = event.key === 'ArrowDown' ? 1 : -1;
                $items.eq((index + step + $items.length) % $items.length).trigger('focus');
            } else if (event.key === 'Home' || event.key === 'End') {
                event.preventDefault();
                $items.eq(event.key === 'Home' ? 0 : -1).trigger('focus');
            }
        });
    };
    $(document).on('click', '.row-actions, .menu-button', function() {
        const $button = $(this);
        if (!$button.data('rowActions')) {
            $button.data('rowActions', true);
            _rowActions($button);
            $button.popup('show');
        }
    });

    $inlinePopup
        .popup({
            variation: 'inverted',
            inline: true,
            addTouchEvents: false,
        })
    ;
    /* Touch events are allowed on info icons popups.
     */
    $infoPopup
        .popup({
            variation: 'inverted',
            inline: false,
            addTouchEvents: true,
        })
    ;
    /* Position right on the main accordion menu.
     */
    $menuPopupRight
        .popup({
            position: 'right center',
            variation: 'inverted',
            delay: {
                show: 300
            },
            addTouchEvents: false,
        })
    ;
    /* Position bottom on the top fixed menu.
     */
    $menuPopupBottom
        .popup({
            position: 'center bottom',
            variation: 'inverted',
            addTouchEvents: false,
        })
    ;
    /* Position left on the top right language dropdown menu.
     */
    $menuPopupLeft
        .popup({
            position: 'left center',
            variation: 'inverted',
            delay: {
                show: 300
            },
            addTouchEvents: false,
        })
    ;
}

/* A select replaced by a Fomantic dropdown is hidden: the browser refuses
 * to send the form when it is empty, but has nothing to point at. Show it.
 */
var _bindRequiredDropdowns = function() {
    var _pointed = false;
    document.addEventListener('invalid', function(event) {
        var $dropdown = $(event.target).filter('select').closest('.ui.dropdown');
        if (!$dropdown.length) {
            return;
        }
        $dropdown.closest('.field').addClass('error');
        // only the first invalid control of a submission gets the focus
        if (!_pointed) {
            _pointed = true;
            $dropdown.trigger('focus');
            setTimeout(function() { _pointed = false; });
        }
    }, true);
    $(document).on('change', '.ui.dropdown > select', function() {
        if (this.checkValidity()) {
            $(this).closest('.field').removeClass('error');
        }
    });
}

/* Top bar of the public pages: how wide it is depends on the language and on
 * the plugins. When it does not fit, its entries keep their icon only; when it
 * still does not, the menu of small screens replaces it. */
var _fitTopbar = function() {
    const nav = document.querySelector('body:not(.loggedin) #top-navbar > nav');
    if (!nav) {
        return;
    }
    const steps = ['topbar-icons', 'topbar-folded'],
        overflows = function() {
            return Array.from(nav.children).some(item => {
                const box = item.getBoundingClientRect();
                /* a pixel of tolerance, for rounded sizes */
                return box.width > 0 && (box.left < -1 || box.right > document.documentElement.clientWidth + 1);
            });
        },
        fit = function() {
            document.body.classList.remove(...steps);
            steps.forEach(step => {
                if (overflows()) {
                    document.body.classList.add(step);
                }
            });
            const icons = document.body.classList.contains('topbar-icons');
            nav.querySelectorAll('[data-label]').forEach(item => {
                item.toggleAttribute('data-inverted', icons);
                if (icons) {
                    item.dataset.tooltip = item.dataset.label;
                    /* or the name would be read twice, with the tooltip */
                    item.setAttribute('aria-label', item.dataset.label);
                    /* not centered: the first one would be cut by the edge of the page */
                    item.dataset.position = 'bottom left';
                } else {
                    delete item.dataset.tooltip;
                    item.removeAttribute('aria-label');
                }
            });
        };
    fit();
    window.addEventListener('resize', fit);
    /* texts are wider or narrower once the font is there */
    void document.fonts?.ready.then(fit);
}

/* Required for keyboard navigation accessibility.
 */
var _keyboardNavigation = function() {
    // Accordion menus: their titles are buttons, which tell whether their
    // section is expanded; other titles open with Enter
    var _folds = document.querySelectorAll('[data-fold^="fold-"]');
    _folds.forEach(item => {
        if (item.tagName !== 'BUTTON') {
            item.addEventListener('keydown', event => {
                if (event.keyCode == 13) {
                    event.target.click();
                }
            });
            return;
        }
        var _syncExpanded = function() {
            item.setAttribute('aria-expanded', item.classList.contains('active') ? 'true' : 'false');
        };
        _syncExpanded();
        new MutationObserver(_syncExpanded).observe(item, { attributes: true, attributeFilter: ['class'] });
    });
    // Mobile menu trigger. Opening it is the business of the button, which
    // answers to Enter and to Space on its own; what is left to do here is to
    // take the reading position into the panel it just opened.
    var _mobile_menu_trigger = document.querySelector('#top-navbar .toc.item');
    if (_mobile_menu_trigger) {
        _mobile_menu_trigger.addEventListener('click', event => {
            // a click with no pointer behind it was a key press
            if (event.detail === 0) {
                var url = location.href;
                location.href = "#sidebarmenu";
                history.replaceState(null,null,url);
            }
        });
    }
}

/* Menu search: finds the entries of the main menu, and the ones the menu does
 * not display (tabs of the settings page, forms of the dynamic fields...).
 * Entries come from the "menu-search-index" script the side menu renders,
 * already limited to what the user may reach.
 */
var _bindMenuSearch = function() {
    var _index = document.getElementById('menu-search-index');
    var $searches = $('.ui.search.menu-search');
    if (!_index || !$searches.length) {
        return;
    }

    var _source;
    try {
        _source = JSON.parse(_index.textContent);
    } catch {
        return;
    }

    $searches.each(function() {
        var $search = $(this);
        $search.search({
            type: 'category',
            source: _source,
            searchFields: ['title', 'keywords', 'description', 'category'],
            fullTextSearch: 'exact',
            ignoreDiacritics: true,
            selectFirstResult: true,
            preserveHTML: false,
            maxResults: 15,
            error: {
                noResultsHeader: $search.data('no-results-header'),
                noResults: $search.data('no-results')
            }
        });
    });

    var $modal = $('.ui.modal.menu-search-modal');
    $modal.modal({
        onVisible: function() {
            $modal.find('.prompt').trigger('focus');
        }
    });
    $('.menu-search-open').on('click', function() {
        $modal.modal('show');
    });
    /* The search keeps Escape to itself; once its results are hidden, Escape
     * closes the modal. Captured, so it runs before the search hides them. */
    $modal.each(function() {
        this.addEventListener('keydown', function(event) {
            if (event.key === 'Escape' && !$modal.find('.results').hasClass('visible')) {
                $modal.modal('hide');
            }
        }, true);
    });

    /* Give focus to the search field of the menu on screen */
    var _focusMenuSearch = function() {
        var $visible = $('.menu-search .prompt:visible').not('.menu-search-modal *');
        if ($visible.length) {
            $visible.first().trigger('focus').trigger('select');
            return;
        }
        if ($('.menu-search-open:visible').length) {
            $modal.modal('show');
            return;
        }
        /* mobile: the field is in the sidebar menu */
        $('.ui.sidebar').sidebar('show');
        $('#sidebarmenu .menu-search .prompt').trigger('focus');
    };

    document.addEventListener('keydown', function(event) {
        var _target = event.target;
        var _editing = _target.isContentEditable
            || ['INPUT', 'TEXTAREA', 'SELECT'].includes(_target.tagName);
        var _shortcut = (event.ctrlKey || event.metaKey) && !event.altKey && event.key.toLowerCase() === 'k';
        var _slash = event.key === '/' && !_editing && !event.ctrlKey && !event.metaKey && !event.altKey;
        if (_shortcut || _slash) {
            event.preventDefault();
            _focusMenuSearch();
        }
    });
};

var _bind_check = function(boxelt) {
    if (boxelt === undefined) {
        boxelt = 'entries_sel'
    }
    var _is_checked = true;
    $('.checkall').click(function(){
        $('table.listing :checkbox[name="' + boxelt + '[]"]').each(function(){
            this.checked = _is_checked;
        });
        _is_checked = !_is_checked;
        return false;
    });
    $('.checkinvert').click(function(){
        var _haschecked = false;
        $('table.listing :checkbox[name="' + boxelt + '[]"]').each(function(){
            if ($(this).is(':checked')) {
                this.checked = false;
            } else {
                this.checked = true;
                _haschecked = true;
            }
        });
        if (_haschecked) {
            _is_checked = false;
        } else {
            _is_checked = true;
        }
        return false;
    });
};

/* Display tables legends in Fomantic UI modal */
var _bind_legend = function() {
    $('.show_legend').click(function(){
        $('#legende').modal('show');
    });
}

/* Toasts due at page load wait while the first launch assistant opens itself
 * over the page (`data-defer-toasts` on the body): they would cover it. The
 * assistant fires `galette:toasts` once it is closed.
 */
var _whenToastsAllowed = function(callback) {
    /* Without Fomantic, there are neither toasts nor assistant to wait for */
    if (document.body.dataset.deferToasts !== undefined && $.fn.toast) {
        $('#messages').attr('data-deferred', '');
        $(document).one('galette:toasts', callback);
    } else {
        callback();
    }
}

/* Turn the server side flash messages into Fomantic UI toasts.
 * The messages are the only rendering browsers without javascript get, so
 * they live in the markup; here they are replayed as toasts, then dropped.
 */
var _bind_messages = function() {
    var $messages = $('#messages');

    if (!$.fn.toast) {
        /* Fomantic did not load: show the messages where they are rather than
         * leaving the user without any feedback at all.
         */
        $messages.show();
        return;
    }

    $messages.children('.ui.message').each(function() {
        var $message = $(this),
            $content = $message.children('.content').first(),
            $header  = $content.children('.header').first(),
            title    = $header.length ? $header.html().trim() : '',
            options  = {
                position: 'top attached',
                closeIcon: true,
                title: title,
                showIcon: $message.data('toastIcon'),
                class: $message.data('toastClass')
            }
        ;

        $header.remove();
        options.message = $content.html().trim();

        if ($message.data('toastPersistent')) {
            options.displayTime = 0;
        } else {
            options.displayTime = 'auto';
            options.minDisplayTime = 5000;
            options.wordsPerMinute = 80;
            options.showProgress = 'bottom';
        }

        $('body').toast(options);
    });

    $messages.remove();

    /* Enable dismissable messages */
    $('.message .close').on('click', function() {
        $(this).closest('.message').transition('fade');
    });

    /* Apply transitions on inline messages */
    if (!_prefersReducedMotion()) {
        $('.message.with-transition').transition('flash');
    }
}

/* Copy to clipboard buttons (components/copy_button.html.twig).
 * They stay hidden where the clipboard API is not available, that is outside
 * of secure contexts: the value can still be selected and copied by hand.
 */
var _bindCopyButtons = function() {
    if (!navigator.clipboard) {
        return;
    }

    $('.copy-to-clipboard')
        .removeAttr('hidden')
        .on('click', function() {
            var
                $button = $(this),
                $target = $($button.data('copy-target')),
                text    = $target.is('input, textarea') ? $target.val() : $target[0].innerText.trim()
            ;

            navigator.clipboard.writeText(text).then(
                function() {
                    $('body').toast({
                        class: 'success',
                        message: $button.data('copied'),
                        showProgress: 'bottom'
                    });
                },
                function() {
                    $('body').toast({
                        class: 'error',
                        message: $button.data('copy-failed'),
                        displayTime: 0
                    });
                }
            );
        });
}

/* Show or hide the end of a long list: entries with the show-more-entry class.
 * Bound on document: such lists are also loaded in modals.
 */
var _bindShowMore = function() {
    $(document).on('click', '.show-more', function() {
        var
            $button   = $(this),
            $label    = $button.find('span'),
            $list     = $('#' + $button.attr('aria-controls')),
            $entries  = $list.children('.show-more-entry'),
            _expanded = $button.attr('aria-expanded') === 'true',
            _label    = $label.text()
        ;

        $entries.toggleClass('displaynone', _expanded);
        if (_expanded) {
            $list.scrollTop(0);
        } else {
            /* The list may already be as high as it can be: bring the new entries in sight. */
            $list.scrollTop($entries[0].getBoundingClientRect().top - $list[0].getBoundingClientRect().top - $list.height() * .6);
        }
        $list.toggleClass('expanded', !_expanded);

        $label.text($button.data('less'));
        $button.data('less', _label);
        $button.attr('aria-expanded', !_expanded);
        $button.find('i.icon').toggleClass('down up');
        $button.closest('.ui.modal').modal('refresh');
    });
}

/* Text without case nor accents, to search in it. */
var _normalizeText = function(text) {
    return text.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
};

/* Search in mailing recipients, whatever the case, the accents and the order of
 * the words. All recipients are searched, those that are not displayed included.
 * Bound on document: recipients are also loaded in modals.
 */
var _bindRecipientsSearch = function() {
    /* Text is only ever set as text: names come from members. */
    var _highlight = function(element, words) {
        var
            _text   = element.textContent,
            _plain  = '',
            _origin = [],
            _marked = [],
            _parts  = []
        ;

        /* Normalizing may change the length: keep where each character comes from. */
        Array.from(_text).forEach(function(character, index) {
            var _normalized = _normalizeText(character);
            _plain += _normalized;
            for (var i = 0; i < _normalized.length; i++) {
                _origin.push(index);
            }
        });
        words.forEach(function(word) {
            for (var at = _plain.indexOf(word); at !== -1; at = _plain.indexOf(word, at + word.length)) {
                for (var i = at; i < at + word.length; i++) {
                    _marked[_origin[i]] = true;
                }
            }
        });

        Array.from(_text).forEach(function(character, index) {
            var _mark = _marked[index] === true;
            if (!_parts.length || _parts.at(-1).mark !== _mark) {
                _parts.push({mark: _mark, text: ''});
            }
            _parts.at(-1).text += character;
        });
        element.replaceChildren(..._parts.map(function(part) {
            if (!part.mark) {
                return part.text;
            }
            var _element = document.createElement('mark');
            _element.textContent = part.text;
            return _element;
        }));
    };

    $(document).on('input', '.recipients-search', function() {
        var
            $search    = $(this),
            $list      = $('#' + $search.attr('aria-controls')),
            $status    = $('#' + $search.data('status')),
            $more      = $('.show-more[aria-controls="' + $search.attr('aria-controls') + '"]'),
            _words     = _normalizeText($search.val()).split(/\s+/).filter(Boolean),
            _searching = _words.length > 0,
            _expanded  = $more.attr('aria-expanded') === 'true',
            _found     = 0
        ;

        if ($status.data('all') === undefined) {
            $status.data('all', $status.text());
        }

        $list.children().each(function() {
            var
                $entry = $(this),
                _text  = $entry.data('search')
            ;
            if (_text === undefined) {
                _text = _normalizeText($entry.text());
                $entry.data('search', _text);
            }

            var _matches = _words.every(function(word) {
                return _text.includes(word);
            });
            if (_matches) {
                _found++;
                $entry.find('span, small').each(function() {
                    _highlight(this, _words);
                });
            }
            $entry.toggleClass('displaynone', _searching ? !_matches : !_expanded && $entry.hasClass('show-more-entry'));
        });

        $status.text(_searching ? $search.data('found').replace('%found', _found) : $status.data('all'));
        $more.toggleClass('displaynone', _searching);

        /* Results are only framed when they have to be scrolled. */
        $list.removeClass('expanded').scrollTop(0);
        $list.toggleClass('expanded', _searching ? $list[0].scrollHeight > $list[0].clientHeight : _expanded);
        $search.closest('.ui.modal').modal('refresh');
    });
}

/* Hide an invitation to become a parent from the pages it is announced on:
 * it is still to be answered on the family page. The server reads the cookie.
 */
var _bindFamilyInvitations = function() {
    $('.family-invitation-hide').removeClass('displaynone').on('click', function() {
        var $button = $(this);
        Cookies.set($button.data('cookie'), 1, {expires: $button.data('days'), path: '/'});
        $button.closest('.family-invitation').remove();
    });
}

/* Pictures that link to their full size version (a.fullimage) show it in a
 * modal, instead of leaving the page.
 * Bound on document: such links are also loaded in modals.
 */
var _bindFullImages = function() {
    $(document).on('click', 'a.fullimage', function(e) {
        e.preventDefault();
        /* Plugins used to bring their own handler: the picture is shown once. */
        e.stopImmediatePropagation();

        var
            $link  = $(this),
            alt    = $link.find('img').attr('alt') || '',
            /* Built by Fomantic: a dialog, with a close button the keyboard
             * reaches, that is destroyed and removed once hidden. */
            $modal = $.modal({
                class: 'fullimage',
                classContent: 'center aligned',
                closeIcon: true,
                content: $('<img/>', {class: 'ui image', alt: alt})[0].outerHTML
            })
        ;

        $modal.find('img')
            /* A large picture stays inside the window. */
            .css({'width': 'auto', 'height': 'auto', 'max-width': 'calc(100vw - 6rem)', 'max-height': 'calc(100vh - 11rem)'})
            .on('load', function() {
                /* Its size is only known now. */
                $modal.modal('refresh');
            })
            .attr('src', $link.attr('href'));

        $modal
            .attr('aria-label', $link.attr('title') || alt)
            .css('width', 'auto')
            .modal('show');
    });
}

/* Display settings (elements/display_settings.html.twig): attributes of the
 * html element, which style sheets follow, kept in a cookie the server reads to
 * write them in next pages (Galette\Core\DisplaySettings). */
var _bindDisplaySettings = function() {
    const root = document.documentElement,
        names = ['text-size', 'motion', 'links'];
    $(document).on('click', '[data-display-setting]', function() {
        const name = this.dataset.displaySetting,
            attribute = `data-${name}`,
            value = this.dataset.displayValue,
            current = root.getAttribute(attribute) ?? '',
            /* choosing a switch again turns it off */
            chosen = 'displaySwitch' in this.dataset && current === value ? '' : value;
        if (chosen === '') {
            root.removeAttribute(attribute);
        } else {
            root.setAttribute(attribute, chosen);
        }

        const settings = new URLSearchParams();
        names.forEach(key => {
            if (root.hasAttribute(`data-${key}`)) {
                settings.set(key, root.getAttribute(`data-${key}`));
            }
        });
        if (settings.toString() !== '') {
            Cookies.set('galette_display', settings.toString(), {expires: 365, path: '/'});
        } else {
            Cookies.remove('galette_display', {path: '/'});
        }

        /* the same settings may be there several times, in menus and side menu */
        document.querySelectorAll(`[data-display-setting="${name}"]`).forEach(item => {
            const checked = item.dataset.displayValue === chosen;
            if (item.hasAttribute('aria-checked')) {
                item.setAttribute('aria-checked', checked);
            } else {
                item.setAttribute('aria-pressed', checked);
                item.classList.toggle('active', checked);
            }
        });

        $.fx.off = _prefersReducedMotion();
        /* what depends on the width of texts is measured again; Fomantic moves opened menus */
        window.dispatchEvent(new Event('resize'));
    });
}

$(function() {
    /* Style sheets shorten CSS animations; this is for the ones jQuery runs,
     * as when an accordion opens. */
    if (_prefersReducedMotion()) {
        $.fx.off = true;
    }

    /* First, so that a failure further down never costs the user a message. */
    _whenToastsAllowed(_bind_messages);

    _bindFomanticComponents();
    _bindDisplaySettings();

    _fitTopbar();

    /* Add the accessibility semantics and keyboard behaviour for Fomantic
     * dropdowns, including form submission for autosubmit dropdowns.
     */
    _dropdownA11y.install();

    _keyboardNavigation();

    _bindMenuSearch();

    _bindRequiredDropdowns();

    _bindCopyButtons();

    _bindFamilyInvitations();

    _bindShowMore();

    _bindRecipientsSearch();

    _bindFullImages();

    var _back2Top = document.getElementById("back2top");
    if (_back2Top) {
        document.body.addEventListener('scroll', function() {
            if (document.body.scrollTop > 150 || document.documentElement.scrollTop > 150) {
                _back2Top.style.display = "block";
            } else {
                _back2Top.style.display = "none";
            }
        });
        _back2Top.onclick = function(event){
            event.preventDefault();
            document.body.scrollTop = 0;
            document.documentElement.scrollTop = 0;
        }
    }
});
