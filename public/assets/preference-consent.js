/* Preference storage consent shared by every human-facing page. */
(function () {
  'use strict';
  var CONSENT_KEY = 'aisseastats-preferences-consent';
  var PREF_KEYS = ['aisseastats-language', 'aisseastats-theme', 'aisseastats-view', 'aisseastats-folded'];

  window.PreferenceConsent = {
    read: function (key, fallback) {
      if (!this.allowed()) { return fallback; }
      try { return localStorage.getItem(key); } catch (e) { return fallback; }
    },
    write: function (key, value) {
      if (!this.allowed()) { return false; }
      try { localStorage.setItem(key, value); return true; } catch (e) { return false; }
    },
    removeOptional: function () {
      try { PREF_KEYS.forEach(function (key) { localStorage.removeItem(key); }); } catch (e) { /* storage unavailable */ }
      document.cookie = 'aisseastats-language=; path=/; max-age=0; SameSite=Lax';
    },
    allowed: function () {
      try { return localStorage.getItem(CONSENT_KEY) === 'allow'; } catch (e) {
        return document.cookie.split('; ').indexOf(CONSENT_KEY + '=allow') !== -1;
      }
    },
    decided: function () {
      try {
        var value = localStorage.getItem(CONSENT_KEY);
        if (value === 'allow' || value === 'deny') { return true; }
      } catch (e) { /* use essential consent cookie below */ }
      return document.cookie.split('; ').some(function (part) { return part.indexOf(CONSENT_KEY + '=') === 0; });
    },
    decide: function (allow, language) {
      var value = allow ? 'allow' : 'deny';
      try {
        localStorage.setItem(CONSENT_KEY, value);
        if (allow && language) { localStorage.setItem('aisseastats-language', language); }
      } catch (e) { /* consent cookie still records the choice */ }
      document.cookie = CONSENT_KEY + '=' + value + '; path=/; max-age=31536000; SameSite=Lax';
      if (!allow) {
        this.removeOptional();
      } else if (language) {
        document.cookie = 'aisseastats-language=' + encodeURIComponent(language) + '; path=/; max-age=31536000; SameSite=Lax';
      }
      return this.decided();
    }
  };

  (function applyWithdrawalShortcut() {
    var url = new URL(location.href);
    var request = url.searchParams.get('browser-storage');
    if (request === null || !/^(false|0|no)$/i.test(request)) { return; }
    window.PreferenceConsent.decide(false);
    if (!window.PreferenceConsent.decided()) { return; }
    url.searchParams.delete('browser-storage');
    history.replaceState(null, '', url.pathname + url.search + url.hash);
  }());

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }
  function readConfig() {
    var el = document.getElementById('cfg') || document.getElementById('language-cfg');
    if (!el) { return null; }
    try { return JSON.parse(el.textContent); } catch (e) { return null; }
  }

  function updateFooterLink() {
    var link = document.getElementById('browser-storage-consent-link');
    if (!link) { return; }
    var cfg = readConfig();
    var i18n = cfg && cfg.i18n ? cfg.i18n : {};
    var language = new URL(location.href).searchParams.get('lang');
    if (window.PreferenceConsent.allowed()) {
      link.textContent = i18n['consent.withdraw'] || 'Withdraw browser storage consent';
      var url = new URL(location.href);
      url.searchParams.set('browser-storage', 'false');
      link.href = url.pathname + url.search + url.hash;
    } else {
      link.textContent = i18n['consent.provide'] || 'Provide browser consent';
      link.href = '#provide-browser-consent';
    }
  }

  function showPrompt(force) {
    if ((!force && window.PreferenceConsent.decided()) || document.getElementById('preference-consent')) { return; }
    var cfg = readConfig();
    var i18n = cfg && cfg.i18n ? cfg.i18n : {};
    var text = i18n['consent.text'] || 'With your permission, we use browser storage to remember your theme, language, and display preferences. You can revoke consent anytime by clicking the link at the bottom of the page.';
    var allow = i18n['consent.allow'] || 'Allow storage';
    var deny = i18n['consent.deny'] || 'Do not allow storage';
    var popup = document.createElement('aside');
    popup.id = 'preference-consent';
    popup.className = 'preference-consent';
    popup.setAttribute('role', 'dialog');
    popup.setAttribute('aria-labelledby', 'preference-consent-title');
    popup.innerHTML = '<h2 id="preference-consent-title">' + esc(i18n['consent.title'] || 'Preference storage') + '</h2><p>' + esc(text) + '</p><div class="preference-consent-actions"><button type="button" id="preference-consent-allow" class="btn">' + esc(allow) + '</button><button type="button" id="preference-consent-deny" class="btn secondary">' + esc(deny) + '</button></div>';
    document.body.appendChild(popup);

    document.getElementById('preference-consent-allow').addEventListener('click', function () {
      window.PreferenceConsent.decide(true, cfg && cfg.languagePreference ? cfg.languagePreference : 'auto');
      popup.remove();
      updateFooterLink();
    });
    document.getElementById('preference-consent-deny').addEventListener('click', function () {
      window.PreferenceConsent.decide(false);
      popup.remove();
      updateFooterLink();
    });
  }
  updateFooterLink();
  var footerLink = document.getElementById('browser-storage-consent-link');
  if (footerLink) {
    footerLink.addEventListener('click', function (event) {
      if (window.PreferenceConsent.allowed()) { return; }
      event.preventDefault();
      showPrompt(true);
    });
  }
  function firstInteraction() {
    document.removeEventListener('pointerdown', firstInteraction, true);
    document.removeEventListener('keydown', firstInteraction, true);
    document.removeEventListener('touchstart', firstInteraction, true);
    showPrompt();
  }
  var grantRequested = new URL(location.href).searchParams.get('browser-consent') === 'true';
  if (grantRequested) {
    showPrompt(true);
    var grantUrl = new URL(location.href);
    grantUrl.searchParams.delete('browser-consent');
    history.replaceState(null, '', grantUrl.pathname + grantUrl.search + grantUrl.hash);
  } else if (!window.PreferenceConsent.decided()) {
    document.addEventListener('pointerdown', firstInteraction, true);
    document.addEventListener('keydown', firstInteraction, true);
    document.addEventListener('touchstart', firstInteraction, { capture: true, passive: true });
  }
}());
