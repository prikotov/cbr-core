<?php
/** Тесты shared/CbrClient.php: чистые функции, схема и идемпотентные апсерты. */
declare(strict_types=1);
require_once __DIR__ . '/../lib.php';
require_once dirname(__DIR__, 2) . '/shared/CbrClient.php';

check(CbrClient::cleanText('  Цели&nbsp;и&#160;принципы  ') === 'Цели и принципы', 'cleanText: сущности и пробелы');
check(CbrClient::cleanText('<b>А</b><i>Б</i>') === 'АБ', 'cleanText: теги');
check(CbrClient::normUrl('/n1') === CbrClient::host() . '/n1', 'normUrl: относительный');
check(CbrClient::normUrl('https://example.com/a') === 'https://example.com/a', 'normUrl: абсолютный');
check(CbrClient::materialKind('/Collection/Collection/File/1/a.PDF') === 'pdf', 'materialKind: коллекция');
check(CbrClient::materialKind('/Content/Document/File/2/a.xlsx') === 'xlsx', 'materialKind: документ');
check(CbrClient::materialKind('/vfs/statistics/a.xls') === 'xls', 'materialKind: vfs');
check(CbrClient::materialKind('/statistics/idkp_br/') === null, 'materialKind: страница');
check(CbrClient::materialKind('/Collection/Collection/File/1/a') === 'file', 'materialKind: без расширения');
check(CbrClient::filePeriod('charts_ORFR_2023-12.xlsx') === 202312, 'filePeriod: старый формат');
check(CbrClient::filePeriod('ORFR_2025-10.xlsx') === 202510, 'filePeriod: новый формат');
check(CbrClient::filePeriod('ORFR_2025-12_2026-01.xlsx') === 202512, 'filePeriod: объединённый выпуск');

$rules = ['/search/', '/Content/SaveToPdf/Page*'];
check(!CbrClient::allowed('/search/', $rules), 'robots: /search запрещён');
check(!CbrClient::allowed('/search/?Text=x', $rules), 'robots: query тоже запрещён');
check(!CbrClient::allowed('/Content/SaveToPdf/Page123', $rules), 'robots: wildcard');
check(CbrClient::allowed('/statistics/', $rules), 'robots: разрешённый путь');

[$pos, $opt] = CbrClient::argv(['x', '--query', 'ликвидность', '--crawl', '--max-pages', '3'], ['crawl']);
check($pos === [] && $opt['query'] === 'ликвидность' && $opt['crawl'] === true && $opt['max-pages'] === '3', 'argv');
check(CbrClient::optInt([], 'max-pages', 1, 80) === 80, 'optInt: default');
$bad = runProc(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('require ' . var_export(dirname(__DIR__, 2) . '/shared/CbrClient.php', true) . '; CbrClient::optInt(["x" => "abc"], "x", 1);'));
check($bad['rc'] === 1 && str_contains($bad['stdout'], '"ok": false'), 'optInt: неверный ввод — JSON и код 1');

$dir = testTmp('_client');
$db = $dir . '/map.sqlite';
$pdo = CbrClient::connect($db);
check($pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='index' AND name='idx_pages_lower'")->fetchColumn() == 1, 'schema: индекс страниц');
check(CbrClient::upsertPage($pdo, CbrClient::host() . '/a', 'Первый', 1, null, 'Раздел', 'sitemap', null, true), 'upsertPage: новая');
check(!CbrClient::upsertPage($pdo, strtolower(CbrClient::host() . '/a'), '', null, null, null, 'search', 'q'), 'upsertPage: дедупликация LOWER(url)');
$row = $pdo->query('SELECT title, depth, section, discovered_via FROM sitemap_pages')->fetch(PDO::FETCH_ASSOC);
check($row['title'] === 'Первый' && $row['depth'] === 1 && $row['section'] === 'Раздел' && $row['discovered_via'] === 'q', 'upsertPage: title/иерархия не затираются');
check(CbrClient::upsertPage($pdo, CbrClient::host() . '/a', 'Новый', 2, '/p', 'Новый раздел', 'crawl', null, true) === false, 'upsertPage: обновление');
$row = $pdo->query('SELECT title, depth, parent_url, section FROM sitemap_pages')->fetch(PDO::FETCH_ASSOC);
check($row['title'] === 'Новый' && $row['depth'] === 2 && $row['parent_url'] === '/p' && $row['section'] === 'Новый раздел', 'upsertPage: hierarchy=true');
check(CbrClient::upsertMaterial($pdo, CbrClient::host() . '/Collection/Collection/File/1/a.pdf', 'PDF', 'source'), 'upsertMaterial: новый');
check(!CbrClient::upsertMaterial($pdo, strtolower(CbrClient::host() . '/Collection/Collection/File/1/a.pdf'), 'Другой', 'source2'), 'upsertMaterial: дедупликация');
$row = $pdo->query('SELECT kind, title FROM materials')->fetch(PDO::FETCH_ASSOC);
check($row['kind'] === 'pdf' && $row['title'] === 'Другой', 'upsertMaterial: kind и title');
$pdo = null;
$ro = CbrClient::connectReadonly($db);
check($ro->query('SELECT COUNT(*) FROM sitemap_pages')->fetchColumn() == 1, 'connectReadonly: чтение');
$ro = null;
$missing = runProc(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('require ' . var_export(dirname(__DIR__, 2) . '/shared/CbrClient.php', true) . '; CbrClient::connectReadonly("/tmp/cbr-no-such-map.sqlite");'));
check($missing['rc'] === 255 || $missing['rc'] === 1, 'connectReadonly: отсутствующая база не создаётся');
rmrf($dir);
testFinish('shared/cbrclient');
