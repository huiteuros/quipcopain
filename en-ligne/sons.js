// Bruitages du grand écran, fabriqués par le navigateur : aucun fichier audio.

// Une note qui glisse de f0 à f1 (Hz). o : type d'onde, volume, filtre passe-bas, tremblement [vitesse, ampleur].
function note(ctx, out, at, dur, f0, f1, o = {}) {
  const osc = ctx.createOscillator(), vol = ctx.createGain();
  osc.type = o.type || 'sine';
  osc.frequency.setValueAtTime(f0, at);
  osc.frequency.exponentialRampToValueAtTime(f1, at + dur);
  vol.gain.setValueAtTime(0.0001, at);
  vol.gain.exponentialRampToValueAtTime(o.vol || 0.5, at + 0.015);
  vol.gain.setValueAtTime(o.vol || 0.5, at + dur * 0.6);
  vol.gain.exponentialRampToValueAtTime(0.0001, at + dur);
  let end = osc;
  if (o.low) {
    const f = ctx.createBiquadFilter();
    f.type = 'lowpass';
    f.frequency.value = o.low;
    end = osc.connect(f);
  }
  end.connect(vol).connect(out);
  if (o.shake) {
    const lfo = ctx.createOscillator(), depth = ctx.createGain();
    lfo.frequency.value = o.shake[0];
    depth.gain.value = o.shake[1];
    lfo.connect(depth).connect(osc.frequency);
    lfo.start(at);
    lfo.stop(at + dur);
  }
  osc.start(at);
  osc.stop(at + dur);
}

const SOUNDS = {
  // Un par joueur, quand il a fini de répondre.
  prout: (n) => n(0, 0.55, 110, 60, { type: 'sawtooth', low: 500, shake: [28, 35], vol: 0.9 }),
  boing: (n) => n(0, 0.6, 180, 420, { shake: [14, 70], vol: 0.6 }),
  pouet: (n) => { n(0, 0.16, 330, 320, { type: 'square', low: 1400, vol: 0.35 }); n(0.2, 0.3, 262, 235, { type: 'square', low: 1400, vol: 0.35 }); },
  couac: (n) => { n(0, 0.14, 620, 300, { type: 'sawtooth', low: 1600, vol: 0.45 }); n(0.18, 0.2, 560, 240, { type: 'sawtooth', low: 1600, vol: 0.45 }); },
  sifflet: (n) => n(0, 0.5, 450, 1500, { shake: [7, 20], vol: 0.35 }),
  rot: (n) => n(0, 0.5, 75, 130, { type: 'sawtooth', low: 700, shake: [19, 25], vol: 0.8 }),
  // Moments de la partie.
  pop: (n) => n(0, 0.1, 300, 900, { vol: 0.5 }),
  blip: (n) => n(0, 0.07, 700, 740, { type: 'triangle', vol: 0.4 }),
  tic: (n) => n(0, 0.05, 1100, 900, { type: 'square', low: 2500, vol: 0.2 }),
  jingle: (n) => [262, 330, 392, 330, 523].forEach((f, i) => n(i * 0.13, 0.16, f, f, { type: 'square', low: 1800, vol: 0.25 })),
  gong: (n) => { n(0, 1.1, 196, 190, { vol: 0.5 }); n(0, 0.8, 294, 288, { type: 'triangle', vol: 0.25 }); },
  tada: (n) => { n(0, 0.12, 392, 392, { type: 'square', low: 2000, vol: 0.25 }); [392, 523, 659].forEach((f) => n(0.15, 0.55, f, f, { type: 'square', low: 2000, vol: 0.16 })); },
  fanfare: (n) => [392, 392, 392, 523, 392, 523].forEach((f, i) => n([0, 0.13, 0.26, 0.39, 0.62, 0.75][i], i === 5 ? 0.7 : 0.14, f, f, { type: 'sawtooth', low: 2200, vol: 0.3 })),
  trombone: (n) => [[294, 280], [277, 264], [262, 250], [247, 185]].forEach(([a, b], i) => n(i * 0.34, i === 3 ? 0.95 : 0.3, a, b, { type: 'sawtooth', low: 900, shake: [6, i === 3 ? 9 : 2], vol: 0.45 })),
  criquets: (n) => [0, 0.09, 0.18, 0.7, 0.79, 0.88].forEach((t) => n(t, 0.06, 4200, 4300, { shake: [60, 300], vol: 0.2 })),
  magie: (n) => [784, 988, 1175, 1568, 1976].forEach((f, i) => n(i * 0.07, 0.25, f, f, { type: 'triangle', vol: 0.25 })),
};
const PLAYER_SOUNDS = ['prout', 'boing', 'pouet', 'couac', 'sifflet', 'rot'];
const playerSound = (p) => PLAYER_SOUNDS[p.id % PLAYER_SOUNDS.length];

