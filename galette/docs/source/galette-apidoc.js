/*!
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/* The reading layout on top of the pages of Doxygen: theme button, menu and
   contents that fold on a narrow screen, and search box in the header. Loaded at
   the end of the page, before Doxygen builds its tree and its search box. */
(function () {
  var root = document.documentElement;
  var content = document.getElementById('doc-content');
  var tools = document.querySelector('.tools');

  function el(tag, className, text) {
    var node = document.createElement(tag);
    if (className) node.className = className;
    if (text) node.textContent = text;
    return node;
  }

  /* Theme. The name of the button says what a click gives. */
  var button = document.getElementById('theme');
  var system = matchMedia('(prefers-color-scheme: dark)');
  function isDark() {
    return root.classList.contains('dark-mode');
  }
  function setDark(dark) {
    root.classList.toggle('dark-mode', dark);
    root.classList.toggle('light-mode', !dark);
    button.title = dark ? 'Light theme' : 'Dark theme';
    button.setAttribute('aria-label', button.title);
    paintResults();
  }
  button.addEventListener('click', function () {
    var dark = !isDark();
    try { localStorage.setItem('doc-theme', dark ? 'dark' : 'light'); } catch (e) {}
    setDark(dark);
  });
  system.addEventListener('change', function () {
    var chosen;
    try { chosen = localStorage.getItem('doc-theme'); } catch (e) {}
    if (!chosen) setDark(system.matches);
  });

  /* The button that froze the tree on a page is gone: forget its choice. */
  try { localStorage.removeItem('navpath'); } catch (e) {}

  /* Current page in the header */
  tools.querySelectorAll('nav a').forEach(function (link) {
    if (link.href === location.href.split('#')[0]) link.setAttribute('aria-current', 'page');
  });

  /* Title: the name of the class, its full name below */
  content.setAttribute('role', 'main');
  content.tabIndex = -1;
  var title = content.querySelector('.headertitle .title');
  if (title) {
    var heading = el('h1', 'title');
    while (title.firstChild) heading.appendChild(title.firstChild);
    title.replaceWith(heading);
    var parts = heading.textContent.trim().match(/^((?:.*\\)?([^\\\s]+)) (Class|Interface|Trait|Enum|Namespace)(?: Template)? Reference/);
    if (parts) {
      var labels = heading.querySelector('.mlabels');
      heading.textContent = parts[2];
      var lead = el('p', 'lead', parts[3] + ' ' + parts[1]);
      if (labels) lead.append(' ', labels);
      heading.after(lead);
    }
  }

  if (!content.querySelector('h1')) {
    content.prepend(el('h1', 'title', document.title.replace(/^.*?: /, '')));
  }

  /* A picture beside the title of the guides; what is deprecated is about to be gone,
     only crumbs are left. */
  var pictures = { development: 'code', plugins: 'plugin', upgrade20: 'upgrade', deprecated: 'crumbs' };
  var page = location.pathname.split('/').pop().replace('.html', '') || 'index';
  function picture(name) {
    var image = el('img', 'picture ' + name);
    image.alt = '';
    image.src = name + '.svg';
    return image;
  }
  if (page in pictures) {
    content.querySelector('.headertitle').append(picture(pictures[page]));
  }

  /* The home page opens on a banner, as the other sites of Galette. */
  if (page === 'index') {
    var hero = el('div', 'hero');
    var pitch = el('div');
    pitch.append(content.querySelector('h1'), content.querySelector('.textblock > p'));
    hero.append(pitch, picture('laptop'));
    document.getElementById('top').append(hero);
    document.body.classList.add('home');
  }

  /* The letters of an index come right below the title. */
  content.querySelectorAll('.contents > h3').forEach(function (letter) {
    letter.setAttribute('role', 'heading');
    letter.setAttribute('aria-level', '2');
  });

  content.querySelectorAll('.dyncontent iframe').forEach(function (graph) {
    graph.title = 'Class diagram';
  });

  /* What scrolls inside the page has to be reachable with a keyboard. */
  function reach() {
    content.querySelectorAll('.fragment').forEach(function (code) {
      if (code.scrollWidth > code.clientWidth) { code.tabIndex = 0; } else { code.removeAttribute('tabindex'); }
    });
  }
  addEventListener('resize', reach);
  addEventListener('load', reach);

  function fold(nav, label, query) {
    var details = el('details');
    var summary = el('summary', '', label);
    var narrow = matchMedia(query);
    nav.setAttribute('aria-label', label);
    details.append(summary);
    nav.append(details);
    function fit() {
      details.open = !narrow.matches;
      if (narrow.matches) { summary.removeAttribute('tabindex'); } else { summary.tabIndex = -1; }
    }
    fit();
    narrow.addEventListener('change', fit);
    /* Beside the text, the list is always open and its title is only a title. */
    summary.addEventListener('click', function (event) {
      if (!narrow.matches) event.preventDefault();
    });
    return details;
  }

  /* Menu. Same widths as in the stylesheet. */
  var side = document.getElementById('side-nav');
  if (side) {
    var menu = el('nav', 'side menu');
    side.before(menu);
    fold(menu, 'Menu', '(max-width: 820px)').append(side);
  }

  /* Doxygen writes a character for a branch, open or closed: say which one to the
     stylesheet, that draws a chevron instead. */
  function arrows(node) {
    var found = node.closest('.arrow') ? [node.closest('.arrow')] : node.querySelectorAll('.arrow');
    found.forEach(function (arrow) {
      var open = arrow.textContent === '\u25BC';
      if (open || arrow.textContent === '\u25BA') arrow.dataset.open = open;
    });
  }
  [side, content].forEach(function (part) {
    if (!part) return;
    arrows(part);
    new MutationObserver(function (changes) {
      changes.forEach(function (change) { arrows(change.target); });
    }).observe(part, { childList: true, subtree: true });
  });

  /* Contents of the page */
  var entries = [];
  var found = content.querySelectorAll('h2.groupheader, h2.memtitle, .textblock > h1, .textblock > h2, .textblock > h3');
  found.forEach(function (node) {
    var copy = node.cloneNode(true);
    copy.querySelectorAll('.permalink, .overload').forEach(function (part) { part.remove(); });
    var text = copy.textContent.trim();
    var permalink = node.querySelector('.permalink a');
    var named = node.querySelector('a[name], a[id]');
    var id = permalink ? permalink.hash.slice(1) : (named ? (named.id || named.name) : node.id);
    if (!text) return;
    if (!id) {
      id = text.toLowerCase().replace(/[^\w]+/g, '-').replace(/^-|-$/g, '');
      while (document.getElementById(id)) id += '-';
      node.id = id;
    }
    entries.push({ heading: node, id: id, text: text, sub: node.matches('.memtitle, .textblock > h2, .textblock > h3') });
  });
  if (entries.length > 1) {
    var toc = el('nav', 'side toc');
    var list = el('ul');
    entries.forEach(function (entry) {
      var item = el('li', entry.sub ? 'sub' : '');
      entry.link = el('a', '', entry.text);
      entry.link.href = '#' + entry.id;
      item.append(entry.link);
      list.append(item);
    });
    content.before(toc);
    var tocDetails = fold(toc, 'On this page', '(max-width: 1180px)');
    tocDetails.append(list);

    var current;
    var spy = function () {
      var next = entries[0];
      entries.forEach(function (entry) {
        if (entry.heading.getBoundingClientRect().top < 140) next = entry;
      });
      if (next === current) return;
      if (current) current.link.removeAttribute('aria-current');
      current = next;
      current.link.setAttribute('aria-current', 'true');
      /* A class may have more members than the screen has lines. */
      var box = tocDetails.getBoundingClientRect();
      var line = current.link.getBoundingClientRect();
      if (line.top < box.top || line.bottom > box.bottom) {
        tocDetails.scrollTop += line.top - box.top - box.height / 2;
      }
    };
    addEventListener('scroll', spy, { passive: true });
    spy();
  }

  /* Search results live in a frame, with the stylesheet of Doxygen alone. */
  var frame = document.getElementById('MSearchResults');
  function paintResults() {
    var page;
    try { page = frame.contentDocument; } catch (e) { return; }
    if (!page || !page.head) return;
    var style = getComputedStyle(root);
    var color = function (name) { return style.getPropertyValue(name).trim(); };
    var sheet = page.getElementById('galette') || page.head.appendChild(page.createElement('style'));
    sheet.id = 'galette';
    sheet.textContent = 'body.SRPage{margin:8px;background:' + color('--bg') + ';color:' + color('--ink') + '}'
      + '.SRPage .SREntry,.SRPage .SRStatus{font:16px/1.5 Arial,sans-serif;padding:3px 6px}'
      + 'a.SRSymbol,a.SRScope{font-family:inherit;color:' + color('--link') + ';overflow-wrap:anywhere}'
      + 'span.SRScope{font-family:inherit;color:' + color('--soft') + '}'
      + 'a:focus{outline:2px solid ' + color('--ink') + ';outline-offset:1px}';
  }
  if (frame) {
    frame.title = 'Search results';
    frame.addEventListener('load', paintResults);
  }
  setDark(isDark());
  button.hidden = false;

  /* Doxygen fills its menu when the page is ready, by a handler registered before
     this one. Only its search box is kept: the tree has the rest. */
  $(function () {
    var box = document.getElementById('MSearchBox');
    if (!box) return;
    var search = el('div', 'search');
    search.setAttribute('role', 'search');
    search.append(box, document.getElementById('MSearchSelectWindow'), document.getElementById('MSearchResultsWindow'));
    button.before(search);
    document.getElementById('main-nav').remove();
    document.getElementById('MSearchField').setAttribute('aria-label', 'Search');
    document.getElementById('MSearchClose').setAttribute('aria-label', 'Close the results');
  });
})();
