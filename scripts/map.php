<?php
/**
 * cbr-core / map — обновление SQLite-карты сайта Банка России.
 *
 *   php scripts/map.php [--crawl] [--max-pages N] [--seeds "/a/,/b/"] [--scan-dir DIR] [--db PATH]
 *
 * Источники: HTML-карта /sitemap (блоки разделов со ссылками), индекс выпусков ОРФР
 * (/analytics/finstab/orfr/: виджеты PDF и XLSX; для свежих выпусков — страница выпуска
 * с кнопкой «Скачать»), ряды и API-спека из assets/. Флаги: --crawl — обойти разделы-сиды
 * (robots-aware, пауза 0.7 с), --scan-dir — инвентаризация листов скачанных xlsx.
 * stdout — JSON-отчёт, прогресс — в stderr. Код выхода 0/1.
 */
declare(strict_types=1);

require dirname(__DIR__) . '/shared/CbrClient.php';
require dirname(__DIR__) . '/shared/CbrXlsx.php';

/** Карта сайта: блоки разделов → ссылки. @return list<array{section:string,url:?string,items:list<array{0:string,1:string,2:int,3:?string}>}> */
function parseSitemap(string $body): array
{
    if (preg_match('~<main id="content">(.*?)</main>~s', $body, $m) === 1) {
        $body = $m[1];
    }
    $blocks = [];
    $parts = preg_split('~<div class="map_block">~', $body, -1, PREG_SPLIT_NO_EMPTY);
    foreach (array_slice($parts, 1) as $block) {
        $section = null;
        $url = null;
        if (preg_match('~<h3 class="map_block_title">(.*?)</h3>~s', $block, $h) === 1) {
            if (preg_match('~<a[^>]*\bhref="([^"]+)"[^>]*>(.*?)</a>~s', $h[1], $a) === 1) {
                $url = html_entity_decode($a[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $section = CbrClient::cleanText($a[2]);
            } else {
                $section = CbrClient::cleanText($h[1]);
            }
        }
        $items = [];
        $stack = []; // 'ul' | ['url' => ?string]
        if (preg_match_all('~<ul\b|</ul\b[^>]*>|<li\b|</li\b[^>]*>|<a\b[^>]*\bhref="([^"]*)"[^>]*>(.*?)</a>~s', $block, $m, PREG_SET_ORDER) > 0) {
            foreach ($m as $t) {
                $tok = $t[0];
                if (str_starts_with($tok, '<ul')) {
                    $stack[] = 'ul';
                } elseif (str_starts_with($tok, '</ul')) {
                    while ($stack !== [] && array_pop($stack) !== 'ul') {
                    }
                } elseif (str_starts_with($tok, '<li')) {
                    $stack[] = ['url' => null];
                } elseif (str_starts_with($tok, '</li')) {
                    while ($stack !== [] && end($stack) !== 'ul') {
                        array_pop($stack);
                    }
                } else {
                    $href = explode('#', html_entity_decode($t[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'), 2)[0];
                    if ($href === '' || stripos($href, 'javascript:') === 0 || $stack === []) {
                        continue;
                    }
                    $depth = 0;
                    $parent = null;
                    for ($i = count($stack) - 1; $i >= 0; $i--) {
                        if ($stack[$i] === 'ul') {
                            continue;
                        }
                        $depth++;
                        if ($parent === null && $i < count($stack) - 1 && $stack[$i]['url'] !== null) {
                            $parent = $stack[$i]['url'];
                        }
                    }
                    $top = count($stack) - 1;
                    while ($top >= 0 && $stack[$top] === 'ul') {
                        $top--;
                    }
                    $parent ??= $url;
                    if ($top >= 0 && $stack[$top]['url'] === null) {
                        $stack[$top]['url'] = $href;
                    }
                    $items[] = [$href, CbrClient::cleanText($t[2]), $depth, $parent];
                }
            }
        }
        $blocks[] = ['section' => $section ?? '', 'url' => $url, 'items' => $items];
    }
    return $blocks;
}

/** Индекс выпусков ОРФР: виджеты PDF (0) и XLSX (1). @return list<array{widget:int,year:int,label:string,href:string,pub:?string}> */
function parseOrfrIndex(string $body): array
{
    $widgets = array_slice(explode('<div class="versions"', $body), 1, 2);
    $out = [];
    foreach ($widgets as $wi => $w) {
        if (preg_match_all('~data-versions-items="(\d{4}) г\."(.*?)(?=data-versions-items="|\z)~s', $w, $years, PREG_SET_ORDER) === 0) {
            continue;
        }
        foreach ($years as $ym) {
            if (preg_match_all('~<a class="versions_item[^"]*" href="([^"]+)"([^>]*)>(.*?)</a>~s', $ym[2], $am, PREG_SET_ORDER) === 0) {
                continue;
            }
            foreach ($am as $a) {
                $pub = preg_match('~Опубликовано ([^"]+)~u', $a[2], $p) === 1 ? CbrClient::cleanText($p[1]) : null;
                $out[] = ['widget' => $wi, 'year' => (int)$ym[1], 'label' => CbrClient::cleanText($a[3]), 'href' => html_entity_decode($a[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'pub' => $pub];
            }
        }
    }
    return $out;
}

/** PDF файла выпуска на странице выпуска: кнопка «Скачать», иначе первая pdf-ссылка. */
function releasePdf(string $body): ?string
{
    if (preg_match('~<a class="b-btn[^"]*" href="(/Collection/Collection/File/\d+/[^"]+\.pdf)"~i', $body, $m) === 1) {
        return $m[1];
    }
    if (preg_match('~href="(/Collection/Collection/File/\d+/[^"]+\.pdf)"~i', $body, $m) === 1) {
        return $m[1];
    }
    return null;
}

[$pos, $opt] = CbrClient::argv($argv, ['crawl']);
$db = CbrClient::optString($opt, 'db');
$maxPages = CbrClient::optInt($opt, 'max-pages', 1, 80);
$scanDir = CbrClient::optString($opt, 'scan-dir');
$pdo = CbrClient::connect($db);
$host = CbrClient::host();
$report = ['ok' => true, 'db' => realpath($db ?? CbrClient::DB_DEFAULT), 'errors' => [], 'warnings' => []];
$baseOk = true;

// --- 1. карта сайта -------------------------------------------------------------------------
$sitemap = ['links' => 0, 'blocks' => 0, 'new' => 0, 'removed' => 0];
$r = CbrClient::fetch($host . '/sitemap');
$sitemap['status'] = $r['status'];
CbrClient::log($pdo, $host . '/sitemap', $r['status'], strlen($r['body']), 'sitemap');
if ($r['status'] === 200) {
    $blocks = parseSitemap($r['body']);
    $sitemap['blocks'] = count($blocks);
    if ($blocks === []) {
        $report['errors'][] = 'sitemap: структура страницы изменилась — блоков не найдено';
        $baseOk = false;
    }
    $pdo->beginTransaction();
    $seen = [];
    foreach ($blocks as $b) {
        if ($b['url'] !== null) {
            $seen[] = CbrClient::normUrl($b['url']);
            if (CbrClient::upsertPage($pdo, CbrClient::normUrl($b['url']), $b['section'] !== '' ? $b['section'] : null, 0, null, $b['section'], 'sitemap', null, true)) {
                $sitemap['new']++;
            }
            $sitemap['links']++;
        }
        foreach ($b['items'] as [$href, $title, $depth, $parent]) {
            $url = CbrClient::normUrl($href);
            $seen[] = $url;
            if (CbrClient::upsertPage($pdo, $url, $title, $depth, $parent === null ? null : CbrClient::normUrl($parent), $b['section'] !== '' ? $b['section'] : null, 'sitemap', null, true)) {
                $sitemap['new']++;
            }
            $sitemap['links']++;
        }
    }
    // страница карты — полный снимок разделов: строки, исчезнувшие с карты, убираем
    if ($seen !== []) {
        $st = $pdo->prepare("DELETE FROM sitemap_pages WHERE source='sitemap' AND LOWER(url)=LOWER(?)");
        foreach ($pdo->query("SELECT url FROM sitemap_pages WHERE source='sitemap'")->fetchAll(PDO::FETCH_COLUMN) as $u) {
            if (!in_array($u, $seen, true)) {
                $st->execute([$u]);
                $sitemap['removed']++;
            }
        }
    }
    $pdo->commit();
    fwrite(STDERR, "sitemap: {$sitemap['blocks']} blocks, {$sitemap['links']} links, {$sitemap['new']} new\n");
} else {
    $report['errors'][] = 'sitemap: HTTP ' . $r['status'];
    $baseOk = false;
}

// --- 2. индекс выпусков ОРФР ----------------------------------------------------------------
$orfr = ['releases' => 0, 'xlsx' => 0, 'new' => 0, 'pages_fetched' => 0];
$r = CbrClient::fetch($host . '/analytics/finstab/orfr/');
$orfr['status'] = $r['status'];
CbrClient::log($pdo, $host . '/analytics/finstab/orfr/', $r['status'], strlen($r['body']), 'orfr index');
if ($r['status'] === 200) {
    $entries = parseOrfrIndex($r['body']);
    $pdfs = array_values(array_filter($entries, fn($e) => $e['widget'] === 0));
    $xls = [];
    foreach (array_filter($entries, fn($e) => $e['widget'] === 1) as $e) {
        $xls[$e['year'] . '|' . $e['label']] = $e;
        $stripped = str_replace(' ' . $e['year'], '', $e['label']);
        if ($stripped !== $e['label']) {
            $xls[$e['year'] . '|' . $stripped] ??= $e;
        }
    }
    $pdo->beginTransaction();
    $pdo->exec("DELETE FROM orfr_releases WHERE period_key LIKE '%\xC2\xA0%' OR period_key LIKE '%&#%'");
    $stGet = $pdo->prepare('SELECT pdf_url FROM orfr_releases WHERE period_key=?');
    $stIns = $pdo->prepare('INSERT INTO orfr_releases(period_key,year,label,pub_date,pdf_url,pdf_page,xlsx_url,xlsx_pub,xlsx_format,first_seen,last_seen) VALUES(?,?,?,?,?,?,?,?,?,?,?)');
    $stUpd = $pdo->prepare('UPDATE orfr_releases SET year=?,label=?,pub_date=?,pdf_url=?,pdf_page=?,xlsx_url=?,xlsx_pub=?,xlsx_format=?,last_seen=? WHERE period_key=?');
    foreach ($pdfs as $e) {
        $x = $xls[$e['year'] . '|' . $e['label']] ?? $xls[$e['year'] . '|' . str_replace(' ' . $e['year'], '', $e['label'])] ?? null;
        $pdf = $pdfPage = null;
        if (str_starts_with($e['href'], '/Collection')) {
            $pdf = CbrClient::normUrl($e['href']);
        } else {
            $pdfPage = CbrClient::normUrl($e['href']);
            $stGet->execute([$e['year'] . '-' . $e['label']]);
            $known = $stGet->fetch(PDO::FETCH_COLUMN);
            $pdf = is_string($known) && $known !== '' ? $known : null; // адрес уже известен из прошлого обхода
            if ($pdf === null) {
                // адрес файла неизвестен: страница выпуска → кнопка «Скачать» (пауза темпа)
                if ($orfr['pages_fetched'] > 0) {
                    CbrClient::pauseUs(CbrClient::ORFR_PAUSE_US);
                }
                $pb = CbrClient::fetch($pdfPage);
                $orfr['pages_fetched']++;
                CbrClient::log($pdo, $pdfPage, $pb['status'], strlen($pb['body']), 'release page');
                $pdfPath = $pb['status'] === 200 ? releasePdf($pb['body']) : null;
                if ($pdfPath === null) {
                    $report['warnings'][] = 'orfr: на странице выпуска нет ссылки на PDF: ' . $pdfPage;
                }
                $pdf = $pdfPath === null ? null : CbrClient::normUrl($pdfPath);
            }
        }
        $xurl = $x === null ? null : CbrClient::normUrl($x['href']);
        $fmt = $xurl === null ? null : (str_starts_with(strtoupper(basename($xurl)), 'ORFR_') ? 'new' : 'old');
        $key = $e['year'] . '-' . $e['label'];
        $vals = [$e['year'], $e['label'], $e['pub'], $pdf, $pdfPage, $xurl, $x['pub'] ?? null, $fmt];
        $stGet->execute([$key]);
        if ($stGet->fetch(PDO::FETCH_COLUMN) === false) {
            $stIns->execute([$key, ...$vals, CbrClient::now(), CbrClient::now()]);
            $orfr['new']++;
        } else {
            $stUpd->execute([...$vals, CbrClient::now(), $key]);
        }
    }
    $pdo->commit();
    $orfr['releases'] = count($pdfs);
    $orfr['xlsx'] = count(array_filter($entries, fn($e) => $e['widget'] === 1));
    fwrite(STDERR, "orfr: {$orfr['releases']} releases, {$orfr['xlsx']} xlsx, {$orfr['new']} new, pages fetched {$orfr['pages_fetched']}\n");
    if ($entries === []) {
        $report['errors'][] = 'orfr: индекс не разобран — виджеты не найдены';
        $baseOk = false;
    }
} else {
    $report['errors'][] = 'orfr index: HTTP ' . $r['status'];
    $baseOk = false;
}

// --- 3. ряды из assets/seed-series.json (листы не перезаписываем поверх --scan-dir) ---------
$seed = ['sheets' => 0, 'series' => 0];
$seedPath = CbrClient::ASSETS_DIR . '/seed-series.json';
if (is_file($seedPath)) {
    $d = json_decode((string)file_get_contents($seedPath), true);
    $pdo->beginTransaction();
    foreach ($d['sheets_inventory'] ?? [] as $fname => $inv) {
        foreach ($inv['sheets'] ?? [] as $s) {
            $range = is_array($s['range'] ?? null) ? $s['range'] : [];
            $pdo->prepare('INSERT OR IGNORE INTO orfr_sheets(file_name,sheet,title,date_col,range_start,range_end,n_dates,quarterly,scanned_at) VALUES(?,?,?,?,?,?,?,?,?)')
                ->execute([$fname, $s['sheet'], $s['title'], $s['date_col'] ?? null, $range[0] ?? null, $range[1] ?? null, $s['n_dates'] ?? 0, (int)($s['quarterly'] ?? false), CbrClient::now()]);
            $seed['sheets']++;
        }
    }
    foreach (array_values($d['series'] ?? []) as $i => $s) {
        $id = $i + 1;
        $pdo->prepare('INSERT OR REPLACE INTO series(series_id,name,granularity,coverage,notes) VALUES(?,?,?,?,?)')
            ->execute([$id, $s['series'], $s['granularity'], $s['coverage'], (string)($s['date_col'] ?? '')]);
        foreach ($s['where'] ?? [] as $loc) {
            $pdo->prepare('INSERT OR REPLACE INTO series_locations(series_id,file_name,sheet,date_col,notes) VALUES(?,?,?,?,?)')
                ->execute([$id, $loc[0], $loc[1], (string)($s['date_col'] ?? ''), '']);
        }
        $seed['series']++;
    }
    $pdo->commit();
}

// --- 4. эндпоинты API: спека OpenAPI из assets/ + статический список --------------------------------
$api = 0;
$specPath = CbrClient::ASSETS_DIR . '/cbr-openapi.json';
$pdo->beginTransaction();
$stEp = $pdo->prepare('INSERT INTO api_endpoints(service,method,path,description,params,doc_url) VALUES(?,?,?,?,?,?)
    ON CONFLICT(service,method,path) DO UPDATE SET description=excluded.description, params=excluded.params, doc_url=excluded.doc_url');
if (is_file($specPath)) {
    $d = json_decode((string)file_get_contents($specPath), true);
    foreach ($d['paths'] ?? [] as $p => $ops) {
        foreach ($ops as $meth => $op) {
            $params = json_encode(array_map(fn($q) => ['name' => $q['name'], 'required' => (bool)($q['required'] ?? false)], $op['parameters'] ?? []), JSON_UNESCAPED_UNICODE);
            $stEp->execute(['dataservice REST', strtoupper($meth), $p, (string)($op['description'] ?? ''), (string)$params, $host . '/dataservice/swagger']);
        }
    }
}
foreach ([
    ['SEC SOAP', 'POST', 'http://www.cbr.ru/secinfo/secinfo.asmx', 'Рынок ценных бумаг: ликвидность, аукционы ОБР/РЕПО, обеспечение (BankPapers, IDRepoRUB…)', 'https://cbr.ru/development/SEC/'],
    ['DWS SOAP', 'POST', 'http://www.cbr.ru/DailyInfoWebServ/DailyInfo.asmx', 'Ежедневные данные: GetCursOnDate, курсы, драгметаллы и др.', 'https://cbr.ru/development/DWS/'],
    ['SXML', 'GET', 'https://cbr.ru/scripts/XML_daily.asp', 'Курсы валют на дату (date_req=dd/mm/yyyy)', 'https://cbr.ru/development/SXML/'],
    ['SXML', 'GET', 'https://cbr.ru/scripts/XML_dynamic.asp', 'Динамика курса за период (date_req1, date_req2, VAL_NM_RQ)', 'https://cbr.ru/development/SXML/'],
    ['SXML', 'GET', 'https://cbr.ru/scripts/XML_News.asp', 'XML-лента новостей Банка России', 'https://cbr.ru/development/SXML/'],
] as $row) {
    $stEp->execute([$row[0], $row[1], $row[2], $row[3], '[]', $row[4]]);
}
$pdo->commit();
$api = (int)$pdo->query('SELECT COUNT(*) FROM api_endpoints')->fetchColumn();

if ($baseOk) {
    $pdo->prepare('INSERT OR REPLACE INTO meta VALUES(?,?)')->execute(['last_update', CbrClient::now()]);
}

// --- 5. краулинг разделов-сидов (по флагу) ---------------------------------------------------
$crawl = null;
if (isset($opt['crawl'])) {
    $rules = CbrClient::robotsDisallows();
    $seeds = CbrClient::optString($opt, 'seeds') !== null
        ? array_values(array_filter(array_map('trim', explode(',', (string)$opt['seeds']))))
        : CbrClient::CRAWL_SEEDS;
    $crawl = ['seeds' => $seeds, 'fetched' => 0, 'queue_left' => 0, 'new_pages' => 0, 'new_materials' => 0, 'skipped_robots' => 0, 'failed' => 0];
    $queue = [];
    foreach ($seeds as $s) {
        $queue[] = [CbrClient::normUrl($s), 0, CbrClient::normUrl($s)];
    }
    $seen = [];
    $pdo->beginTransaction();
    while ($queue !== [] && $crawl['fetched'] < $maxPages) {
        [$url, $depth, $section] = array_shift($queue);
        $key = strtolower($url);
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $path = substr($url, strlen($host));
        if (!CbrClient::allowed($path, $rules)) {
            $crawl['skipped_robots']++;
            continue;
        }
        if ($crawl['fetched'] > 0) {
            CbrClient::pauseUs(CbrClient::crawlPauseUs());
        }
        $res = CbrClient::fetch($url);
        CbrClient::log($pdo, $url, $res['status'], strlen($res['body']), 'crawl');
        $crawl['fetched']++;
        if ($res['status'] !== 200) {
            $crawl['failed']++;
            continue;
        }
        $title = preg_match('~<title>(.*?)</title>~s', $res['body'], $tm) === 1 ? CbrClient::cleanText($tm[1]) : '';
        if (CbrClient::upsertPage($pdo, $url, $title, $depth, null, $section, 'crawl', null)) {
            $crawl['new_pages']++;
        }
        foreach (CbrClient::pageLinks($res['body']) as [$href, $ltitle]) {
            if (!str_starts_with($href, '/')) {
                continue;
            }
            $nu = CbrClient::normUrl($href);
            $np = substr($nu, strlen($host));
            if (CbrClient::materialKind($href) !== null) {
                if (CbrClient::upsertMaterial($pdo, $nu, $ltitle, $url)) {
                    $crawl['new_materials']++;
                }
            } else {
                foreach ($seeds as $s) {
                    if (str_starts_with($np, $s) && CbrClient::allowed($np, $rules) && !isset($seen[strtolower($nu)])) {
                        $queue[] = [$nu, $depth + 1, $section];
                        break;
                    }
                }
            }
        }
        if ($crawl['fetched'] % 25 === 0) {
            $pdo->commit();
            $pdo->beginTransaction();
            fwrite(STDERR, "crawl: {$crawl['fetched']} pages, queue " . count($queue) . "\n");
        }
    }
    $crawl['queue_left'] = count($queue);
    $pdo->commit();
    fwrite(STDERR, "crawl: {$crawl['fetched']} pages fetched, queue left {$crawl['queue_left']}\n");
}

// --- 6. инвентаризация листов xlsx (по флагу) -------------------------------------------------
$scan = null;
if ($scanDir !== null) {
    if (!is_dir($scanDir)) {
        CbrClient::fail('--scan-dir: каталог не найден: ' . $scanDir, ['usage' => 'php scripts/map.php [--crawl] [--max-pages N] [--seeds "/a/,/b/"] [--scan-dir DIR] [--db PATH]']);
    }
    $scan = ['dir' => realpath($scanDir), 'files' => 0, 'sheets' => 0, 'failed' => []];
    $pdo->beginTransaction();
    foreach (scandir($scanDir, SCANDIR_SORT_ASCENDING) ?: [] as $f) {
        if (preg_match('~\.xlsx$~i', $f) !== 1) {
            continue;
        }
        try {
            $x = new CbrXlsx($scanDir . '/' . $f);
        } catch (RuntimeException $e) {
            $scan['failed'][] = $f . ': ' . $e->getMessage();
            continue;
        }
        $scan['files']++;
        foreach ($x->sheetNames() as $name) {
            $inv = $x->inventory($name);
            $pdo->prepare('INSERT OR REPLACE INTO orfr_sheets(file_name,sheet,title,date_col,range_start,range_end,n_dates,quarterly,scanned_at) VALUES(?,?,?,?,?,?,?,?,?)')
                ->execute([$f, $name, $inv['title'], $inv['date_col'], $inv['range_start'], $inv['range_end'], $inv['n_dates'], (int)$inv['quarterly'], CbrClient::now()]);
            $scan['sheets']++;
        }
    }
    $pdo->commit();
    fwrite(STDERR, "scan: {$scan['sheets']} sheets from {$scan['files']} files\n");
}

// --- итоги -----------------------------------------------------------------------------------
$counts = [];
foreach (['sitemap_pages', 'orfr_releases', 'orfr_sheets', 'series', 'materials', 'api_endpoints'] as $t) {
    $counts[$t] = (int)$pdo->query("SELECT COUNT(*) FROM {$t}")->fetchColumn();
}
$report += [
    'ok' => $baseOk,
    'last_update' => $baseOk ? CbrClient::now() : (string)$pdo->query("SELECT value FROM meta WHERE key='last_update'")->fetchColumn(),
    'sitemap' => $sitemap,
    'orfr' => $orfr,
    'seed' => $seed,
    'api_endpoints' => $api,
    'counts' => $counts,
];
if ($crawl !== null) {
    $report['crawl'] = $crawl;
}
if ($scan !== null) {
    $report['scan'] = $scan;
}
CbrClient::emit($report, $baseOk ? 0 : 1);
