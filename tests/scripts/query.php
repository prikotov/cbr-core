<?php
/** Тесты scripts/query.php: read-only SQL, лимит и ошибки. */
declare(strict_types=1);
require_once __DIR__ . '/../lib.php';
require_once dirname(__DIR__, 2) . '/shared/CbrClient.php';

$root = dirname(__DIR__, 2);
$dir = testTmp('_query');
$db = $dir . '/map.sqlite';
$pdo = CbrClient::connect($db);
CbrClient::upsertPage($pdo, CbrClient::host() . '/a', 'А', 0, null, 'Тест', 'sitemap', null);
CbrClient::upsertPage($pdo, CbrClient::host() . '/b', 'Б', 0, null, 'Тест', 'sitemap', null);
$pdo = null;
$r = runPhp($root . '/scripts/query.php', ['--db', $db, '--sql', 'SELECT url, title FROM sitemap_pages ORDER BY url']);
$d = readJson($r['stdout']);
check($r['rc'] === 0 && ($d['n'] ?? 0) === 2 && ($d['columns'] ?? []) === ['url', 'title'], 'query: SELECT');
$r = runPhp($root . '/scripts/query.php', ['--db', $db, '--sql', 'SELECT url FROM sitemap_pages ORDER BY url', '--limit', '1']);
$d = readJson($r['stdout']);
check(($d['n'] ?? 0) === 1 && ($d['truncated'] ?? false), 'query: limit/truncated');
$r = runPhp($root . '/scripts/query.php', ['--db', $db, '--sql', 'SELECT url FROM sitemap_pages ORDER BY url LIMIT 1']);
$d = readJson($r['stdout']);
check(($d['n'] ?? 0) === 1 && !($d['truncated'] ?? true), 'query: явный LIMIT');
$r = runPhp($root . '/scripts/query.php', ['--db', $db, '--sql', 'DELETE FROM sitemap_pages']);
$d = readJson($r['stdout']);
check($r['rc'] === 1 && ($d['ok'] ?? true) === false, 'query: DELETE запрещён');
$r = runPhp($root . '/scripts/query.php', ['--db', $db, '--sql', 'WITH x AS (SELECT 1) DELETE FROM sitemap_pages']);
$d = readJson($r['stdout']);
check($r['rc'] === 1, 'query: WITH + DELETE запрещён');
$r = runPhp($root . '/scripts/query.php', ['--db', $db, '--sql', 'SELECT 1; SELECT 2']);
$d = readJson($r['stdout']);
check($r['rc'] === 1, 'query: несколько операторов запрещены');
$r = runPhp($root . '/scripts/query.php', ['--db', $dir . '/missing.sqlite', '--sql', 'SELECT 1']);
$d = readJson($r['stdout']);
check($r['rc'] === 1 && str_contains((string)($d['error'] ?? ''), 'карта не создана'), 'query: отсутствующая карта');
rmrf($dir);
testFinish('scripts/query');
