<?php
// Moteur de jeu d'une room. L'état est un tableau enregistré en JSON dans qc_rooms.
// Aucun processus ne tourne en continu : les chronos sont vérifiés à chaque requête (tick).

function now_ms(): int
{
    return (int) (microtime(true) * 1000);
}

class Game
{
    const MIN_PLAYERS = 3;
    const MAX_PLAYERS = 12;     // au-delà, on rejoint comme spectateur votant
    const MAX_ANSWER = 120;
    const RECENT = 43200;       // une question jouée il y a moins de 12 h ne revient qu'en dernier recours
    const BLANK = 0;            // « joueur » qui reçoit les votes blancs (les vrais commencent à 1)
    const QUEST_SHARE = 0.8;    // bonus d'une quête réussie, en part des points de la question
    const QUEST_CHANCE = 25;    // une quête est garantie par manche ; chances (en %) d'en avoir une de plus, pour chaque autre duel
    const GONE_AFTER = 12;      // secondes sans nouvelles avant de ne plus attendre un téléphone
    const ANSWER_GRACE = 2000;  // marge pour recevoir les brouillons en fin de chrono

    public bool $dirty = false;
    private ?array $seen = null;

    public function __construct(private PDO $db, public string $code, public array $s) {}

    public static function newState(array $cfg): array
    {
        return ['phase' => 'lobby', 'step' => 0, 'endsAt' => null, 'cfg' => $cfg, 'players' => [], 'nextId' => 1,
            'ri' => 0, 'di' => 0, 'duels' => [], 'used' => []];
    }

    // ---------- Joueurs ----------

    private function online(int $pid): bool
    {
        if ($this->seen === null) {
            $this->seen = query($this->db, 'SELECT pid, last_seen FROM qc_players WHERE room = ?', [$this->code])->fetchAll(PDO::FETCH_KEY_PAIR);
        }
        return time() - ($this->seen[$pid] ?? 0) < self::GONE_AFTER;
    }

    private function contenders(): array
    {
        return array_values(array_filter($this->s['players'], fn($p) => $p['playing']));
    }

    private function nameOf(int $id): string
    {
        foreach ($this->s['players'] as $p) if ($p['id'] === $id) return $p['name'];
        return 'Parti';
    }

    public function join($name): string
    {
        $name = clean_text($name, 21);
        if ($name === '') throw new GameError('Entrez un pseudo.');
        foreach ($this->s['players'] as $p) {
            if (mb_strtolower($p['name']) === mb_strtolower($name)) throw new GameError('Ce pseudo est déjà pris.');
        }
        if (count($this->s['players']) >= 30) throw new GameError('La room est pleine.');
        $token = bin2hex(random_bytes(16));
        $id = $this->s['nextId']++;
        $this->s['players'][] = ['id' => $id, 'name' => $name, 'score' => 0, 'playing' => false];
        query($this->db, 'INSERT INTO qc_players (token, room, pid, last_seen) VALUES (?, ?, ?, ?)', [$token, $this->code, $id, time()]);
        $this->dirty = true;
        return $token;
    }

    public function kick(int $id): void
    {
        $this->inLobby();
        $this->s['players'] = array_values(array_filter($this->s['players'], fn($p) => $p['id'] !== $id));
        query($this->db, 'DELETE FROM qc_players WHERE room = ? AND pid = ?', [$this->code, $id]);
        $this->dirty = true;
    }

    // ---------- Déroulé ----------

    private function inLobby(): void
    {
        if ($this->s['phase'] !== 'lobby') throw new GameError('Impossible pendant une partie.');
    }

    public function setConfig(array $cfg): void
    {
        $this->inLobby();
        $this->s['cfg'] = $cfg;
        $this->dirty = true;
    }

    private function round(): array
    {
        return $this->s['cfg']['rounds'][$this->s['ri']];
    }

    private function duel(): array
    {
        return $this->s['duels'][$this->s['di']];
    }

    // $seconds = 0 : pas de limite, l'hôte clique sur « Suivant ».
    private function go(string $phase, int $seconds): void
    {
        $this->s['phase'] = $phase;
        $this->s['step']++;
        $this->s['endsAt'] = $seconds ? now_ms() + $seconds * 1000 : null;
        $this->dirty = true;
    }

