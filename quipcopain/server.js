// Quipcopain : serveur de jeu, sans dépendance (Node 18+).
const http = require('http');
const fs = require('fs');
const os = require('os');
const path = require('path');
const crypto = require('crypto');
const defaults = require('./defaults');

const PORT = Number(process.env.PORT) || 3000;
const BIND = process.env.BIND || '0.0.0.0';
const CONFIG_FILE = process.env.CONFIG_FILE || path.join(__dirname, 'config.json');
const MIN_PLAYERS = 3;
const MAX_PLAYERS = 8; // au-delà, on rejoint comme spectateur votant
const MAX_ANSWER = 120;
const GONE_AFTER = 10000; // délai avant de ne plus attendre un téléphone déconnecté

// ---------- Réglages ----------

const clone = (x) => JSON.parse(JSON.stringify(x));

function cleanConfig(c) {
  const int = (v, min, max, label) => {
    const n = Number(v);
    if (v === '' || v === null || !Number.isInteger(n) || n < min || n > max) {
      throw new Error(`${label} : entrez un nombre entier entre ${min} et ${max}.`);
    }
    return n;
  };
  const text = (v, max) => String(v ?? '').trim().slice(0, max);
  const list = (v) => [...new Set((Array.isArray(v) ? v : []).map((q) => text(q, 200)).filter(Boolean))].slice(0, 2000);

  if (!c || !Array.isArray(c.rounds) || !c.rounds.length) throw new Error('Il faut au moins une manche.');
  if (c.rounds.length > 10) throw new Error('10 manches au maximum.');
  const out = {
    introTime: int(c.introTime, 0, 600, 'Annonce de manche'),
    revealTime: int(c.revealTime, 0, 600, 'Résultat du vote'),
    scoreTime: int(c.scoreTime, 0, 600, 'Classement'),
    questions: list(c.questions),
    rounds: c.rounds.map((r, i) => ({
      type: r.type === 'finale' ? 'finale' : 'duel',
      name: text(r.name, 40) || `Manche ${i + 1}`,
      announcement: text(r.announcement, 200),
      points: int(r.points, 0, 100000, `Manche ${i + 1}, points`),
      bonus: int(r.bonus, 0, 100000, `Manche ${i + 1}, bonus`),
      answerTime: int(r.answerTime, 0, 1800, `Manche ${i + 1}, temps de réponse`),
      voteTime: int(r.voteTime, 0, 1800, `Manche ${i + 1}, temps de vote`),
      questions: list(r.questions),
    })),
  };
  if (!out.questions.length && out.rounds.some((r) => !r.questions.length)) {
    throw new Error('Ajoutez des questions à la liste commune, ou à chaque manche.');
  }
  return out;
}

let config;
try {
  config = cleanConfig(JSON.parse(fs.readFileSync(CONFIG_FILE, 'utf8')));
} catch (e) {
  if (e.code !== 'ENOENT') console.error(`config.json ignoré : ${e.message}`);
  config = cleanConfig(clone(defaults));
}

// ---------- État ----------

const players = new Map(); // token -> joueur
const hosts = new Set();
const usedQuestions = new Set();
let nextId = 1;
let timer = null;
let G = lobby();

function lobby() {
  return { phase: 'lobby', step: 0, endsAt: null, cfg: null, ri: 0, duels: [], di: 0 };
}

const byId = (id) => [...players.values()].find((p) => p.id === id);
const nameOf = (id) => byId(id)?.name ?? 'Parti';
const contenders = () => [...players.values()].filter((p) => p.playing);
const active = (p) => p.streams.size > 0 || Date.now() - p.goneAt < GONE_AFTER;
const round = () => G.cfg.rounds[G.ri];
const duel = () => G.duels[G.di];

function shuffle(a) {
  const r = [...a];
  for (let i = r.length - 1; i > 0; i--) {
    const j = crypto.randomInt(i + 1);
    [r[i], r[j]] = [r[j], r[i]];
  }
  return r;
}

function pickQuestions(r, n) {
  const pool = r.questions.length ? r.questions : G.cfg.questions;
  const out = [];
  while (out.length < n) {
    let free = pool.filter((q) => !usedQuestions.has(q));
    if (!free.length) {
      pool.forEach((q) => usedQuestions.delete(q));
      free = pool;
    }
    const q = free[crypto.randomInt(free.length)];
    usedQuestions.add(q);
    const who = contenders();
    out.push(q.replace(/\{joueur\}/gi, () => who[crypto.randomInt(who.length)].name));
  }
  return out;
}

// ---------- Déroulé ----------

