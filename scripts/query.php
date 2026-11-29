<?php
/**
 * cbr-core / query — чтение SQLite-карты сайта: один оператор SELECT/WITH, JSON-строки.
 *
 *   php scripts/query.php --sql "SELECT url, title FROM materials WHERE title LIKE '%ликвидн%'" [--limit N] [--db PATH]
 *
 * Соединение только для чтения. --limit (по умолчанию 200, 0 — без лимита) дописывается
 * к запросу без LIMIT; если строк больше лимита — truncated: true. Схема и примеры —
 * references/map.md. stdout — JSON. Код выхода 0/1.
 */
declare(strict_types=1);

require dirname(__DIR__) . '/shared/CbrClient.php';

$usage = 'php scripts/query.php --sql "SELECT …" [--limit N] [--db PATH]';
[$pos, $opt] = CbrClient::argv($argv);
$sql = CbrClient::requireOpt($opt, 'sql', $usage);
$limit = CbrClient::optInt($opt, 'limit', 0, 200);
$clean = trim((string)preg_replace('~--[^\n]*~', ' ', $sql), " \t\r\n;");
if (preg_match('~^(SELECT|WITH)\b~i', $clean) !== 1) {
    CbrClient::fail('только один оператор SELECT или WITH', ['usage' => $usage]);
}
// WITH может скрывать DELETE/UPDATE после CTE: запрещаем пишущие операторы явно.
if (preg_match('~\b(INSERT|UPDATE|DELETE|DROP|ALTER|CREATE|REPLACE|ATTACH|DETACH|PRAGMA|VACUUM|REINDEX)\b~i', $clean) === 1) {
    CbrClient::fail('разрешены только читающие SELECT/WITH', ['usage' => $usage]);
}
if (preg_match('~;\s*\S~', $clean) === 1) {
    CbrClient::fail('один оператор на запрос', ['usage' => $usage]);
}
$dbOpt = CbrClient::optString($opt, 'db');
try {
    $pdo = CbrClient::connectReadonly($dbOpt);
} catch (RuntimeException $e) {
    CbrClient::fail($e->getMessage());
}
if ($limit > 0 && preg_match('~\bLIMIT\b~i', $clean) !== 1) {
    $sql .= ' LIMIT ' . ($limit + 1);
}
try {
    $st = $pdo->query($sql);
} catch (PDOException $e) {
    CbrClient::fail('SQL: ' . $e->getMessage(), ['usage' => $usage]);
}
$rows = $st->fetchAll(PDO::FETCH_ASSOC);
$truncated = $limit > 0 && count($rows) > $limit;
if ($truncated) {
    array_pop($rows);
}
$columns = [];
foreach (array_keys($rows[0] ?? []) as $k) {
    $columns[] = (string)$k;
}
if ($columns === []) {
    for ($i = 0; $i < $st->columnCount(); $i++) {
        $columns[] = (string)$st->getColumnMeta($i)['name'];
    }
}
CbrClient::emit([
    'ok' => true,
    'db' => realpath($dbOpt ?? CbrClient::DB_DEFAULT),
    'n' => count($rows),
    'columns' => $columns,
    'rows' => $rows,
    'truncated' => $truncated,
    'limit' => $limit,
]);
