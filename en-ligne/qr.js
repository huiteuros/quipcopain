// QR code en SVG, sans dépendance : mode octet, correction M, versions 1 à 6 (106 octets au maximum).
const QR_M = [null, [10, 1, 16], [16, 1, 28], [26, 1, 44], [18, 2, 32], [24, 2, 43], [16, 4, 27]]; // correction par bloc, blocs, données par bloc

// Renvoie une matrice de booléens, ou null si le texte est trop long.
function qrMatrix(text) {
  const bytes = [...new TextEncoder().encode(text)];
  const version = QR_M.findIndex((v) => v && v[1] * v[2] - 2 >= bytes.length);
  if (version < 0) return null;
  const [ecLen, blocks, dataLen] = QR_M[version];

  // Données : mode 0100, longueur sur 8 bits, octets, terminateur, bourrage.
  const nibbles = [4, bytes.length >> 4, bytes.length & 15, ...bytes.flatMap((b) => [b >> 4, b & 15]), 0];
  const data = [];
  for (let i = 0; i < nibbles.length; i += 2) data.push((nibbles[i] << 4) | nibbles[i + 1]);
  for (let pad = 0xec; data.length < blocks * dataLen; pad ^= 0xec ^ 0x11) data.push(pad);

  // Correction d'erreurs Reed-Solomon, bloc par bloc, puis entrelacement.
  const parts = [];
  for (let b = 0; b < blocks; b++) parts.push(data.slice(b * dataLen, (b + 1) * dataLen));
  const ecs = parts.map((p) => qrEcc(p, ecLen));
  const words = [];
  for (let i = 0; i < dataLen; i++) parts.forEach((p) => words.push(p[i]));
  for (let i = 0; i < ecLen; i++) ecs.forEach((e) => words.push(e[i]));

  // Motifs fixes. null = case libre pour les données.
  const size = 17 + 4 * version;
  const base = Array.from({ length: size }, () => Array(size).fill(null));
  const finder = (r0, c0) => {
    for (let r = -1; r <= 7; r++) for (let c = -1; c <= 7; c++) {
      if (base[r0 + r]?.[c0 + c] === undefined) continue;
      const d = Math.max(Math.abs(r - 3), Math.abs(c - 3));
      base[r0 + r][c0 + c] = d !== 2 && d !== 4;
    }
  };
  finder(0, 0); finder(0, size - 7); finder(size - 7, 0);
  for (let i = 8; i < size - 8; i++) base[6][i] = base[i][6] = i % 2 === 0;
  if (version > 1) {
    for (let r = -2; r <= 2; r++) for (let c = -2; c <= 2; c++) base[size - 7 + r][size - 7 + c] = Math.max(Math.abs(r), Math.abs(c)) !== 1;
  }
  const format = (m, mask) => {
    let rem = mask; // niveau M = 00
    for (let i = 0; i < 10; i++) rem = (rem << 1) ^ ((rem >> 9) * 0x537);
    const bits = ((mask << 10) | rem) ^ 0x5412;
    for (let i = 0; i < 15; i++) {
      const on = ((bits >> i) & 1) === 1;
      if (i < 6) m[i][8] = on; else if (i < 8) m[i + 1][8] = on; else if (i === 8) m[8][7] = on; else m[8][14 - i] = on;
      if (i < 8) m[8][size - 1 - i] = on; else m[size - 15 + i][8] = on;
    }
    m[size - 8][8] = true;
  };
  format(base, 0); // réserve les cases

  const masks = [(r, c) => (r + c) % 2, (r) => r % 2, (r, c) => c % 3, (r, c) => (r + c) % 3, (r, c) => ((r >> 1) + Math.floor(c / 3)) % 2,
    (r, c) => ((r * c) % 2) + ((r * c) % 3), (r, c) => (((r * c) % 2) + ((r * c) % 3)) % 2, (r, c) => (((r + c) % 2) + ((r * c) % 3)) % 2];
  let best = null;
  masks.forEach((flip, mask) => {
    const m = base.map((row) => [...row]);
    let i = 0;
    for (let right = size - 1, up = true; right > 0; right -= 2, up = !up) {
      if (right === 6) right--; // colonne de synchronisation
      for (let k = 0; k < size; k++) {
        const r = up ? size - 1 - k : k;
        for (const c of [right, right - 1]) {
          if (base[r][c] !== null) continue;
          const bit = i < words.length * 8 ? (words[i >> 3] >> (7 - (i & 7))) & 1 : 0;
          i++;
          m[r][c] = (bit === 1) !== (flip(r, c) === 0);
        }
      }
    }
    format(m, mask);
    const score = qrPenalty(m);
    if (!best || score < best.score) best = { m, score };
  });
  return best.m;
}

function qrEcc(data, n) {
  const mul = (a, b) => { let r = 0; for (; b; b >>= 1) { if (b & 1) r ^= a; a = (a << 1) ^ ((a >> 7) * 0x11d); } return r; };
  let gen = [1];
  for (let i = 0, root = 1; i < n; i++, root = mul(root, 2)) {
    const next = [...gen, 0];
    gen.forEach((g, k) => { next[k + 1] ^= mul(g, root); });
    gen = next;
  }
  const rem = [...data, ...Array(n).fill(0)];
  for (let i = 0; i < data.length; i++) {
    const f = rem[i];
    if (f) gen.forEach((g, k) => { rem[i + k] ^= mul(g, f); });
  }
  return rem.slice(data.length);
}

// Le masque retenu est celui qui évite le mieux les grands aplats et les faux repères.
function qrPenalty(m) {
  const n = m.length;
  let score = 0, dark = 0;
  for (const line of [...m, ...m.map((_, c) => m.map((row) => row[c]))]) {
    const s = line.map((x) => (x ? 1 : 0)).join('');
    for (const run of s.match(/0{5,}|1{5,}/g) || []) score += run.length - 2;
    score += 40 * (s.match(/(?=00001011101|10111010000)/g) || []).length;
  }
  for (let r = 0; r < n; r++) for (let c = 0; c < n; c++) {
    if (m[r][c]) dark++;
    if (r && c && m[r][c] === m[r - 1][c] && m[r][c] === m[r][c - 1] && m[r][c] === m[r - 1][c - 1]) score += 3;
  }
  return score + 10 * Math.floor(Math.abs(dark / (n * n) - 0.5) * 20);
}

function qrSvg(text, label) {
  const m = qrMatrix(text);
  if (!m) return null;
  const ns = 'http://www.w3.org/2000/svg';
  const size = m.length + 8; // marge blanche réglementaire de 4 modules
  const svg = document.createElementNS(ns, 'svg');
  for (const [k, v] of Object.entries({ viewBox: `0 0 ${size} ${size}`, class: 'qr', role: 'img', 'aria-label': label, 'shape-rendering': 'crispEdges' })) svg.setAttribute(k, v);
  const path = document.createElementNS(ns, 'path');
  path.setAttribute('d', m.flatMap((row, r) => row.map((on, c) => (on ? `M${c + 4} ${r + 4}h1v1h-1z` : ''))).join(''));
  svg.append(path);
  return svg;
}
