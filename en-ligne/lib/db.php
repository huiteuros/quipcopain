<?php
// Connexion et création des tables (préfixe qc_, pour pouvoir partager une base existante).

function connect(array $c): PDO
{
    $dsn = "mysql:host={$c['db_host']};port=" . ($c['db_port'] ?? 3306) . ";dbname={$c['db_name']};charset=utf8mb4";
    return new PDO($dsn, $c['db_user'], $c['db_pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
}

function query(PDO $db, string $sql, array $args = []): PDOStatement
{
    $st = $db->prepare($sql);
    $st->execute($args);
    return $st;
}

function install(PDO $db): void
{
    $opt = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $db->exec("CREATE TABLE IF NOT EXISTS qc_rooms (
        code CHAR(4) NOT NULL PRIMARY KEY,
        host_hash CHAR(64) NOT NULL,
        state MEDIUMTEXT NOT NULL,
        version INT UNSIGNED NOT NULL DEFAULT 1,
        deadline BIGINT UNSIGNED NULL,
        created_at INT UNSIGNED NOT NULL) $opt");
    $db->exec("CREATE TABLE IF NOT EXISTS qc_players (
        token CHAR(32) NOT NULL PRIMARY KEY,
        room CHAR(4) NOT NULL,
        pid INT UNSIGNED NOT NULL,
        last_seen INT UNSIGNED NOT NULL,
        KEY room (room)) $opt");
    $db->exec("CREATE TABLE IF NOT EXISTS qc_failures (
        minute INT UNSIGNED NOT NULL PRIMARY KEY,
        n INT UNSIGNED NOT NULL) $opt");
    $db->exec("CREATE TABLE IF NOT EXISTS qc_questions (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        text VARCHAR(200) NOT NULL,
        author VARCHAR(21) NOT NULL DEFAULT '',
        uses INT UNSIGNED NOT NULL DEFAULT 0,
        likes INT UNSIGNED NOT NULL DEFAULT 0,
        last_used INT UNSIGNED NOT NULL DEFAULT 0,
        list_values TEXT NULL,
        list_count TINYINT UNSIGNED NOT NULL DEFAULT 0,
        created_at INT UNSIGNED NOT NULL,
        UNIQUE KEY text (text)) $opt");
    upgrade($db);
    if (!query($db, 'SELECT COUNT(*) FROM qc_questions')->fetchColumn()) {
        foreach (file(__DIR__ . '/questions-depart.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $q) {
            query($db, 'INSERT IGNORE INTO qc_questions (text, created_at) VALUES (?, ?)', [trim($q), time()]);
        }
    }
}

// Met à niveau une table créée par une version précédente, sans toucher aux questions.
function upgrade(PDO $db): void
{
    $have = array_column($db->query('SHOW COLUMNS FROM qc_questions')->fetchAll(), 'Type', 'Field');
    $add = [
        'likes' => 'INT UNSIGNED NOT NULL DEFAULT 0',
        'last_used' => 'INT UNSIGNED NOT NULL DEFAULT 0',
        'list_values' => 'TEXT NULL',
        'list_count' => 'TINYINT UNSIGNED NOT NULL DEFAULT 0',
    ];
    foreach ($add as $name => $type) {
        if (isset($have[$name])) continue;
        try { $db->exec("ALTER TABLE qc_questions ADD COLUMN $name $type"); }
        catch (PDOException $e) { if ($e->getCode() !== '42S21') throw $e; } // ajoutée au même instant par une autre requête
    }
    if (strtolower($have['author']) === 'varchar(16)') $db->exec("ALTER TABLE qc_questions MODIFY author VARCHAR(21) NOT NULL DEFAULT ''");
}