    public function deadline(): ?int
    {
        if (!$this->s['endsAt']) return null;
        return $this->s['endsAt'] + ($this->s['phase'] === 'answer' ? self::ANSWER_GRACE : 0);
    }

    public function start(): void
    {
        $this->inLobby();
        $ready = array_values(array_filter($this->s['players'], fn($p) => $this->online($p['id'])));
        if (count($ready) < self::MIN_PLAYERS) throw new GameError('Il faut au moins ' . self::MIN_PLAYERS . ' joueurs.');
        $ids = array_column(array_slice($ready, 0, self::MAX_PLAYERS), 'id');
        foreach ($this->s['players'] as &$p) {
            $p['score'] = 0;
            $p['playing'] = in_array($p['id'], $ids, true);
        }
        unset($p);
        $this->startRound(0);
    }

    // Le premier arrivé encore connecté peut lancer la partie depuis son téléphone.
    private function leader(): ?array
    {
        foreach ($this->s['players'] as $p) if ($this->online($p['id'])) return $p;
        return null;
    }

    public function play(int $pid): void
    {
        if (!in_array($this->s['phase'], ['lobby', 'end'], true)) return; // double appui : la partie est déjà lancée
        if (($this->leader()['id'] ?? null) !== $pid) throw new GameError('Seul le premier arrivé peut lancer la partie.');
        if ($this->s['phase'] === 'end') $this->stop();
        $this->start();
    }

    // Format d'une question : duel, trio ou finale (tout le monde). Dans un medley, il change à chaque question.
    private function format(array $d): string
    {
        return $d['type'] ?? $this->round()['type'];
    }

    // Qui répond à quoi : une liste de [format, auteurs].
    private function groups(array $ids): array
    {
        $type = $this->round()['type'];
        $n = count($ids);
        if ($type === 'finale') return [['finale', $ids]];
        if ($type === 'medley') return self::medley($ids);
        // Les joueurs sont en cercle : la question n° k va au joueur k et à ses voisins suivants.
        // Chacun a donc deux questions en duel, trois en trio.
        $size = $type === 'trio' ? 3 : 2;
        return array_map(fn($k) => [$type, array_map(fn($i) => $ids[($k + $i) % $n], range(0, $size - 1))], array_keys($ids));
    }

    // Medley : chacun répond à deux questions en duel ou en trio, plus une question commune.
    // Il faut donc 2 × duels + 3 × trios = 2 × joueurs, avec les deux formats présents (impossible à 3 joueurs : que des duels).
    private static function medley(array $ids): array
    {
        $n = count($ids);
        $mixes = [];
        for ($trios = 2; 3 * $trios < 2 * $n; $trios += 2) $mixes[] = [intdiv(2 * $n - 3 * $trios, 2), $trios];
        [$duels, $trios] = $mixes ? $mixes[random_int(0, count($mixes) - 1)] : [$n, 0];
        $sizes = array_merge(array_fill(0, $duels, 2), array_fill(0, $trios, 3));
        // On remplit les places avec deux tours de table. On recommence si un joueur tombe deux fois
        // dans le même groupe, ou si deux groupes sont identiques ; au pire, le même tour répété convient toujours.
        for ($try = 0; $try < 200; $try++) {
            $seats = array_merge($ids, $try < 199 ? self::shuffled($ids) : $ids);
            $groups = $keys = [];
            $ok = true;
            foreach (self::shuffled($sizes) as $size) {
                $g = array_splice($seats, 0, $size);
                $ok = $ok && count(array_unique($g)) === $size;
                $groups[] = [$size === 3 ? 'trio' : 'duel', $g];
                sort($g);
                $keys[] = implode('-', $g);
            }
            if ($ok && count(array_unique($keys)) === count($keys)) break;
        }
        $groups[] = ['finale', $ids];
        return self::shuffled($groups);
    }

