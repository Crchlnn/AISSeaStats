// Apply the saved theme before first paint (no flash).
(function () {
  try {
    if (!window.PreferenceConsent || !window.PreferenceConsent.allowed()) { return; }
    var savedTheme = localStorage.getItem('aisseastats-theme');
    if (savedTheme === 'light' || savedTheme === 'dark') {
      document.documentElement.setAttribute('data-theme', savedTheme);
    }
  } catch (e) { /* storage unavailable */ }
})();
