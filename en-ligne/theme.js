// Mode clair ou sombre des pages pour téléphone. Chargé dans <head> pour éviter un flash blanc.
// Sans choix du joueur, on suit le réglage du téléphone.
(() => {
  const system = matchMedia('(prefers-color-scheme: dark)');
  const isDark = () => {
    const saved = localStorage.getItem('qc-theme');
    return saved ? saved === 'dark' : system.matches;
  };
  const apply = () => {
    const dark = isDark();
    document.documentElement.dataset.theme = dark ? 'dark' : 'light';
    document.querySelector('meta[name=theme-color]').content = dark ? '#121212' : '#ffffff';
    const b = document.getElementById('theme');
    if (!b) return;
    b.textContent = dark ? '\u2600\uFE0E' : '\u263E\uFE0E';
    b.title = dark ? 'Passer en mode clair' : 'Passer en mode sombre';
    b.setAttribute('aria-label', b.title);
  };
  apply();
  system.addEventListener('change', apply);
  document.addEventListener('DOMContentLoaded', () => {
    apply();
    document.getElementById('theme').addEventListener('click', () => {
      localStorage.setItem('qc-theme', isDark() ? 'light' : 'dark');
      apply();
    });
  });
})();