// seconds = 0 : pas de limite, l'hôte clique sur « Suivant ».
function go(phase, seconds) {
  clearTimeout(timer);
  G.phase = phase;
  G.step++;
  G.endsAt = seconds ? Date.now() + seconds * 1000 : null;
  // Une seconde de marge pour recevoir les brouillons envoyés à la fin du chrono.
  if (seconds) timer = setTimeout(next, seconds * 1000 + (phase === 'answer' ? 1000 : 0));
  broadcast();
}

function start() {
  const ready = [...players.values()].filter(active);
  if (ready.length < MIN_PLAYERS) throw new Error(`Il faut au moins ${MIN_PLAYERS} joueurs.`);
  const step = G.step;
  G = lobby();
  G.step = step;
  G.cfg = clone(config);
  for (const p of players.values()) { p.score = 0; p.playing = false; }
  ready.slice(0, MAX_PLAYERS).forEach((p) => { p.playing = true; });
  startRound(0);
}

function startRound(i) {
  G.ri = i;
  G.di = 0;
  const ids = shuffle(contenders().map((p) => p.id));
  const r = round();
  // Duel : chaque joueur affronte son voisin de gauche et celui de droite, donc deux questions chacun.
  const groups = r.type === 'finale' ? [ids] : ids.map((id, k) => [id, ids[(k + 1) % ids.length]]);
  const qs = pickQuestions(r, groups.length);
  G.duels = groups.map((authors, k) => ({ id: `${i}-${k}`, q: qs[k], authors, answers: {}, order: [], votes: {}, result: null }));
  go('intro', G.cfg.introTime);
}

function openVote(i) {
  while (i < G.duels.length && !Object.keys(G.duels[i].answers).length) i++;
  if (i >= G.duels.length) return go('scores', G.cfg.scoreTime);
  G.di = i;
  const d = duel();
  d.order = shuffle(d.authors.filter((a) => d.answers[a]));
  if (d.order.length === 1) return reveal(); // personne en face : victoire par forfait
  go('vote', round().voteTime);
}

function reveal() {
  const d = duel();
  const r = round();
  const forfeit = d.order.length === 1;
  const total = Object.keys(d.votes).length;
  d.result = d.order.map((id) => {
    const voters = Object.keys(d.votes).filter((v) => d.votes[v] === id).map((v) => nameOf(Number(v)));
    const share = forfeit ? 1 : total ? voters.length / total : 0;
    const perfect = !forfeit && total >= 2 && voters.length === total;
    const points = Math.round(share * r.points) + (perfect ? r.bonus : 0);
    const p = byId(id);
    if (p) p.score += points;
    return { text: d.answers[id], author: nameOf(id), voters, percent: Math.round(share * 100), points, perfect, forfeit };
  });
  go('reveal', G.cfg.revealTime);
}

function next() {
  switch (G.phase) {
    case 'intro': return go('answer', round().answerTime);
    case 'answer': return openVote(0);
    case 'vote': return reveal();
    case 'reveal': return openVote(G.di + 1);
    case 'scores': return G.ri + 1 < G.cfg.rounds.length ? startRound(G.ri + 1) : go('end', 0);
    case 'end': return stop();
  }
}

function stop() {
  clearTimeout(timer);
  const step = G.step + 1;
  G = lobby();
  G.step = step;
  for (const p of players.values()) { p.score = 0; p.playing = false; }
  broadcast();
}

const todo = (p) => G.duels.filter((d) => d.authors.includes(p.id) && !d.answers[p.id]);
const canVote = (p) => duel().order.some((a) => a !== p.id) && (round().type === 'finale' || !duel().authors.includes(p.id));

// Passe à la suite dès que tout le monde a joué.
function advanceIfDone() {
  if (G.phase === 'answer' && contenders().filter(active).every((p) => !todo(p).length)) return next();
  if (G.phase === 'vote') {
    const waiting = [...players.values()].filter((p) => active(p) && canVote(p) && !(p.id in duel().votes));
    if (!waiting.length) return next();
  }
  broadcast();
}

// ---------- Vues ----------

function ranking() {
  return contenders().sort((a, b) => b.score - a.score).map((p, _, all) => ({
    id: p.id, name: p.name, score: p.score, rank: all.filter((o) => o.score > p.score).length + 1,
  }));
}

function baseView() {
  const v = { phase: G.phase, step: G.step, remaining: G.endsAt ? Math.max(0, G.endsAt - Date.now()) : null };
  if (G.cfg) {
    const r = round();
    v.round = { n: G.ri + 1, total: G.cfg.rounds.length, type: r.type, name: r.name, announcement: r.announcement, points: r.points, bonus: r.bonus };
  }
  return v;
}

