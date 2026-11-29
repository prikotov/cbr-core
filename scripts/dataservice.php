<?php
/**
 * cbr-core / dataservice — REST-API «Сервис получения данных» Банка России (JSON).
 *
 *   php scripts/dataservice.php publications
 *   php scripts/dataservice.php datasets --pub ID
 *   php scripts/dataservice.php measures --dataset ID
 *   php scripts/dataservice.php years --dataset ID [--measure ID]
 *   php scripts/dataservice.php description --dataset ID
 *   php scripts/dataservice.php data --pub ID --dataset ID --y1 Y --y2 Y [--measure ID] [--out FILE]
 *   php scripts/dataservice.php dataex --pub ID --y1 Y --y2 Y [--i-ids …] [--m1-ids …] [--m2-ids …] [--out FILE]
 *
 * Цепочка: publications → datasets → measures → data. Спека OpenAPI 3.0:
 * GET /dataservice/swagger (копия — assets/cbr-openapi.json). Только чтение.
 * Справочные ответы печатаются целиком в `data`; ряды (data, dataex) — в файл `--out`,
 * в stdout — количество точек и первые строки. stdout — JSON. Код выхода 0/1.
 */
declare(strict_types=1);

require dirname(__DIR__) . '/shared/CbrClient.php';

$usage = 'php scripts/dataservice.php publications | datasets --pub ID | measures --dataset ID | years --dataset ID [--measure ID] | description --dataset ID | data --pub ID --dataset ID --y1 Y --y2 Y [--measure ID] [--out FILE] | dataex --pub ID --y1 Y --y2 Y [--i-ids …] [--out FILE]';
[$pos, $opt] = CbrClient::argv($argv);
$cmd = $pos[0] ?? '';
if (!in_array($cmd, ['publications', 'datasets', 'measures', 'years', 'description', 'data', 'dataex'], true)) {
    CbrClient::fail('неизвестная команда «' . $cmd . '»', ['usage' => $usage]);
}
$base = CbrClient::host() . '/dataservice/';
$path = '';
$params = [];
$series = false;
switch ($cmd) {
    case 'publications':
        $path = 'publications';
        break;
    case 'datasets':
        $path = 'datasets';
        $params = ['publicationId' => CbrClient::requireOpt($opt, 'pub', $usage)];
        break;
    case 'measures':
    case 'description':
        $path = $cmd === 'measures' ? 'measures' : 'DatasetDescription';
        $params = ['datasetId' => CbrClient::requireOpt($opt, 'dataset', $usage)];
        break;
    case 'years':
        $path = 'years';
        $params = ['datasetId' => CbrClient::requireOpt($opt, 'dataset', $usage)];
        if (CbrClient::optString($opt, 'measure') !== null) {
            $params['measureId'] = CbrClient::optString($opt, 'measure');
        }
        break;
    case 'data':
        $path = 'data';
        $series = true;
        $params = [
            'publicationId' => CbrClient::requireOpt($opt, 'pub', $usage),
            'datasetId' => CbrClient::requireOpt($opt, 'dataset', $usage),
            'y1' => CbrClient::requireOpt($opt, 'y1', $usage),
            'y2' => CbrClient::requireOpt($opt, 'y2', $usage),
        ];
        if (CbrClient::optString($opt, 'measure') !== null) {
            $params['measureId'] = CbrClient::optString($opt, 'measure');
        }
        break;
    default:
        $path = 'dataEx';
        $series = true;
        $params = [
            'publicationId' => CbrClient::requireOpt($opt, 'pub', $usage),
            'y1' => CbrClient::requireOpt($opt, 'y1', $usage),
            'y2' => CbrClient::requireOpt($opt, 'y2', $usage),
        ];
        foreach (['i-ids', 'm1-ids', 'm2-ids'] as $k) {
            if (CbrClient::optString($opt, $k) !== null) {
                // CLI использует дефисы, REST API — подчёркивания: i_ids, m1_ids, m2_ids.
                $params[str_replace('-', '_', $k)] = CbrClient::optString($opt, $k);
            }
        }
}
foreach (['publicationId', 'datasetId', 'measureId'] as $k) {
    if (isset($params[$k]) && preg_match('~^\d+$~', (string)$params[$k]) !== 1) {
        CbrClient::fail("--" . ($k === 'publicationId' ? 'pub' : ($k === 'datasetId' ? 'dataset' : 'measure')) . ": ожидался числовой ID, получено «{$params[$k]}»", ['usage' => $usage]);
    }
}
foreach (['y1', 'y2'] as $k) {
    if (isset($params[$k]) && preg_match('~^\d{4}$~', (string)$params[$k]) !== 1) {
        CbrClient::fail("--{$k}: ожидался год YYYY, получено «{$params[$k]}»", ['usage' => $usage]);
    }
}
if (isset($params['y1'], $params['y2']) && (int)$params['y1'] > (int)$params['y2']) {
    CbrClient::fail('--y1 больше --y2', ['usage' => $usage]);
}

$url = $base . $path . ($params === [] ? '' : '?' . http_build_query($params));
$r = CbrClient::fetch($url);
$pdo = CbrClient::connect(CbrClient::optString($opt, 'db'));
CbrClient::log($pdo, $url, $r['status'], strlen($r['body']), 'dataservice ' . $cmd);
if ($r['status'] !== 200) {
    CbrClient::emit(['ok' => false, 'command' => $cmd, 'url' => $url, 'status' => $r['status'], 'error' => 'HTTP ' . $r['status'], 'note' => mb_substr($r['body'], 0, 200)] + (in_array($cmd, ['datasets', 'measures', 'years', 'description'], true) ? ['hint' => 'проверь ID: chain publications → datasets (--pub) → measures/years (--dataset)'] : []), 1);
}
$data = json_decode($r['body'], true);
if (!is_array($data)) {
    CbrClient::emit(['ok' => false, 'command' => $cmd, 'url' => $url, 'status' => 200, 'error' => 'ответ не JSON', 'note' => mb_substr($r['body'], 0, 200)], 1);
}
$out = ['ok' => true, 'command' => $cmd, 'url' => $url, 'status' => 200];
if (!$series) {
    $out['n'] = is_array($data) ? count($data) : 0;
    $out['data'] = $data;
    CbrClient::emit($out);
}
$rows = $data['RawData'] ?? $data['RowData'] ?? (is_array($data) ? $data : []);
$outFile = CbrClient::optString($opt, 'out');
$out['n'] = count($rows);
// Метаданные ответа сохраняются отдельно от точек: headerData/units/period/DTRange
// нужны, чтобы понять, почему RawData пуст и как читать значения.
$meta = $data;
unset($meta['RawData'], $meta['RowData']);
$out['meta'] = $meta;
if ($outFile !== null) {
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    file_put_contents($outFile, (string)$json . "\n");
    $out += ['out' => realpath($outFile), 'bytes' => strlen((string)$json), 'head' => array_slice($rows, 0, 3)];
} elseif (count($rows) <= 50) {
    $out['rows'] = $rows;
} else {
    $out['rows'] = array_slice($rows, 0, 50);
    $out['truncated'] = true;
    $out['note'] = 'показаны первые 50 точек из ' . count($rows) . '; полный ответ — --out FILE';
}
if (count($rows) === 0) {
    $out['note'] = 'ряд пуст: API вернул 0 точек; метаданные — в meta. Для помесячных рядов попробуй dataex с --i-ids.';
}
CbrClient::emit($out);