// Un peu de hasard : chaque bruit de joueur varie nettement, les mélodies à peine.
// Toutes les notes d'un même son sont décalées ensemble, pour rester justes entre elles.
function variation(name) {
  const around = (x) => 1 + (Math.random() * 2 - 1) * x;
  return PLAYER_SOUNDS.includes(name) ? { pitch: around(0.2), time: around(0.3) } : { pitch: around(0.03), time: around(0.05) };
}

// Sons à jouer quand l'écran passe de a à b. left : secondes qui restaient au chrono (null : pas de limite).
function soundsFor(a, b, left) {
  if (!a) return [];
  if (a.phase === b.phase && a.step === b.step) {
    if (b.phase === 'lobby') return b.players.some((p) => !a.players.some((o) => o.id === p.id)) ? ['pop'] : [];
    if (b.phase === 'answer') return b.players.filter((p) => p.done && !a.players.find((o) => o.id === p.id)?.done).map(playerSound);
    if (b.phase === 'vote') return b.votes > a.votes ? ['blip'] : [];
    return [];
  }
  const out = [];
  // La réponse du dernier joueur fait aussitôt changer d'écran : on lui joue quand même son bruit.
  if (a.phase === 'answer' && left !== 0) {
    const missing = a.players.filter((p) => p.playing && p.online && !p.done);
    if (missing.length === 1) out.push(playerSound(missing[0]));
  }
  if (b.phase === 'intro') out.push('jingle');
  if (b.phase === 'vote') out.push('gong');
  if (b.phase === 'end') out.push('fanfare');
  if (b.phase === 'reveal') {
    if (b.blank?.won) out.push('trombone');
    else if (b.result.every((r) => r.percent === 0)) out.push('criquets');
    else out.push(b.result.some((r) => r.perfect) ? 'fanfare' : 'tada');
    if (b.quests?.length) out.push('magie');
  }
  return out;
}

// Lecture. Les navigateurs bloquent le son tant que personne n'a cliqué sur la page.
const sound = (() => {
  let ctx = null, master = null, free = 0;
  const on = () => localStorage.getItem('qc-son') !== 'non';
  const button = () => document.getElementById('son');
  const draw = () => {
    const live = on() && ctx?.state === 'running';
    button().textContent = live ? 'Couper le son' : 'Activer le son';
  };
  const wake = () => {
    if (!ctx) {
      ctx = new AudioContext();
      master = ctx.createGain();
      master.gain.value = 0.5;
      master.connect(ctx.destination);
      ctx.onstatechange = draw;
    }
    if (ctx.state !== 'running') ctx.resume().catch(() => {});
  };
  const play = (names) => {
    if (!names.length || !on() || ctx?.state !== 'running') return;
    for (const name of names) {
      const at = Math.max(ctx.currentTime + 0.02, free);
      let end = at;
      const { pitch, time } = variation(name);
      SOUNDS[name]((t, dur, f0, f1, o) => {
        end = Math.max(end, at + (t + dur) * time);
        note(ctx, master, at + t * time, dur * time, f0 * pitch, f1 * pitch, o);
      });
      free = Math.min(end, at + 0.6); // les sons s'enchaînent sans trop se retarder
    }
  };
  const init = () => {
    button().addEventListener('click', () => {
      const live = on() && ctx?.state === 'running';
      localStorage.setItem('qc-son', live ? 'non' : 'oui');
      if (!live) wake();
      draw();
    });
    for (const e of ['pointerdown', 'keydown']) {
      document.addEventListener(e, (x) => { if (on() && !button().contains(x.target)) wake(); });
    }
    if (on()) wake();
    draw();
  };
  return { init, play };
})();