function hostView() {
  const v = baseView();
  v.players = [...players.values()].map((p) => ({
    id: p.id, name: p.name, online: p.streams.size > 0, playing: p.playing,
    done: G.phase === 'answer' ? p.playing && !todo(p).length : false,
  }));
  v.minPlayers = MIN_PLAYERS;
  v.urls = lanUrls();
  if (G.phase === 'vote') {
    v.question = duel().q;
    v.options = duel().order.map((id) => duel().answers[id]);
    v.votes = Object.keys(duel().votes).length;
    v.voters = [...players.values()].filter((p) => active(p) && canVote(p)).length;
  }
  if (G.phase === 'reveal') { v.question = duel().q; v.result = duel().result; }
  if (G.phase === 'scores' || G.phase === 'end') v.ranking = ranking();
  return v;
}

function playerView(p) {
  const v = baseView();
  const mine = ranking().find((r) => r.id === p.id);
  v.me = { name: p.name, playing: p.playing, score: p.score, rank: mine?.rank ?? null };
  if (G.phase === 'answer' && p.playing) {
    const left = todo(p);
    v.todo = left.length ? { id: left[0].id, q: left[0].q, left: left.length } : null;
  }
  if (G.phase === 'vote') {
    const d = duel();
    v.question = d.q;
    v.duel = d.id;
    v.canVote = canVote(p);
    v.voted = p.id in d.votes;
    v.options = d.order.map((id, i) => ({ i, text: d.answers[id], mine: id === p.id }));
  }
  return v;
}

const send = (res, data) => res.write(`data: ${JSON.stringify(data)}\n\n`);

function broadcast() {
  if (hosts.size) { const v = hostView(); hosts.forEach((res) => send(res, v)); }
  for (const p of players.values()) {
    if (p.streams.size) { const v = playerView(p); p.streams.forEach((res) => send(res, v)); }
  }
}

function lanUrls() {
  const virtual = /virtual|vethernet|wsl|docker|vmware|vbox|tailscale|vpn/i;
  const found = [];
  for (const [name, addrs] of Object.entries(os.networkInterfaces())) {
    for (const a of addrs) {
      if (a.family === 'IPv4' && !a.internal && !a.address.startsWith('169.254.')) {
        found.push({ url: `http://${a.address}:${PORT}`, w: (virtual.test(name) ? 2 : 0) + (a.address.startsWith('192.168.') ? 0 : 1) });
      }
    }
  }
  return found.sort((a, b) => a.w - b.w).map((f) => f.url);
}

// ---------- HTTP ----------

// L'écran hôte n'est accessible que depuis l'ordinateur qui fait tourner le jeu.
function isHost(req) {
  const local = ['127.0.0.1', '::1', '::ffff:127.0.0.1'].includes(req.socket.remoteAddress);
  return local && /^(localhost|127\.0\.0\.1)(:\d+)?$/.test(req.headers.host || '');
}

const inLobby = () => { if (G.phase !== 'lobby') throw new Error('Impossible pendant une partie.'); };
const player = (b) => {
  const p = players.get(b.token);
  if (!p) throw new Error('Joueur inconnu, rejoignez à nouveau la partie.');
  return p;
};

const playerActions = {
  join(b) {
    const name = String(b.name ?? '').trim().replace(/\s+/g, ' ').slice(0, 16);
    if (!name) throw new Error('Entrez un pseudo.');
    if ([...players.values()].some((p) => p.name.toLowerCase() === name.toLowerCase())) throw new Error('Ce pseudo est déjà pris.');
    if (players.size >= 50) throw new Error('La salle est pleine.');
    const token = crypto.randomUUID();
    players.set(token, { id: nextId++, name, score: 0, playing: false, streams: new Set(), goneAt: Date.now() });
    broadcast();
    return { token };
  },
  answer(b) {
    const p = player(b);
    const text = String(b.text ?? '').trim().replace(/\s+/g, ' ').slice(0, MAX_ANSWER);
    if (G.phase !== 'answer') throw new Error('Trop tard !');
    const d = todo(p).find((x) => x.id === b.duel);
    if (!d) return {};
    if (!text) throw new Error('Écrivez une réponse.');
    d.answers[p.id] = text;
    advanceIfDone();
    return {};
  },
  vote(b) {
    const p = player(b);
    if (G.phase !== 'vote' || duel().id !== b.duel) throw new Error('Trop tard !');
    const target = duel().order[b.choice];
    if (target === undefined || target === p.id || !canVote(p)) throw new Error('Vote impossible.');
    if (!(p.id in duel().votes)) duel().votes[p.id] = target;
    advanceIfDone();
    return {};
  },
};

