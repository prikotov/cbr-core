<?php
/** Тесты scripts/dataservice.php: справочники, data/dataEx, метаданные и валидация. */
declare(strict_types=1);
require_once __DIR__ . '/../lib.php';

$root = dirname(__DIR__, 2);
$dir = testTmp('_dataservice');
$db = $dir . '/map.sqlite';
$server = startFixtureServer();
$env = fixtureEnv($server['url']);
try {
    $r = runPhp($root . '/scripts/dataservice.php', ['publications', '--db', $db], $env);
    $d = readJson($r['stdout']);
    check($r['rc'] === 0 && ($d['n'] ?? 0) === 35 && is_array($d['data'] ?? null), 'dataservice publications');
    $r = runPhp($root . '/scripts/dataservice.php', ['datasets', '--pub', '14', '--db', $db], $env);
    $d = readJson($r['stdout']);
    check($r['rc'] === 0 && ($d['data'][0]['id'] ?? 0) === 25, 'dataservice datasets');
    $r = runPhp($root . '/scripts/dataservice.php', ['measures', '--dataset', '25', '--db', $db], $env);
    $d = readJson($r['stdout']);
    check($r['rc'] === 0 && ($d['data']['measure'][0]['name'] ?? '') === 'В рублях', 'dataservice measures');
    $r = runPhp($root . '/scripts/dataservice.php', ['years', '--dataset', '25', '--db', $db], $env);
    $d = readJson($r['stdout']);
    check(($d['data'][0]['FromYear'] ?? 0) === 2014, 'dataservice years');
    $r = runPhp($root . '/scripts/dataservice.php', ['description', '--dataset', '25', '--db', $db], $env);
    $d = readJson($r['stdout']);
    check(str_contains((string)($d['data'][0]['description'] ?? ''), 'Методика'), 'dataservice description');
    $r = runPhp($root . '/scripts/dataservice.php', ['data', '--pub', '14', '--dataset', '25', '--y1', '2025', '--y2', '2026', '--db', $db], $env);
    $d = readJson($r['stdout']);
    check($r['rc'] === 0 && ($d['n'] ?? -1) === 0 && ($d['meta']['headerData'][0]['elname'] ?? '') === 'До 30 дней', 'dataservice data: пустой RawData и meta');
    check(str_contains((string)($d['note'] ?? ''), 'dataex'), 'dataservice data: подсказка dataEx');
    $r = runPhp($root . '/scripts/dataservice.php', ['dataex', '--pub', '14', '--y1', '2025', '--y2', '2026', '--i-ids', '25', '--db', $db], $env);
    $d = readJson($r['stdout']);
    check($r['rc'] === 0 && ($d['n'] ?? 0) === 2 && ($d['rows'][0]['value'] ?? 0) === 7.37, 'dataservice dataEx');
    check(str_contains((string)($d['url'] ?? ''), 'i_ids=25') && !str_contains((string)($d['url'] ?? ''), 'i-ids'), 'dataservice dataEx: CLI --i-ids → API i_ids');
    $out = $dir . '/data.json';
    $r = runPhp($root . '/scripts/dataservice.php', ['dataex', '--pub', '14', '--y1', '2025', '--y2', '2026', '--out', $out, '--db', $db], $env);
    $d = readJson($r['stdout']);
    check($r['rc'] === 0 && ($d['out'] ?? '') === $out && count($d['head'] ?? []) === 2 && is_file($out), 'dataservice --out');
    $r = runPhp($root . '/scripts/dataservice.php', ['datasets', '--db', $db], $env);
    $d = readJson($r['stdout']);
    check($r['rc'] === 1 && str_contains((string)($d['error'] ?? ''), '--pub'), 'dataservice: обязательный pub');
    $r = runPhp($root . '/scripts/dataservice.php', ['data', '--pub', '14', '--dataset', '25', '--y1', '2026', '--y2', '2024', '--db', $db], $env);
    $d = readJson($r['stdout']);
    check($r['rc'] === 1 && str_contains((string)($d['error'] ?? ''), '--y1'), 'dataservice: y1 > y2');
    $r = runPhp($root . '/scripts/dataservice.php', ['datasets', '--pub', 'abc', '--db', $db], $env);
    $d = readJson($r['stdout']);
    check($r['rc'] === 1 && str_contains((string)($d['error'] ?? ''), 'числовой ID'), 'dataservice: нечисловой ID');
} finally {
    stopFixtureServer($server);
    rmrf($dir);
}
testFinish('scripts/dataservice');
