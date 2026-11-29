<?php
/** Тесты scripts/orfr.php: releases/fetch/sheets/read/flows на фикстурах. */
declare(strict_types=1);
require_once __DIR__ . '/../lib.php';

$root = dirname(__DIR__, 2);
$dir = testTmp('_orfr');
$db = $dir . '/map.sqlite';
$downloads = $dir . '/downloads';
$server = startFixtureServer();
$env = fixtureEnv($server['url']);
try {
    $r = runPhp($root . '/scripts/map.php', ['--db', $db], $env);
    check($r['rc'] === 0, 'orfr: подготовка карты');
    $r = runPhp($root . '/scripts/orfr.php', ['releases', '--year', '2026', '--with-xlsx', '--db', $db], $env);
    $d = readJson($r['stdout']);
    check($r['rc'] === 0 && ($d['ok'] ?? false) && ($d['n'] ?? 0) > 0, 'orfr releases');
    $oct = array_values(array_filter($d['releases'], fn($x) => $x['period'] === '2026-Октябрь'));
    check(($d['releases'][0]['month'] ?? 0) === 12 && ($oct[0]['month'] ?? 0) === 10, 'orfr releases: месяц и сортировка');
    $r = runPhp($root . '/scripts/orfr.php', ['fetch', '2026-10', '--dir', $downloads, '--db', $db], $env);
    $d = readJson($r['stdout']);
    check($r['rc'] === 0 && count($d['files'] ?? []) === 2 && is_file($downloads . '/ORFR_2026-10.xlsx') && is_file($downloads . '/ORFR_2026-10.pdf'), 'orfr fetch: xlsx и pdf');
    $r = runPhp($root . '/scripts/orfr.php', ['sheets', $downloads . '/ORFR_2026-10.xlsx', '--save', '--db', $db], $env);
    $d = readJson($r['stdout']);
    check($r['rc'] === 0 && ($d['n'] ?? 0) === 1 && ($d['saved'] ?? false), 'orfr sheets --save');
    $r = runPhp($root . '/scripts/orfr.php', ['read', $downloads . '/ORFR_2026-10.xlsx', '--sheet', 'Потоки'], $env);
    $d = readJson($r['stdout']);
    check($r['rc'] === 0 && ($d['n_rows'] ?? 0) === 6 && ($d['rows'][2][0] ?? '') === '2023-01-01', 'orfr read: даты ISO');
    $out = $dir . '/sheet.json';
    $r = runPhp($root . '/scripts/orfr.php', ['read', $downloads . '/ORFR_2026-10.xlsx', '--sheet', 'Потоки', '--out', $out], $env);
    $d = readJson($r['stdout']);
    check($r['rc'] === 0 && ($d['out'] ?? '') === $out && is_file($out), 'orfr read --out');
    $csv = $dir . '/flows.csv';
    $r = runPhp($root . '/scripts/orfr.php', ['flows', '--from', '2023-01', '--to', '2023-03', '--dir', $downloads, '--out', $csv, '--db', $db], $env);
    $d = readJson($r['stdout']);
    check($r['rc'] === 0 && ($d['months'] ?? 0) === 3 && is_file($csv), 'orfr flows: 3 месяца');
    $lines = file($csv, FILE_IGNORE_NEW_LINES);
    $head = str_getcsv($lines[0] ?? '', ',', '"', '');
    check($head === ['month', 'НФО', 'Физические лица'], 'orfr flows: заголовок CSV');
    $first = str_getcsv($lines[1] ?? '', ',', '"', '');
    check(count($lines) === 4 && ($first[0] ?? '') === '2023-01' && ($first[1] ?? '') === '2' && ($first[2] ?? '') === '1.5', 'orfr flows: значения');
    $r = runPhp($root . '/scripts/orfr.php', ['read', $downloads . '/ORFR_2026-10.xlsx', '--sheet', 'нет такого'], $env);
    $d = readJson($r['stdout']);
    check($r['rc'] === 1 && ($d['ok'] ?? true) === false && isset($d['candidates']), 'orfr read: неоднозначный/отсутствующий лист');
    $r = runPhp($root . '/scripts/orfr.php', ['fetch', '1900-01', '--dir', $downloads, '--db', $db], $env);
    $d = readJson($r['stdout']);
    check($r['rc'] === 1 && ($d['ok'] ?? true) === false, 'orfr fetch: неизвестный период');
} finally {
    stopFixtureServer($server);
    rmrf($dir);
}
testFinish('scripts/orfr');