    private function startRound(int $i): void
    {
        $this->s['ri'] = $i;
        $this->s['di'] = 0;
        $ids = self::shuffled(array_column($this->contenders(), 'id'));
        $groups = $this->groups($ids);
        $qs = $this->pickQuestions(count($groups));
        $this->s['duels'] = [];
        foreach ($groups as $k => [$format, $authors]) {
            $this->s['duels'][] = ['id' => "{$this->s['step']}-$k", 'type' => $format, 'q' => $qs[$k]['text'], 'qid' => $qs[$k]['id'], 'likes' => [], 'authors' => $authors, 'answers' => [], 'order' => [], 'votes' => [], 'result' => null];
        }
        $this->s['quests'] = ($this->round()['quests'] ?? true) ? $this->dealQuests($ids) : [];
        $this->go('intro', $this->s['cfg']['introTime']);
    }

    // Quêtes cachées, chacune liée à une seule réponse : au moins une par manche, les autres sont occasionnelles.
    // Jamais deux pour le même joueur, ni sur la même question (sauf si la manche n'a que la question commune).
    private function dealQuests(array $ids): array
    {
        $slots = self::shuffled($this->round()['type'] === 'finale' ? array_fill(0, count($ids), 0) : array_keys($this->s['duels']));
        $deck = $quests = [];
        foreach ($slots as $k) {
            if ($quests && random_int(1, 100) > self::QUEST_CHANCE) continue;
            $d = $this->s['duels'][$k];
            $free = array_values(array_diff($d['authors'], array_keys($quests)));
            if (!$free) continue;
            $id = self::shuffled($free)[0];
            $allowed = array_merge(['vote', 'boude', 'minimaliste'], $this->blankAllowed($d) ? ['rebelle'] : []);
            // Un type déjà sorti ne revient qu'une fois les autres passés.
            $left = array_values(array_diff($allowed, $deck));
            if (!$left) [$left, $deck] = [$allowed, []];
            $type = $deck[] = self::shuffled($left)[0];
            // La cible doit pouvoir voter sur cette réponse.
            $voters = array_values(array_diff($ids, $this->format($d) === 'duel' ? $d['authors'] : [$id]));
            $quests[$id] = ['type' => $type, 'duel' => $k, 'target' => $type === 'vote' ? self::shuffled($voters)[0] : null, 'done' => false];
        }
        return $quests;
    }

    // $counts : nombre de votes par joueur, sans les votes blancs.
    private function questDone(array $q, int $pid, array $d, array $counts, bool $blankWins): bool
    {
        if (!$d['votes'] || count($d['order']) < 2) return false; // forfait ou aucun vote : rien à gagner
        $mine = $counts[$pid] ?? 0;
        unset($counts[$pid]);
        return match ($q['type']) {
            'vote' => ($d['votes'][$q['target']] ?? null) === $pid,
            'boude' => $mine === 0,
            'rebelle' => $blankWins,
            'minimaliste' => !$blankWins && $mine > max([0, ...array_values($counts)]) && !preg_match('/\s/u', $d['answers'][$pid]),
        };
    }

