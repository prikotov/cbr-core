<?php
/** Локальный сервер фикстур cbr-core. Все URL cbr.ru в тестах заменяются на него через CBR_CORE_BASE_URL. */
declare(strict_types=1);

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$root = __DIR__;
$routes = [
    '/robots.txt' => 'robots.txt',
    '/sitemap' => 'sitemap.html',
    '/analytics/finstab/orfr/' => 'orfr-index.html',
    '/analytics/fin_stab/orfr/ORFR_2026-10/' => 'release-2026-10.html',
    '/search/' => 'search-liquidity.html',
    '/Content/SearchSuggest/Suggest' => 'suggest.json',
    '/dataservice/publications' => 'publications.json',
    '/dataservice/datasets' => 'datasets-14.json',
    '/dataservice/measures' => 'measures-25.json',
    '/dataservice/years' => 'years-25.json',
    '/dataservice/DatasetDescription' => 'description-25.json',
    '/dataservice/data' => 'data-25.json',
    '/dataservice/dataEx' => 'dataex-25.json',
    '/development/' => 'crawl-root.html',
    '/development/child/' => 'crawl-child.html',
];
if ($path === '/dataservice/dataEx' && !isset($_GET['i_ids'])) {
    // Имитируем API: без i_ids фильтр не применяется и возвращаются другие показатели.
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['RawData' => [['indicator_id' => 27, 'value' => 99], ['indicator_id' => 28, 'value' => 88]]], JSON_UNESCAPED_UNICODE);
    return;
}
if (isset($routes[$path])) {
    $file = $root . '/' . $routes[$path];
    $ext = pathinfo($file, PATHINFO_EXTENSION);
    header('Content-Type: ' . ($ext === 'json' ? 'application/json' : ($ext === 'txt' ? 'text/plain' : 'text/html')) . '; charset=utf-8');
    readfile($file);
    return;
}
// Остальные страницы свежих выпусков: та же разметка с кнопкой «Скачать».
if (preg_match('~^/analytics/fin_stab/(?:orfr/)?ORFR_[^/]+/$~', $path) === 1) {
    header('Content-Type: text/html; charset=utf-8');
    readfile($root . '/release-2026-10.html');
    return;
}
// Файлы выпусков: xlsx — синтетическая фикстура, pdf — достаточно магии для fetch.
if (preg_match('~\.xlsx$~i', $path) === 1) {
    $file = sys_get_temp_dir() . '/cbr_core_orfr_fixture.xlsx';
    if (!is_file($file)) {
        require dirname(__DIR__) . '/lib.php';
        makeXlsxFixture($file);
    }
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    readfile($file);
    return;
}
if (preg_match('~\.pdf$~i', $path) === 1) {
    header('Content-Type: application/pdf');
    echo "%PDF-1.4\n% fixture\n";
    return;
}
http_response_code(404);
echo 'fixture not found: ' . $path;