const hostActions = {
  start() { inLobby(); start(); return {}; },
  next(b) { if (b.step === G.step && G.phase !== 'lobby') next(); return {}; },
  stop() { stop(); return {}; },
  kick(b) {
    inLobby();
    for (const [token, p] of players) {
      if (p.id === b.id) {
        players.delete(token);
        p.streams.forEach((res) => { send(res, { unknown: true }); res.end(); });
      }
    }
    broadcast();
    return {};
  },
  config(b) {
    inLobby();
    const c = cleanConfig(b.reset ? clone(defaults) : b.config);
    fs.writeFileSync(CONFIG_FILE, JSON.stringify(c, null, 2));
    config = c;
    return { config };
  },
};

const files = {
  '/': ['play.html', 'text/html'],
  '/host': ['host.html', 'text/html'],
  '/common.js': ['common.js', 'text/javascript'],
  '/style.css': ['style.css', 'text/css'],
};

function json(res, code, data) {
  res.writeHead(code, { 'Content-Type': 'application/json; charset=utf-8' });
  res.end(JSON.stringify(data));
}

function openStream(req, res, url) {
  const asHost = url.searchParams.get('role') === 'host';
  if (asHost && !isHost(req)) return json(res, 403, { error: 'Réservé à l\'ordinateur hôte.' });
  res.writeHead(200, { 'Content-Type': 'text/event-stream', 'Cache-Control': 'no-cache', Connection: 'keep-alive' });
  if (asHost) {
    hosts.add(res);
    req.on('close', () => hosts.delete(res));
    return send(res, hostView());
  }
  const p = players.get(url.searchParams.get('token'));
  if (!p) { send(res, { unknown: true }); return res.end(); }
  p.streams.add(res);
  req.on('close', () => {
    p.streams.delete(res);
    if (p.streams.size) return;
    p.goneAt = Date.now();
    broadcast();
    setTimeout(advanceIfDone, GONE_AFTER + 100);
  });
  broadcast();
}

const server = http.createServer((req, res) => {
  const url = new URL(req.url, 'http://x');
  if (req.method === 'GET') {
    if (url.pathname === '/events') return openStream(req, res, url);
    if (url.pathname === '/api/config') return isHost(req) ? json(res, 200, { config }) : json(res, 403, { error: 'Réservé à l\'hôte.' });
    const f = files[url.pathname];
    if (!f) return json(res, 404, { error: 'Introuvable' });
    if (url.pathname === '/host' && !isHost(req)) return json(res, 403, { error: 'Ouvrez cette page sur l\'ordinateur hôte, avec localhost.' });
    res.writeHead(200, { 'Content-Type': `${f[1]}; charset=utf-8`, 'Cache-Control': 'no-cache' });
    return fs.createReadStream(path.join(__dirname, 'public', f[0])).pipe(res);
  }
  const m = url.pathname.match(/^\/api\/(host\/)?(\w+)$/);
  const table = m && (m[1] ? hostActions : playerActions);
  if (req.method !== 'POST' || !m || !Object.hasOwn(table, m[2])) return json(res, 404, { error: 'Introuvable' });
  if (m[1] && !isHost(req)) return json(res, 403, { error: 'Réservé à l\'hôte.' });
  // Le type JSON obligatoire empêche un autre site de piloter le jeu via un formulaire.
  if (!/^application\/json/.test(req.headers['content-type'] || '')) return json(res, 415, { error: 'JSON attendu' });
  const chunks = [];
  let size = 0;
  req.on('data', (c) => {
    size += c.length;
    if (size > 1e6) req.destroy(); else chunks.push(c);
  });
  req.on('end', () => {
    try {
      const body = JSON.parse(Buffer.concat(chunks).toString('utf8') || '{}');
      json(res, 200, table[m[2]](body || {}));
    } catch (e) {
      json(res, 400, { error: e.message });
    }
  });
});

// Garde les connexions ouvertes pendant les phases sans événement.
setInterval(() => {
  hosts.forEach((r) => r.write(': ping\n\n'));
  players.forEach((p) => p.streams.forEach((r) => r.write(': ping\n\n')));
}, 20000);

server.on('error', (e) => {
  console.error(e.code === 'EADDRINUSE' ? `Le port ${PORT} est déjà utilisé : le jeu tourne peut-être déjà.` : e.message);
  process.exit(1);
});
server.listen(PORT, BIND, () => {
  console.log('\n  QUIPCOPAIN\n');
  console.log(`  Écran hôte (cet ordinateur) : http://localhost:${PORT}/host`);
  lanUrls().forEach((u) => console.log(`  Joueurs (même Wi-Fi)        : ${u}`));
  console.log('\n  Ctrl+C pour arrêter.\n');
});
