<?php
// Réglages d'une room : valeurs d'origine et contrôle des valeurs reçues.

class GameError extends Exception {}

function clean_text($v, int $max): string
{
    if (!is_scalar($v)) return '';
    $v = mb_scrub((string) $v, 'UTF-8');
    return mb_substr(trim(preg_replace('/\s+/u', ' ', $v)), 0, $max);
}

// Comme clean_text, mais garde les retours à la ligne : sans ligne vide, 5 lignes au maximum.
function clean_multiline($v, int $max): string
{
    if (!is_scalar($v)) return '';
    $lines = array_map(fn($l) => clean_text($l, $max), preg_split('/\r\n|\r|\n/', (string) $v));
    $lines = array_values(array_filter($lines, fn($l) => $l !== ''));
    if (count($lines) > 5) $lines = array_merge(array_slice($lines, 0, 4), [implode(' ', array_slice($lines, 4))]);
    return rtrim(mb_substr(implode("\n", $lines), 0, $max));
}

function clean_lines($v, int $maxLines, int $maxLength = 200): array
{
    $out = [];
    foreach (is_array($v) ? $v : [] as $q) {
        $q = clean_text($q, $maxLength);
        if ($q !== '') $out[$q] = $q;
    }
    return array_slice(array_values($out), 0, $maxLines);
}

// Question du pool. Si elle contient {liste}, $b['list'] donne les valeurs et $b['listCount'] combien en afficher.
function clean_question($text, array $b): array
{
    $text = clean_text($text, 200);
    if ($text === '') throw new GameError('La question ne peut pas être vide.');
    if (!preg_match('/\{liste\}/iu', $text)) return ['text' => $text, 'list' => [], 'listCount' => 0];
    $list = clean_lines($b['list'] ?? [], 50, 80);
    if (count($list) < 2) throw new GameError('Donnez au moins 2 valeurs à la liste.');
    $max = min(5, count($list));
    $count = filter_var($b['listCount'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $max]]);
    if ($count === false) throw new GameError("Nombre de valeurs à afficher : entre 1 et $max.");
    return ['text' => $text, 'list' => $list, 'listCount' => $count];
}

function default_config(): array
{
    return clean_config([
        'introTime' => 6, 'scoreTime' => 10,
        'rounds' => [
            ['type' => 'duel', 'name' => 'Échauffement', 'announcement' => 'Deux questions chacun. Soyez drôles, ou au moins rapides.', 'points' => 1000, 'bonus' => 250, 'answerTime' => 90, 'voteTime' => 20, 'revealTime' => 9, 'questions' => []],
            ['type' => 'duel', 'name' => 'Ça se corse', 'announcement' => 'Les points sont doublés !', 'points' => 2000, 'bonus' => 500, 'answerTime' => 75, 'voteTime' => 20, 'revealTime' => 9, 'questions' => []],
            ['type' => 'finale', 'name' => 'La finale', 'announcement' => 'Une seule question, tout le monde répond. Tout peut basculer.', 'points' => 5000, 'bonus' => 1000, 'answerTime' => 60, 'voteTime' => 30, 'revealTime' => 15, 'questions' => []],
        ],
    ]);
}

function clean_config($c): array
{
    $int = function ($v, int $max, string $label): int {
        $n = is_scalar($v) ? filter_var($v, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => $max]]) : false;
        if ($n === false) throw new GameError("$label : entrez un nombre entier entre 0 et $max.");
        return $n;
    };
    $rounds = is_array($c) && is_array($c['rounds'] ?? null) ? array_values($c['rounds']) : [];
    if (!$rounds) throw new GameError('Il faut au moins une manche.');
    if (count($rounds) > 10) throw new GameError('10 manches au maximum.');
    $out = [
        'introTime' => $int($c['introTime'] ?? null, 600, 'Annonce de manche'),
        'scoreTime' => $int($c['scoreTime'] ?? null, 600, 'Classement'),
        'rounds' => [],
    ];
    foreach ($rounds as $i => $r) {
        $n = 'Manche ' . ($i + 1);
        if (!is_array($r)) throw new GameError("$n : réglages illisibles.");
        if (preg_grep('/\{liste\}/iu', clean_lines($r['questions'] ?? [], 200))) throw new GameError("$n : {liste} ne marche que dans le pool commun.");
        $out['rounds'][] = [
            'type' => in_array($r['type'] ?? '', ['trio', 'medley', 'finale'], true) ? $r['type'] : 'duel',
            'name' => clean_text($r['name'] ?? '', 40) ?: $n,
            'announcement' => clean_text($r['announcement'] ?? '', 200),
            'blankVote' => (bool) ($r['blankVote'] ?? true), // sans effet en finale
            'quests' => (bool) ($r['quests'] ?? true), // quêtes cachées
            'points' => $int($r['points'] ?? null, 100000, "$n, points"),
            'bonus' => $int($r['bonus'] ?? null, 100000, "$n, bonus"),
            'answerTime' => $int($r['answerTime'] ?? null, 1800, "$n, temps de réponse"),
            'voteTime' => $int($r['voteTime'] ?? null, 1800, "$n, temps de vote"),
            // Avant, cette durée était commune à toutes les manches.
            'revealTime' => $int($r['revealTime'] ?? $c['revealTime'] ?? null, 600, "$n, affichage du résultat"),
            'questions' => clean_lines($r['questions'] ?? [], 200),
        ];
    }
    return $out;
}
