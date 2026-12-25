// Follows the device theme. Loaded synchronously in <head> to avoid a flash of the wrong theme.
(() => {
  const query = window.matchMedia('(prefers-color-scheme: dark)');
  const apply = () => document.documentElement.setAttribute('data-bs-theme', query.matches ? 'dark' : 'light');
  apply();
  query.addEventListener('change', apply);
})();
