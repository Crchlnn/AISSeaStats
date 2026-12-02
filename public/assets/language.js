/* Shared language picker: main, setup and admin pages. */
(function () {
  'use strict';

  var LANGUAGE_KEY = 'aisseastats-language';
  var FLAGS = {
    'ca-ES': '', 'en-GB': '🇬🇧', 'en-US': '🇺🇸', 'es-ES': '🇪🇸',
    'fr-FR': '🇫🇷', 'nl-NL': '🇳🇱', 'pt-BR': '🇧🇷'
  };

  function readConfig() {
    var el = document.getElementById('cfg') || document.getElementById('language-cfg');
    if (!el) { return null; }
    try { return JSON.parse(el.textContent); } catch (e) { return null; }
  }
  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }
  function flagHtml(code) {
    if (code === 'ca-ES') { return '<span class="catalonia-flag" aria-label="Catalunya"></span>'; }
    return esc(FLAGS[code] || '🏳️');
  }
  function preferredLanguage(cfg) {
    if (!window.PreferenceConsent || !window.PreferenceConsent.allowed()) {
      return cfg.languagePreference || 'auto';
    }
    try {
      var saved = localStorage.getItem(LANGUAGE_KEY);
      if (saved === 'auto' || cfg.languages[saved]) { return saved; }
    } catch (e) { /* storage unavailable */ }
    return cfg.languagePreference || 'auto';
  }

  var cfg = readConfig();
  var toggle = document.getElementById('language-toggle');
  var menu = document.getElementById('language-menu');
  var flag = document.getElementById('language-flag');
  if (!cfg || !toggle || !menu || !flag) { return; }

  var preference = preferredLanguage(cfg);

  var url = new URL(location.href);
  if (!url.searchParams.has('lang')) {
    if (preference !== 'auto' && cfg.lang !== preference) {
      url.searchParams.set('lang', preference);
      location.replace(url.toString());
      return;
    }
    if (preference === 'auto' && cfg.languagePreference !== 'auto') {
      url.searchParams.set('lang', 'auto');
      location.replace(url.toString());
      return;
    }
  }

  flag.innerHTML = flagHtml(cfg.lang);
  toggle.setAttribute('aria-label', (cfg.i18n && cfg.i18n['setup.lang']) || 'Language');

  var names = Object.keys(cfg.languages);
  var collator = new Intl.Collator(cfg.locale || cfg.lang || undefined, { sensitivity: 'base' });
  names.sort(function (a, b) { return collator.compare(cfg.languages[a], cfg.languages[b]) || a.localeCompare(b); });

  var items = '<button type="button" class="language-option" role="menuitem" data-lang="auto" aria-current="' + (preference === 'auto' ? 'true' : 'false') + '"><span class="language-flag">🇺🇳</span><span class="language-name">' + esc((cfg.i18n && cfg.i18n['setup.lang_auto']) || 'Automatic') + '</span></button>';
  names.forEach(function (code) {
    items += '<button type="button" class="language-option" role="menuitem" data-lang="' + esc(code) + '" aria-current="' + (preference === code ? 'true' : 'false') + '"><span class="language-flag">' + flagHtml(code) + '</span><span class="language-name">' + esc(cfg.languages[code]) + '</span></button>';
  });
  menu.innerHTML = items;

  function closeMenu() {
    menu.hidden = true;
    toggle.setAttribute('aria-expanded', 'false');
  }
  toggle.addEventListener('click', function () {
    var open = menu.hidden;
    menu.hidden = !open;
    toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
  });
  menu.addEventListener('click', function (e) {
    var option = e.target.closest('[data-lang]');
    if (!option) { return; }
    var lang = option.getAttribute('data-lang');
    if (window.PreferenceConsent && window.PreferenceConsent.allowed()) {
      try { localStorage.setItem(LANGUAGE_KEY, lang); } catch (e2) { /* storage unavailable */ }
      document.cookie = 'aisseastats-language=' + encodeURIComponent(lang) + '; path=/; max-age=31536000; SameSite=Lax';
    }
    var target = new URL(location.href);
    target.searchParams.set('lang', lang);
    location.href = target.toString();
  });
  document.addEventListener('click', function (e) {
    if (!e.target.closest('.language-picker')) { closeMenu(); }
  });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') { closeMenu(); }
  });
}());
