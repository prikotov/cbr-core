<?php
/** Тесты scripts/search.php: выдача, подсказки, материалы и ошибки ввода. */
declare(strict_types=1);
require_once __DIR__ . '/../lib.php';

$root = dirname(__DIR__, 2);
$dir = testTmp('_search');
$db = $dir . '/map.sqlite';
$server = startFixtureServer();
$env = fixtureEnv($server['url']);
try {
    $r = runPhp($root . '/scripts/search.php', ['--db', $db, '--query', 'ликвидность', '--suggest', 'обзор рисков'], $env);
    $d = readJson($r['stdout']);
    check($r['rc'] === 0 && ($d['ok'] ?? false), 'search: запрос и suggest');
    check(($d['total'] ?? 0) === 4193 && count($d['results'] ?? []) === 10, 'search: 10 результатов и total');
    check(($d['suggest']['phrases'] ?? []) === ['обзор рисков финансовых рынков', 'обзор рисков', 'обзор рисков финансовой стабильности'], 'search: suggest');
    check(($d['new'] ?? 0) === 10, 'search: находки в карту');
    $ranks = array_column($d['results'], 'rank');
    check($ranks === range(1, 10), 'search: rank');
    $file = $d['results'][8];
    check($file['kind'] === 'xlsx' && str_contains($file['url'], '/vfs/') && str_contains($file['title'], 'ликвидность'), 'search: файл vfs распознан');
    $pdo = new PDO('sqlite:' . $db);
    check((int)$pdo->query('SELECT COUNT(*) FROM materials')->fetchColumn() === 2, 'search: два файла в materials');
    check((int)$pdo->query('SELECT COUNT(*) FROM sitemap_pages')->fetchColumn() === 8, 'search: страницы в карте');
    $pdo = null;
    $r2 = runPhp($root . '/scripts/search.php', ['--db', $db, '--query', 'ликвидность'], $env);
    $d2 = readJson($r2['stdout']);
    check(($d2['new'] ?? -1) === 0, 'search: повторная выдача не плодит дубли');
    $r3 = runPhp($root . '/scripts/search.php', ['--db', $db], $env);
    $d3 = readJson($r3['stdout']);
    check($r3['rc'] === 1 && ($d3['ok'] ?? true) === false, 'search: нет query/suggest — отказ');
    $r4 = runPhp($root . '/scripts/search.php', ['--db', $db, '--query', 'x', '--page', 'abc'], $env);
    $d4 = readJson($r4['stdout']);
    check($r4['rc'] === 1 && str_contains((string)($d4['error'] ?? ''), '--page'), 'search: неверная страница');
} finally {
    stopFixtureServer($server);
    rmrf($dir);
}
testFinish('scripts/search');
