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

async function post(url, body) {
  let r;
  try {
    r = await fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body || {}) });
  } catch {
    throw new Error('Connexion au jeu perdue.');
  }
  const data = await r.json();
  if (!r.ok) throw new Error(data.error);
  return data;
}

const points = (n) => n.toLocaleString('fr-FR');

// Chrono local recalé à chaque message du serveur.
let clockEnd = null;
const setClock = (remaining) => { clockEnd = remaining === null || remaining === undefined ? null : Date.now() + remaining; };
const secondsLeft = () => (clockEnd === null ? null : Math.max(0, Math.ceil((clockEnd - Date.now()) / 1000)));