    private static function shuffled(array $a): array
    {
        for ($i = count($a) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$a[$i], $a[$j]] = [$a[$j], $a[$i]];
        }
        return $a;
    }

    private function pickQuestions(int $n): array
    {
        $own = $this->round()['questions'];
        if ($own) {
            $free = self::shuffled(array_values(array_diff($own, $this->s['used'])));
            $rest = self::shuffled(array_values(array_intersect($own, $this->s['used'])));
            $texts = array_slice(array_merge($free, $rest), 0, $n);
            $this->s['used'] = array_slice(array_values(array_unique(array_merge($this->s['used'], $texts))), -2000);
            $picked = array_map(fn($t) => ['id' => null, 'text' => $t], $texts);
        } else {
            // Tirage au sort pondéré : chaque like augmente les chances d'une question, chaque passage les réduit.
            $recent = time() - self::RECENT;
            $rows = query($this->db, 'SELECT id, text, list_values, list_count FROM qc_questions
                ORDER BY last_used > ?, IF(last_used > ?, last_used, 0), -LOG(1 - RAND()) * (1 + uses) / (1 + likes)
                LIMIT ' . $n, [$recent, $recent])->fetchAll();
            if (!$rows) throw new GameError('Le pool de questions est vide.');
            foreach ($rows as $r) query($this->db, 'UPDATE qc_questions SET uses = uses + 1, last_used = ? WHERE id = ?', [time(), $r['id']]);
            $picked = self::shuffled($rows);
        }
        $names = array_column($this->contenders(), 'name');
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            // Plusieurs {joueur} dans une question : des joueurs différents, tant qu'il y en a assez.
            $who = self::shuffled($names);
            $k = 0;
            $q = $picked[$i % count($picked)];
            $text = self::fillList($q['text'], json_decode($q['list_values'] ?? '[]', true) ?: [], (int) ($q['list_count'] ?? 0));
            $text = preg_replace_callback('/\{joueur\}/iu', function () use ($who, &$k) { return $who[$k++ % count($who)]; }, $text);
            $out[] = ['id' => $q['id'], 'text' => $text];
        }
        return $out;
    }

    // Remplace {liste} par $count valeurs tirées au hasard : « a, b et c ». Un second {liste} prend les suivantes.
    private static function fillList(string $text, array $values, int $count): string
    {
        if (!$values) return $text;
        $values = self::shuffled($values);
        $k = 0;
        return preg_replace_callback('/\{liste\}/iu', function () use ($values, $count, &$k) {
            $take = [];
            for ($i = 0; $i < min($count, count($values)); $i++) $take[] = $values[$k++ % count($values)];
            $last = array_pop($take);
            return $take ? implode(', ', $take) . ' et ' . $last : $last;
        }, $text);
    }

    private function questPoints(): int
    {
        return (int) round($this->round()['points'] * self::QUEST_SHARE);
    }

    private function questView(int $pid): ?array
    {
        $q = $this->s['quests'][$pid] ?? null;
        if (!isset($q['type'])) return null;
        return ['type' => $q['type'], 'name' => $this->nameOf($pid), 'target' => $q['target'] ? $this->nameOf($q['target']) : null,
            'points' => $this->questPoints(), 'done' => $q['done']];
    }

    // Pour son joueur : la question concernée, et si c'est celle qu'il a sous les yeux.
    private function myQuest(int $pid): ?array
    {
        $v = $this->questView($pid);
        if (!$v) return null;
        $k = $this->s['quests'][$pid]['duel'];
        $now = match ($this->s['phase']) {
            'answer' => $this->todo($pid)[0]['id'] ?? null,
            'vote', 'reveal' => $this->duel()['id'],
            default => null,
        };
        return $v + ['question' => $this->s['duels'][$k]['q'], 'here' => $this->s['duels'][$k]['id'] === $now];
    }

    private function openVote(int $i): void
    {
        while ($i < count($this->s['duels']) && !$this->s['duels'][$i]['answers']) $i++;
        if ($i >= count($this->s['duels'])) {
            $this->go('scores', $this->s['cfg']['scoreTime']);
            return;
        }
        $this->s['di'] = $i;
        $d = $this->duel();
        $order = self::shuffled(array_values(array_filter($d['authors'], fn($a) => isset($d['answers'][$a]))));
        $this->s['duels'][$i]['order'] = $order;
        if (count($order) === 1) $this->reveal(); // personne en face : victoire par forfait
        else $this->go('vote', $this->round()['voteTime']);
    }

    private function reveal(): void
    {
        $d = $this->duel();
        $r = $this->round();
        $forfeit = count($d['order']) === 1;
        $total = count($d['votes']);
        $counts = array_count_values($d['votes']);
        $blankVotes = $counts[self::BLANK] ?? 0;
        unset($counts[self::BLANK]);
        // Le vote blanc gagne s'il devance chaque joueur : tous perdent alors les points de la question.
        $blankWins = $blankVotes > max([0, ...array_values($counts)]);
        $result = [];
        foreach ($d['order'] as $id) {
            $voters = array_keys($d['votes'], $id, true);
            $n = count($voters);
            $share = $forfeit ? 1 : ($total ? $n / $total : 0);
            $others = $total - (isset($d['votes'][$id]) ? 1 : 0); // en trio et en finale, l'auteur vote aussi, mais pas pour lui
            $perfect = !$forfeit && $others >= 2 && $n === $others;
            $q = $this->s['quests'][$id] ?? [];
            // Le rebelle qui fait gagner le vote blanc est le seul à ne pas perdre de points.
            $rebel = ($q['type'] ?? '') === 'rebelle' && $q['duel'] === $this->s['di'];
            $points = $blankWins ? ($rebel ? 0 : -$r['points']) : (int) round($share * $r['points']) + ($perfect ? $r['bonus'] : 0);
            foreach ($this->s['players'] as &$p) if ($p['id'] === $id) $p['score'] += $points;
            unset($p);
            $result[] = ['text' => $d['answers'][$id], 'author' => $this->nameOf($id), 'voters' => array_map(fn($v) => $this->nameOf($v), $voters),
                'percent' => (int) round($share * 100), 'points' => $points, 'perfect' => $perfect, 'forfeit' => $forfeit];
        }
        $quests = [];
        foreach ($d['order'] as $id) {
            $q = $this->s['quests'][$id] ?? null;
            if (!isset($q['type']) || $q['duel'] !== $this->s['di'] || !$this->questDone($q, $id, $d, $counts, $blankWins)) continue;
            $this->s['quests'][$id]['done'] = true;
            foreach ($this->s['players'] as &$p) if ($p['id'] === $id) $p['score'] += $this->questPoints();
            unset($p);
            $quests[] = $this->questView($id);
        }
        $this->s['duels'][$this->s['di']]['quests'] = $quests;
        $this->s['duels'][$this->s['di']]['result'] = $result;
        $this->s['duels'][$this->s['di']]['blank'] = ['won' => $blankWins, 'percent' => $total ? (int) round($blankVotes / $total * 100) : 0,
            'voters' => array_map(fn($v) => $this->nameOf($v), array_keys($d['votes'], self::BLANK, true))];
        $this->go('reveal', $r['revealTime'] ?? $this->s['cfg']['revealTime'] ?? 9);
    }

    public function next(): void
    {
        switch ($this->s['phase']) {
            case 'intro': $this->go('answer', $this->round()['answerTime']); break;
            case 'answer': $this->openVote(0); break;
            case 'vote': $this->reveal(); break;
            case 'reveal': $this->openVote($this->s['di'] + 1); break;
            case 'scores':
                if ($this->s['ri'] + 1 < count($this->s['cfg']['rounds'])) $this->startRound($this->s['ri'] + 1);
                else $this->go('end', 0);
                break;
            case 'end': $this->stop(); break;
        }
    }

    public function stop(): void
    {
        foreach ($this->s['players'] as &$p) {
            $p['score'] = 0;
            $p['playing'] = false;
        }
        unset($p);
        $this->s['duels'] = $this->s['quests'] = [];
        $this->s['ri'] = $this->s['di'] = 0;
        $this->go('lobby', 0);
    }

    // Fait avancer la partie si le chrono est écoulé ou si tout le monde a joué.
    public function tick(): void
    {
        $end = $this->deadline();
        if (($end !== null && now_ms() >= $end) || $this->everyoneDone()) $this->next();
    }

    private function everyoneDone(): bool
    {
        if ($this->s['phase'] === 'answer') {
            foreach ($this->contenders() as $p) if ($this->online($p['id']) && $this->todo($p['id'])) return false;
            return true;
        }
        if ($this->s['phase'] === 'vote') {
            foreach ($this->s['players'] as $p) {
                if ($this->online($p['id']) && $this->canVote($p['id']) && !isset($this->duel()['votes'][$p['id']])) return false;
            }
            return true;
        }
        return false;
    }

    private function todo(int $pid): array
    {
        return array_values(array_filter($this->s['duels'], fn($d) => in_array($pid, $d['authors'], true) && !isset($d['answers'][$pid])));
    }

    private function canVote(int $pid): bool
    {
        $d = $this->duel();
        // En duel, les deux auteurs ne votent pas. Sinon tout le monde vote, mais pas pour soi.
        return $this->format($d) === 'duel' ? !in_array($pid, $d['authors'], true) : (bool) array_diff($d['order'], [$pid]);
    }

    private function blankAllowed(array $d): bool
    {
        return $this->format($d) !== 'finale' && ($this->round()['blankVote'] ?? true);
    }

    public function answer(int $pid, $duelId, $text): void
    {
        if ($this->s['phase'] !== 'answer') throw new GameError('Trop tard !');
        $text = clean_multiline($text, self::MAX_ANSWER);
        foreach ($this->s['duels'] as $k => $d) {
            if ($d['id'] !== $duelId || !in_array($pid, $d['authors'], true) || isset($d['answers'][$pid])) continue;
            if ($text === '') throw new GameError('Écrivez une réponse.');
            $this->s['duels'][$k]['answers'][$pid] = $text;
            $this->dirty = true;
        }
        $this->tick();
    }

    public function vote(int $pid, $duelId, $choice): void
    {
        if ($this->s['phase'] !== 'vote' || $this->duel()['id'] !== $duelId) throw new GameError('Trop tard !');
        if ($choice === 'blank') $target = $this->blankAllowed($this->duel()) ? self::BLANK : null;
        else $target = is_int($choice) ? ($this->duel()['order'][$choice] ?? null) : null;
        if ($target === null || $target === $pid || !$this->canVote($pid)) throw new GameError('Vote impossible.');
        if (!isset($this->duel()['votes'][$pid])) {
            $this->s['duels'][$this->s['di']]['votes'][$pid] = $target;
            $this->dirty = true;
        }
        $this->tick();
    }

    public function like(int $pid, $duelId, bool $on): void
    {
        $d = in_array($this->s['phase'], ['vote', 'reveal'], true) ? $this->duel() : null;
        if (!$d || $d['id'] !== $duelId || !($d['qid'] ?? null)) throw new GameError('Trop tard !');
        if (in_array($pid, $d['likes'], true) === $on) return;
        $this->s['duels'][$this->s['di']]['likes'] = $on ? [...$d['likes'], $pid] : array_values(array_diff($d['likes'], [$pid]));
        query($this->db, 'UPDATE qc_questions SET likes = ' . ($on ? 'likes + 1' : 'IF(likes > 0, likes - 1, 0)') . ' WHERE id = ?', [$d['qid']]);
        $this->dirty = true;
    }

    // ---------- Vues ----------

    private function ranking(): array
    {
        $c = $this->contenders();
        usort($c, fn($a, $b) => $b['score'] <=> $a['score']);
        return array_map(fn($p) => ['id' => $p['id'], 'name' => $p['name'], 'score' => $p['score'],
            'rank' => count(array_filter($c, fn($o) => $o['score'] > $p['score'])) + 1], $c);
    }

    private function baseView(): array
    {
        $v = ['phase' => $this->s['phase'], 'step' => $this->s['step'],
            'remaining' => $this->s['endsAt'] ? max(0, $this->s['endsAt'] - now_ms()) : null];
        if ($v['phase'] !== 'lobby') {
            $r = $this->round();
            $v['round'] = ['n' => $this->s['ri'] + 1, 'total' => count($this->s['cfg']['rounds'])]
                + array_intersect_key($r, array_flip(['type', 'name', 'announcement', 'points', 'bonus']));
            if ($v['phase'] === 'reveal') $v['quests'] = $this->duel()['quests'] ?? []; // seulement celles qui viennent de réussir
        }
        return $v;
    }

    // Écran commun : ne révèle jamais les auteurs pendant le vote.
    public function screenView(): array
    {
        $v = $this->baseView();
        $phase = $v['phase'];
        $v['minPlayers'] = self::MIN_PLAYERS;
        $v['players'] = array_map(fn($p) => ['id' => $p['id'], 'name' => $p['name'], 'playing' => $p['playing'], 'online' => $this->online($p['id']),
            'done' => $phase === 'answer' && $p['playing'] && !$this->todo($p['id'])], $this->s['players']);
        if ($phase === 'vote') {
            $d = $this->duel();
            $v['question'] = $d['q'];
            $v['options'] = array_map(fn($id) => $d['answers'][$id], $d['order']);
            $v['votes'] = count($d['votes']);
            $v['format'] = $this->format($d);
            $v['blank'] = $this->blankAllowed($d);
            $v['voters'] = count(array_filter($this->s['players'], fn($p) => isset($d['votes'][$p['id']]) || ($this->online($p['id']) && $this->canVote($p['id']))));
        }
        if ($phase === 'reveal') {
            $v['question'] = $this->duel()['q'];
            $v['result'] = $this->duel()['result'];
            $v['blank'] = $this->duel()['blank'] ?? null;
            $v['likes'] = count($this->duel()['likes'] ?? []);
        }
        if ($phase === 'intro' && ($this->s['quests'] ?? [])) $v['questPoints'] = $this->questPoints();
        if ($phase === 'scores') $v['quests'] = array_values(array_filter(array_map(fn($id) => $this->questView($id), array_keys($this->s['quests'] ?? []))));
        if ($phase === 'scores' || $phase === 'end') $v['ranking'] = $this->ranking();
        return $v;
    }

    public function playerView(int $pid): array
    {
        $v = $this->baseView();
        $me = array_values(array_filter($this->s['players'], fn($p) => $p['id'] === $pid))[0];
        $rank = null;
        $ranking = $this->ranking();
        foreach ($ranking as $r) if ($r['id'] === $pid) $rank = $r['rank'];
        $v['me'] = ['name' => $me['name'], 'playing' => $me['playing'], 'score' => $me['score'], 'rank' => $rank];
        if (!in_array($v['phase'], ['lobby', 'end'], true)) $v['quest'] = $this->myQuest($pid); // la sienne uniquement
        if ($v['phase'] === 'lobby' || $v['phase'] === 'end') {
            $leader = $this->leader();
            $v['leader'] = ['me' => ($leader['id'] ?? null) === $pid, 'name' => $leader['name'] ?? ''];
            $v['online'] = count(array_filter($this->s['players'], fn($p) => $this->online($p['id'])));
            $v['minPlayers'] = self::MIN_PLAYERS;
        }
        if ($v['phase'] === 'answer' && $me['playing']) {
            $left = $this->todo($pid);
            $v['todo'] = $left ? ['id' => $left[0]['id'], 'q' => $left[0]['q'], 'left' => count($left), 'format' => $this->format($left[0])] : null;
        }
        if ($v['phase'] === 'vote') {
            $d = $this->duel();
            $v['question'] = $d['q'];
            $v['duel'] = $d['id'];
            $v['canVote'] = $this->canVote($pid);
            $v['voted'] = isset($d['votes'][$pid]);
            $v['blank'] = $this->blankAllowed($d);
            $v['options'] = array_map(fn($i, $id) => ['i' => $i, 'text' => $d['answers'][$id], 'mine' => $id === $pid], array_keys($d['order']), $d['order']);
        }
        if ($v['phase'] === 'reveal') {
            $d = $this->duel();
            $best = max(array_column($d['result'], 'percent'));
            $blank = $d['blank'] ?? ['won' => false, 'percent' => 0];
            $v['blank'] = ['won' => $blank['won'], 'percent' => $blank['percent'], 'mine' => ($d['votes'][$pid] ?? null) === self::BLANK];
            $v['question'] = $d['q'];
            // Les résultats sont dans le même ordre que $d['order'].
            $v['result'] = array_map(fn($r, $id) => array_diff_key($r, ['voters' => 0]) + [
                'mine' => $id === $pid,
                'myVote' => ($d['votes'][$pid] ?? null) === $id,
                'winner' => !$blank['won'] && $best > 0 && $r['percent'] === $best,
            ], $d['result'], $d['order']);
            usort($v['result'], fn($a, $b) => $b['percent'] <=> $a['percent']);
        }
        if (in_array($v['phase'], ['vote', 'reveal'], true)) {
            $v['duel'] = $this->duel()['id'];
            $v['liked'] = ($this->duel()['qid'] ?? null) ? in_array($pid, $this->duel()['likes'], true) : null; // null : question hors du pool
        }
        if (in_array($v['phase'], ['answer', 'vote', 'scores', 'end'], true)) {
            $v['ranking'] = array_map(fn($r) => array_diff_key($r, ['id' => 0]) + ['mine' => $r['id'] === $pid], $ranking);
        }
        return $v;
    }
}
