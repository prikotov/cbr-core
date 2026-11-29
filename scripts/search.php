<?php
/**
 * cbr-core / search — точечный поиск по сайту Банка России и подсказки поиска.
 *
 *   php scripts/search.php --query "текст" [--page N] [--db PATH]
 *   php scripts/search.php --suggest "префикс" [--db PATH]
 *
 * Поиск: GET /search/?Text=…&PageNum=N (форма со страницы /sitemap) — одна страница
 * выдачи за запрос (10 результатов). Подсказки: GET /Content/SearchSuggest/Suggest?prefix=…
 * (JSON-массив фраз). robots.txt закрывает /search/ для краулеров: запросы точечные,
 * результаты не обходятся рекурсивно. Находки пишутся в карту (sitemap_pages с
 * source='search', materials), запрос — в search_queries и fetch_log.
 * stdout — JSON, прогресс — в stderr. Код выхода 0/1.
 */
declare(strict_types=1);

require dirname(__DIR__) . '/shared/CbrClient.php';

$usage = 'php scripts/search.php --query "текст" [--page N] | --suggest "префикс" [--db PATH]';
[$pos, $opt] = CbrClient::argv($argv);
$query = CbrClient::optString($opt, 'query');
$suggest = CbrClient::optString($opt, 'suggest');
if ($query === null && $suggest === null) {
    CbrClient::fail('нужна --query или --suggest', ['usage' => $usage]);
}
$page = CbrClient::optInt($opt, 'page', 1, 1);
$pdo = CbrClient::connect(CbrClient::optString($opt, 'db'));
$host = CbrClient::host();
$out = ['ok' => true];

/**
 * Выдача поиска: блоки .cross-result → rank, url, title, kind, date, source.
 * @return array{total:?int, results:list<array<string,mixed>>}
 */
function parseSearch(string $body): array
{
    $main = preg_match('~<main id="content">(.*?)</main>~s', $body, $m) === 1 ? $m[1] : $body;
    $total = null;
    if (preg_match('~<div class="results_counter">\s*(\d+)~u', $main, $c) === 1) {
        $total = (int)$c[1];
    }
    $results = [];
    $blocks = preg_split('~<div class="cross-result">~', $main, -1, PREG_SPLIT_NO_EMPTY);
    foreach (array_slice($blocks, 1) as $b) {
        $end = strpos($b, '<!--/index-->');
        if ($end !== false) {
            $b = substr($b, 0, $end);
        }
        $num = preg_match('~<span class="number[^"]*">\s*(\d+)\s*</span>~', $b, $x) === 1 ? (int)$x[1] : null;
        $date = preg_match('~<span class="date[^"]*">\s*([\d.]+)\s*</span>~', $b, $x) === 1 ? $x[1] : null;
        $icon = preg_match('~class="icon-([a-z]+)~i', $b, $x) === 1 ? strtolower($x[1]) : null;
        if (preg_match('~<div class="title">\s*<a href="([^"]+)"[^>]*>(.*?)</a>~s', $b, $t) !== 1) {
            continue;
        }
        $href = html_entity_decode($t[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $source = null;
        if (preg_match('~<div class="source">\s*<a href="([^"]+)"[^>]*>(.*?)</a>~s', $b, $sr) === 1) {
            $source = CbrClient::cleanText($sr[2]);
        }
        $results[] = [
            'rank' => $num,
            'url' => CbrClient::normUrl($href),
            'title' => CbrClient::cleanText($t[2]),
            'kind' => CbrClient::materialKind($href) ?? $icon ?? 'page',
            'date' => $date,
            'section' => $source,
        ];
    }
    return ['total' => $total, 'results' => $results];
}

if ($suggest !== null) {
    $url = $host . '/Content/SearchSuggest/Suggest?prefix=' . rawurlencode($suggest);
    $r = CbrClient::fetch($url);
    CbrClient::log($pdo, $url, $r['status'], strlen($r['body']), 'suggest');
    $phrases = [];
    if ($r['status'] === 200) {
        $d = json_decode($r['body'], true);
        if (is_array($d)) {
            foreach ($d as $p) {
                if (is_string($p)) {
                    $phrases[] = mb_scrub($p);
                }
            }
        }
    }
    foreach ($phrases as $p) {
        $pdo->prepare('INSERT INTO search_suggest(prefix,phrase,ts) VALUES(?,?,?)')->execute([$suggest, $p, CbrClient::now()]);
    }
    $out['suggest'] = ['prefix' => $suggest, 'status' => $r['status'], 'phrases' => $phrases];
    if ($r['status'] !== 200) {
        $out['ok'] = false;
        $out['error'] = 'suggest: HTTP ' . $r['status'];
    }
    fwrite(STDERR, "suggest «{$suggest}»: " . count($phrases) . " phrases\n");
}

if ($query !== null) {
    $url = $host . '/search/?Text=' . rawurlencode($query) . '&PageNum=' . ($page - 1);
    $r = CbrClient::fetch($url);
    CbrClient::log($pdo, $url, $r['status'], strlen($r['body']), 'site search (точечный запрос, не краулинг)');
    if ($r['status'] !== 200) {
        $out['ok'] = false;
        $out['error'] = 'search: HTTP ' . $r['status'];
        $out['query'] = $query;
        $out['results'] = [];
        $pdo->prepare('INSERT INTO search_queries(ts,query,n_results) VALUES(?,?,?)')->execute([CbrClient::now(), $query, 0]);
        CbrClient::emit($out, 1);
    }
    $parsed = parseSearch($r['body']);
    $new = 0;
    $pdo->beginTransaction();
    foreach ($parsed['results'] as $res) {
        if (str_starts_with($res['url'], $host) === false) {
            continue; // внешние ссылки в карту не пишем
        }
        if ($res['kind'] !== 'page') {
            if (CbrClient::upsertMaterial($pdo, $res['url'], $res['title'], $url)) {
                $new++;
            }
        } elseif (CbrClient::upsertPage($pdo, $res['url'], $res['title'], null, null, $res['section'], 'search', $query)) {
            $new++;
        }
    }
    $pdo->prepare('INSERT INTO search_queries(ts,query,n_results) VALUES(?,?,?)')->execute([CbrClient::now(), $query, count($parsed['results'])]);
    $pdo->commit();
    $out += ['query' => $query, 'page' => $page, 'total' => $parsed['total'], 'new' => $new, 'results' => $parsed['results']];
    if ($parsed['results'] === [] && $parsed['total'] !== 0) {
        $out['ok'] = false;
        $out['error'] = 'search: выдача не разобрана — разметка страницы изменилась';
    }
    fwrite(STDERR, "search «{$query}»: " . count($parsed['results']) . " results, total {$parsed['total']}, {$new} new\n");
}

CbrClient::emit($out, $out['ok'] ? 0 : 1);
