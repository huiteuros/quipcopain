// Crée un élément. Le texte passe toujours par des nœuds texte, jamais par innerHTML.
function h(tag, props, ...children) {
  const el = document.createElement(tag);
  for (const [k, v] of Object.entries(props || {})) {
    if (k.startsWith('on')) el.addEventListener(k.slice(2), v);
    else if (k in el && k !== 'list') el[k] = v;
    else el.setAttribute(k, v);
  }
  el.append(...children.flat().filter((c) => c !== null && c !== undefined && c !== false));
  return el;
}

async function api(action, body) {
  let data;
  try {
    const r = await fetch('api.php?a=' + action, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body || {}) });
    data = await r.json();
  } catch {
    throw new Error('Connexion au jeu perdue.');
  }
  if (data.error) throw new Error(data.error);
  return data;
}

const points = (n) => n.toLocaleString('fr-FR');
const gain = (n) => (n < 0 ? '−' : '+') + points(Math.abs(n));
// « que » et « de » devant un pseudo : qu'Eva, d'Eva, de Zoé.
const elide = (word, name) => (/^[aeiouàâäéèêëîïôöùûü]/i.test(name) ? word.slice(0, -1) + '\'' : word + ' ') + name;
const formatNames = { duel: 'Duel', trio: 'Trio', finale: 'Tout le monde' };
const inFull = (n) => ['zéro', 'un', 'deux', 'trois'][n] ?? n;
const questGoal = (q) => ({
  vote: () => 'obtenir le vote ' + elide('de', q.target),
  boude: () => 'ne recevoir aucun vote',
  rebelle: () => 'faire gagner le vote blanc',
  minimaliste: () => 'gagner avec une réponse d\'un seul mot',
}[q.type]());
const questLine = (q) => `Quête réussie : ${q.name} devait ${questGoal(q)} (${gain(q.points)})`;
const roomFromUrl = () => (new URLSearchParams(location.search).get('r') || '').toUpperCase().slice(0, 4);
const pageUrl = (page, room) => new URL((page || './') + (room ? '?r=' + room : ''), location.href).href;

// Chrono local, recalé seulement si l'écart se voit.
let clockEnd = null;
function setClock(remaining) {
  if (remaining === null || remaining === undefined) { clockEnd = null; return; }
  const end = Date.now() + remaining;
  if (clockEnd === null || Math.abs(end - clockEnd) > 400) clockEnd = end;
}
const secondsLeft = () => (clockEnd === null ? null : Math.max(0, Math.ceil((clockEnd - Date.now()) / 1000)));

// Interroge le serveur en boucle. fn renvoie false pour arrêter. La fonction rendue force un appel immédiat.
function loop(fn, delay) {
  let timer = null, running = false, again = false, stopped = false;
  async function run() {
    clearTimeout(timer);
    if (stopped) return;
    if (running) { again = true; return; }
    running = true;
    const go = await fn();
    running = false;
    if (go === false) { stopped = true; return; }
    if (again) { again = false; return run(); }
    timer = setTimeout(run, delay);
  }
  document.addEventListener('visibilitychange', () => { if (!document.hidden) run(); });
  run();
  return run;
}
