<?php
// Point d'entrée unique : POST api.php?a=<action>, corps JSON.
declare(strict_types=1);
ini_set('display_errors', '0');
require __DIR__ . '/lib/db.php';
require __DIR__ . '/lib/config-partie.php';
require __DIR__ . '/lib/game.php';

const ROOM_LIFE = 86400; // une room est effacée 24 h après sa création
const MAX_QUESTIONS = 5000;
// Codes de room donnés en priorité, dans le désordre, s'ils sont libres.
const FIRST_CODES = [
    'ACAB', 'WOKE', 'CACA', 'PIPI', 'ZIZI',
    'PETE', 'PETS', 'ROTS', 'CUCU', 'POPO', 'KAKA', 'CHIE', 'PUER', 'SLIP',
    'ANUS', 'FION', 'BITE', 'ZGEG', 'TEUB', 'ZOBS', 'NENE',
    'ANAR', 'RIOT', 'PUNK', 'COCO', 'BOBO', 'URSS', 'TAXE',
    'NAZE', 'NOOB', 'CONS', 'ZOZO', 'LOSE', 'BETE',
    'YOLO', 'SWAG', 'OSEF', 'CHEH', 'PTDR', 'MDRR', 'OUPS', 'BRUH',
    'CUBI', 'RHUM', 'SHOT', 'BEUH',
];

function reply(int $code, array $data): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

// Explique une panne de base sans révéler d'hôte, de nom ni d'utilisateur.
function db_error(PDOException $e): string
{
    $n = (int) ($e->errorInfo[1] ?? $e->getCode());
    $why = match ($n) {
        2002, 2003, 2005, 2006 => 'serveur MySQL introuvable, vérifiez db_host et db_port',
        1045, 1698 => 'accès refusé, vérifiez db_user et db_pass',
        1044, 1049 => 'base introuvable ou interdite, vérifiez db_name',
        1142 => 'cet utilisateur n\'a pas les droits nécessaires sur les tables',
        1040, 1203, 1226 => 'trop de connexions, réessayez dans un instant',
        default => str_contains($e->getMessage(), 'could not find driver') ? 'l\'extension PHP pdo_mysql n\'est pas active' : 'consultez le journal d\'erreurs PHP',
    };
    return "Base de données : $why (erreur $n).";
}

// Vérifie le code copains ou admin. Après 20 erreurs dans la même minute, tout essai est refusé.
function role(PDO $db, array $conf, $code): string
{
    $minute = intdiv(time(), 60);
    $fails = (int) query($db, 'SELECT n FROM qc_failures WHERE minute = ?', [$minute])->fetchColumn();
    if ($fails >= 20) throw new GameError('Trop d\'essais, réessayez dans une minute.');
    $code = is_string($code) ? trim($code) : '';
    if (hash_equals($conf['code_admin'], $code)) return 'admin';
    if (hash_equals($conf['code_copains'], $code)) return 'copain';
    query($db, 'INSERT INTO qc_failures (minute, n) VALUES (?, 1) ON DUPLICATE KEY UPDATE n = n + 1', [$minute]);
    query($db, 'DELETE FROM qc_failures WHERE minute < ?', [$minute - 5]);
    throw new GameError('Code incorrect.');
}

// Preuve remise à l'auteur d'une question : elle lui permet de corriger celle-ci, et aucune autre.
function edit_key(array $conf, int $id): string
{
    return hash_hmac('sha256', "question:$id", $conf['code_admin']);
}

