(function () {
  var STORAGE_KEY = 'cgTheme';

  function getSavedTheme() {
    try {
      var val = localStorage.getItem(STORAGE_KEY);
      if (val === 'cyber' || val === 'light') return val;
    } catch (e) {}
    return 'light';
  }

  function updateThemeButtons(theme) {
    var isCyber = theme === 'cyber';
    document.querySelectorAll('[data-cg-theme-label]').forEach(function (el) {
      el.textContent = isCyber ? 'Mode Terang Cloud' : 'Cyber-Robotics';
    });
    document.querySelectorAll('[data-cg-theme-icon]').forEach(function (el) {
      el.textContent = isCyber ? '☀️' : '⚡';
    });
    document.querySelectorAll('[data-cg-theme-btn]').forEach(function (btn) {
      btn.setAttribute('aria-pressed', isCyber ? 'true' : 'false');
    });
  }

  function applyTheme(theme) {
    var next = theme === 'cyber' ? 'cyber' : 'light';
    if (next === 'cyber') {
      document.documentElement.setAttribute('data-theme', 'cyber');
    } else {
      document.documentElement.removeAttribute('data-theme');
    }
    try {
      localStorage.setItem(STORAGE_KEY, next);
    } catch (e) {}
    updateThemeButtons(next);
  }

  window.cgApplyTheme = applyTheme;
  window.cgToggleTheme = function () {
    var current = document.documentElement.getAttribute('data-theme') === 'cyber' ? 'cyber' : 'light';
    applyTheme(current === 'cyber' ? 'light' : 'cyber');
  };

  applyTheme(getSavedTheme());
  document.addEventListener('DOMContentLoaded', function () {
    updateThemeButtons(getSavedTheme());
  });
})();
