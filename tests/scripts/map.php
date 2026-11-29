<?php
/** Тесты scripts/map.php на локальном сервере фикстур, без cbr.ru. */
declare(strict_types=1);
require_once __DIR__ . '/../lib.php';

$root = dirname(__DIR__, 2);
$dir = testTmp('_map');
$db = $dir . '/map.sqlite';
$server = startFixtureServer();
$env = fixtureEnv($server['url']);
try {
    $r = runPhp($root . '/scripts/map.php', ['--db', $db], $env);
    $d = readJson($r['stdout']);
    check($r['rc'] === 0 && ($d['ok'] ?? false), 'map: базовый запуск');
    check(($d['sitemap']['blocks'] ?? 0) === 24 && ($d['sitemap']['links'] ?? 0) === 460, 'map: sitemap разобран');
    check(($d['orfr']['releases'] ?? 0) === 94 && ($d['orfr']['xlsx'] ?? 0) === 41, 'map: индекс ОРФР');
    check(($d['orfr']['pages_fetched'] ?? 0) === 8, 'map: страницы свежих выпусков');
    check(($d['counts']['sitemap_pages'] ?? 0) === 444, 'map: уникальные страницы');
    check(($d['counts']['orfr_sheets'] ?? 0) === 554 && ($d['counts']['series'] ?? 0) === 9, 'map: seed из assets');
    check(($d['api_endpoints'] ?? 0) === 16, 'map: API-спека и статические эндпоинты');
    $pdo = new PDO('sqlite:' . $db);
    $row = $pdo->query("SELECT title, depth, parent_url, section FROM sitemap_pages WHERE url LIKE '%/dkp/objective_and_principles/'")->fetch(PDO::FETCH_ASSOC);
    check($row['title'] === 'Цели и принципы денежно-кредитной политики' && $row['depth'] === 1 && str_ends_with((string)$row['parent_url'], '/dkp/') && $row['section'] === 'Денежно-кредитная политика', 'map: сущности и иерархия');
    $row = $pdo->query("SELECT pdf_url FROM orfr_releases WHERE period_key='2026-Октябрь'")->fetch(PDO::FETCH_ASSOC);
    check(str_ends_with((string)$row['pdf_url'], '/62503/ORFR_2026-10.pdf'), 'map: PDF со страницы выпуска, не первая ссылка списка');
    $r2 = runPhp($root . '/scripts/map.php', ['--db', $db], $env);
    $d2 = readJson($r2['stdout']);
    check($r2['rc'] === 0 && ($d2['orfr']['pages_fetched'] ?? -1) === 0 && ($d2['orfr']['new'] ?? -1) === 0, 'map: повтор идемпотентен');
    $pdo = null;

    $r3 = runPhp($root . '/scripts/map.php', ['--db', $dir . '/crawl.sqlite', '--crawl', '--max-pages', '2', '--seeds', '/development/'], $env);
    $d3 = readJson($r3['stdout']);
    check($r3['rc'] === 0 && ($d3['crawl']['fetched'] ?? 0) === 2, 'map: crawl с max-pages');
    check(($d3['crawl']['new_materials'] ?? 0) >= 2, 'map: crawl находит vfs и Collection');
    $pdo = new PDO('sqlite:' . $dir . '/crawl.sqlite');
    check((int)$pdo->query("SELECT COUNT(*) FROM sitemap_pages WHERE url LIKE '%/search/%'")->fetchColumn() === 0, 'map: crawl не ходит в /search/');
    $pdo = null;

    $xlsxDir = $dir . '/downloads';
    makeXlsxFixture($xlsxDir . '/ORFR_2023-01.xlsx');
    $r4 = runPhp($root . '/scripts/map.php', ['--db', $dir . '/scan.sqlite', '--scan-dir', $xlsxDir], $env);
    $d4 = readJson($r4['stdout']);
    check($r4['rc'] === 0 && ($d4['scan']['files'] ?? 0) === 1 && ($d4['scan']['sheets'] ?? 0) === 1, 'map: scan-dir');
    $r5 = runPhp($root . '/scripts/map.php', ['--db', $dir . '/bad.sqlite', '--max-pages', 'abc'], $env);
    $d5 = readJson($r5['stdout']);
    check($r5['rc'] === 1 && ($d5['ok'] ?? true) === false && str_contains((string)($d5['error'] ?? ''), '--max-pages'), 'map: ошибка ввода — JSON и код 1');
} finally {
    stopFixtureServer($server);
    rmrf($dir);
}
testFinish('scripts/map');