function list_json(array $q): ?string
{
    return $q['list'] ? json_encode($q['list'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) : null;
}

function room_code($v): string
{
    return is_string($v) ? strtoupper(substr(trim($v), 0, 4)) : '';
}

function gone(): never
{
    reply(200, ['unknown' => true]);
}

// Exécute $fn sur la room, verrouillée le temps de la transaction.
function with_room(PDO $db, string $code, callable $fn, ?string $hostToken = null)
{
    $db->beginTransaction();
    try {
        $row = query($db, 'SELECT * FROM qc_rooms WHERE code = ? FOR UPDATE', [$code])->fetch();
        if (!$row) throw new GameError('Cette room n\'existe pas ou a expiré.');
        if ($hostToken !== null && !hash_equals($row['host_hash'], hash('sha256', $hostToken))) throw new GameError('Réservé à l\'hôte de la room.');
        $g = new Game($db, $code, json_decode($row['state'], true));
        $g->tick();
        $version = (int) $row['version'];
        $out = $fn($g);
        if ($g->dirty) {
            query($db, 'UPDATE qc_rooms SET state = ?, version = ?, deadline = ? WHERE code = ?',
                [json_encode($g->s, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), ++$version, $g->deadline(), $code]);
        }
        $db->commit();
        return is_array($out) ? $out + ['v' => $version] : $out;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

function player_id(PDO $db, string $room, $token): ?int
{
    if (!is_string($token)) return null;
    $row = query($db, 'SELECT pid, last_seen FROM qc_players WHERE token = ? AND room = ?', [$token, $room])->fetch();
    if (!$row) return null;
    if (time() - $row['last_seen'] >= 3) query($db, 'UPDATE qc_players SET last_seen = ? WHERE token = ?', [time(), $token]);
    return (int) $row['pid'];
}

function need_player(PDO $db, string $room, $token): int
{
    return player_id($db, $room, $token) ?? throw new GameError('Joueur inconnu, rejoignez à nouveau la room.');
}

function handle(PDO $db, array $conf, string $action, array $b): array
{
    $room = room_code($b['room'] ?? '');
    $token = $b['token'] ?? null;
    $host = is_string($b['host'] ?? null) ? $b['host'] : '';

    switch ($action) {
        // ---------- Codes et questions ----------
        case 'check':
            return ['role' => role($db, $conf, $b['code'] ?? null), 'count' => (int) query($db, 'SELECT COUNT(*) FROM qc_questions')->fetchColumn()];

        case 'add':
            role($db, $conf, $b['code'] ?? null);
            $lines = clean_lines($b['questions'] ?? [], 50);
            if (!$lines) throw new GameError('Écrivez au moins une question.');
            $count = (int) query($db, 'SELECT COUNT(*) FROM qc_questions')->fetchColumn();
            if ($count + count($lines) > MAX_QUESTIONS) throw new GameError('Le pool est plein.');
            $author = clean_text($b['author'] ?? '', 21);
            $added = [];
            foreach (array_map(fn($l) => clean_question($l, $b), $lines) as $q) {
                if (query($db, 'INSERT IGNORE INTO qc_questions (text, author, list_values, list_count, created_at) VALUES (?, ?, ?, ?, ?)',
                    [$q['text'], $author, list_json($q), $q['listCount'], time()])->rowCount()) {
                    $id = (int) $db->lastInsertId();
                    $added[] = ['id' => $id, 'key' => edit_key($conf, $id)] + $q;
                }
            }
            return ['added' => $added, 'duplicates' => count($lines) - count($added), 'count' => $count + count($added)];

        case 'questions':
            if (role($db, $conf, $b['code'] ?? null) !== 'admin') throw new GameError('Réservé à l\'admin.');
            $rows = query($db, 'SELECT id, text, author, uses, likes, list_values, list_count AS listCount FROM qc_questions ORDER BY id DESC')->fetchAll();
            foreach ($rows as &$r) {
                $r['list'] = json_decode($r['list_values'] ?? '[]', true) ?: [];
                unset($r['list_values']);
            }
            unset($r);
            return ['questions' => $rows];

        case 'edit':
            $id = (int) ($b['id'] ?? 0);
            $key = is_string($b['key'] ?? null) ? $b['key'] : '';
            if (role($db, $conf, $b['code'] ?? null) !== 'admin' && !hash_equals(edit_key($conf, $id), $key)) throw new GameError('Vous ne pouvez corriger que vos questions.');
            $q = clean_question($b['text'] ?? '', $b);
            if (!query($db, 'SELECT 1 FROM qc_questions WHERE id = ?', [$id])->fetchColumn()) throw new GameError('Cette question n\'existe plus.');
            try {
                query($db, 'UPDATE qc_questions SET text = ?, list_values = ?, list_count = ? WHERE id = ?', [$q['text'], list_json($q), $q['listCount'], $id]);
            } catch (PDOException $e) {
                if (($e->errorInfo[1] ?? 0) === 1062) throw new GameError('Cette question est déjà dans le pool.');
                throw $e;
            }
            return $q;

        case 'delete':
            if (role($db, $conf, $b['code'] ?? null) !== 'admin') throw new GameError('Réservé à l\'admin.');
            query($db, 'DELETE FROM qc_questions WHERE id = ?', [(int) ($b['id'] ?? 0)]);
            return [];

        // ---------- Room ----------
        case 'create':
            role($db, $conf, $b['code'] ?? null);
            $old = time() - ROOM_LIFE;
            query($db, 'DELETE p FROM qc_players p LEFT JOIN qc_rooms r ON r.code = p.room WHERE r.code IS NULL OR r.created_at < ?', [$old]);
            query($db, 'DELETE FROM qc_rooms WHERE created_at < ?', [$old]);
            try { $cfg = clean_config($b['config'] ?? null); } catch (GameError) { $cfg = default_config(); }
            $hostToken = bin2hex(random_bytes(16));
            $letters = 'ABCDEFGHJKMNPQRSTUVWXYZ'; // sans I, L ni O, faciles à confondre
            $first = FIRST_CODES;
            shuffle($first);
            for ($try = 0; $try < 20 + count($first); $try++) {
                $code = $first[$try] ?? '';
                while (strlen($code) < 4) $code .= $letters[random_int(0, strlen($letters) - 1)];
                $ok = query($db, 'INSERT IGNORE INTO qc_rooms (code, host_hash, state, created_at) VALUES (?, ?, ?, ?)',
                    [$code, hash('sha256', $hostToken), json_encode(Game::newState($cfg), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), time()])->rowCount();
                if ($ok) return ['room' => $code, 'host' => $hostToken];
            }
            throw new GameError('Impossible de créer une room, réessayez.');

        case 'join':
            return with_room($db, $room, fn($g) => ['token' => $g->join($b['name'] ?? '')]);

        case 'poll':
            $pid = player_id($db, $room, $token);
            $row = query($db, 'SELECT version, deadline FROM qc_rooms WHERE code = ?', [$room])->fetch();
            if ($pid === null || !$row) gone();
            // Rien de neuf : réponse courte, sans verrou.
            if ((int) $row['version'] === ($b['v'] ?? null) && ($row['deadline'] === null || now_ms() < (int) $row['deadline'])) return ['same' => true];
            return with_room($db, $room, fn($g) => $g->playerView($pid));

        case 'screen':
            if (!query($db, 'SELECT 1 FROM qc_rooms WHERE code = ?', [$room])->fetchColumn()) gone();
            return with_room($db, $room, fn($g) => $g->screenView());

        case 'answer':
            $pid = need_player($db, $room, $token);
            return with_room($db, $room, function ($g) use ($pid, $b) { $g->answer($pid, $b['duel'] ?? null, $b['text'] ?? ''); return []; });

        case 'vote':
            $pid = need_player($db, $room, $token);
            return with_room($db, $room, function ($g) use ($pid, $b) { $g->vote($pid, $b['duel'] ?? null, $b['choice'] ?? null); return []; });

        case 'play':
            $pid = need_player($db, $room, $token);
            return with_room($db, $room, function ($g) use ($pid) { $g->play($pid); return []; });

        case 'like':
            $pid = need_player($db, $room, $token);
            return with_room($db, $room, function ($g) use ($pid, $b) { $g->like($pid, $b['duel'] ?? null, ($b['on'] ?? null) === true); return []; });

        // ---------- Hôte ----------
        case 'start':
            return with_room($db, $room, function ($g) { $g->start(); return []; }, $host);
        case 'next':
            // L'étape évite qu'un double clic saute un écran.
            return with_room($db, $room, function ($g) use ($b) {
                if ($g->s['phase'] !== 'lobby' && $g->s['step'] === ($b['step'] ?? null)) $g->next();
                return [];
            }, $host);
        case 'stop':
            return with_room($db, $room, function ($g) { $g->stop(); return []; }, $host);
        case 'kick':
            return with_room($db, $room, function ($g) use ($b) { $g->kick((int) ($b['id'] ?? 0)); return []; }, $host);
        case 'getconfig':
            return with_room($db, $room, fn($g) => ['config' => clean_config($g->s['cfg']), 'default' => default_config()], $host);
        case 'config':
            $cfg = clean_config($b['config'] ?? null);
            return with_room($db, $room, function ($g) use ($cfg) { $g->setConfig($cfg); return ['config' => $cfg]; }, $host);
    }
    reply(404, ['error' => 'Action inconnue.']);
}

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') reply(405, ['error' => 'POST attendu.']);
    if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 1000000) reply(413, ['error' => 'Requête trop grosse.']);
    if (!is_file(__DIR__ . '/config.php')) reply(500, ['error' => 'config.php est absent : copiez config.exemple.php et remplissez-le.']);
    $conf = require __DIR__ . '/config.php';
    foreach (['code_copains', 'code_admin'] as $k) {
        if (strlen((string) ($conf[$k] ?? '')) < 4 || $conf[$k][0] === '<') reply(500, ['error' => "Choisissez un $k d'au moins 4 caractères dans config.php."]);
    }
    $body = json_decode(file_get_contents('php://input') ?: '{}', true);
    $action = is_string($_GET['a'] ?? null) ? $_GET['a'] : '';
    $db = connect($conf);
    try {
        $out = handle($db, $conf, $action, is_array($body) ? $body : []);
    } catch (PDOException $e) {
        if (!in_array($e->getCode(), ['42S02', '42S22'], true)) throw $e; // table ou colonne absente : premier lancement ou mise à jour
        install($db);
        $out = handle($db, $conf, $action, is_array($body) ? $body : []);
    }
    reply(200, $out);
} catch (GameError $e) {
    reply(400, ['error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('Quipcopain : ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
    reply(500, ['error' => $e instanceof PDOException ? db_error($e) : 'Erreur du serveur.']);
}
