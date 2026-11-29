<?php
/**
 * cbr-core / orfr — выпуски «Обзора рисков финансовых рынков» (ОРФР) и ряды из xlsx.
 *
 *   php scripts/orfr.php releases [--year Y] [--with-xlsx]
 *   php scripts/orfr.php fetch PERIOD [--dir DIR]
 *   php scripts/orfr.php sheets FILE [--save]
 *   php scripts/orfr.php read FILE --sheet NAME [--out FILE]
 *   php scripts/orfr.php flows [--from YYYY-MM] [--to YYYY-MM] [--dir DIR] [--out FILE.csv]
 *
 * releases — выпуски из карты (адреса из индекса, имена файлов не угадываются).
 * fetch — скачать xlsx/pdf выпуска в DIR (по умолчанию data/downloads навыка).
 * sheets — инвентаризация листов xlsx: заголовок, колонка даты, покрытие; --save — в карту.
 * read — лист как таблицу JSON (даты — ISO); --out — полностью, иначе первые строки.
 * flows — помесячные нетто-потоки акций по категориям из нескольких выпусков, склейка
 *         с приоритетом свежего файла; --out — CSV.
 * stdout — JSON, прогресс — в stderr. Код выхода 0/1.
 */
declare(strict_types=1);

require dirname(__DIR__) . '/shared/CbrClient.php';
require dirname(__DIR__) . '/shared/CbrXlsx.php';

$usage = 'php scripts/orfr.php releases [--year Y] [--with-xlsx] | fetch PERIOD [--dir DIR] | sheets FILE [--save] | read FILE --sheet NAME [--out FILE] | flows [--from YYYY-MM] [--to YYYY-MM] [--dir DIR] [--out FILE.csv] [--db PATH]';
[$pos, $opt] = CbrClient::argv($argv, ['with-xlsx', 'save']);
$cmd = $pos[0] ?? '';
$dbOpt = CbrClient::optString($opt, 'db');
$months = ['январ' => 1, 'феврал' => 2, 'март' => 3, 'апрел' => 4, 'ма' => 5, 'июн' => 6, 'июл' => 7, 'август' => 8, 'сентябр' => 9, 'октябр' => 10, 'ноябр' => 11, 'декабр' => 12];

function monthOf(string $label): ?int
{
    global $months;
    $l = mb_strtolower($label);
    foreach ($l === '' ? [] : preg_split('~\s+~u', $l) as $w) {
        foreach ($months as $stem => $n) {
            if (str_starts_with($w, $stem)) {
                return $n;
            }
        }
    }
    return null;
}

/** Карта с правом записи (fetch, --save) или только чтение (releases). */
function db(bool $writable, ?string $dbOpt): PDO
{
    try {
        return $writable ? CbrClient::connect($dbOpt) : CbrClient::connectReadonly($dbOpt);
    } catch (RuntimeException $e) {
        CbrClient::fail($e->getMessage());
    }
}

switch ($cmd) {
    case 'releases':
        $pdo = db(false, $dbOpt);
        $year = CbrClient::optInt($opt, 'year', 1900);
        $sql = 'SELECT period_key, year, label, pub_date, pdf_url, xlsx_url, xlsx_format FROM orfr_releases';
        $where = [];
        $args = [];
        if ($year !== null) {
            $where[] = 'year=?';
            $args[] = $year;
        }
        if (isset($opt['with-xlsx'])) {
            $where[] = 'xlsx_url IS NOT NULL';
        }
        if ($where !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $rows = $pdo->prepare($sql);
        $rows->execute($args);
        $releases = [];
        foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $releases[] = [
                'period' => $r['period_key'], 'year' => (int)$r['year'], 'month' => monthOf((string)$r['label']), 'label' => $r['label'],
                'pub_date' => $r['pub_date'], 'pdf_url' => $r['pdf_url'], 'xlsx_url' => $r['xlsx_url'], 'xlsx_format' => $r['xlsx_format'],
            ];
        }
        if ($releases === []) {
            CbrClient::fail('в карте нет выпусков ОРФР: сначала php scripts/map.php' . ($dbOpt === null ? '' : " (--db {$dbOpt})"));
        }
        usort($releases, fn($a, $b) => [$b['year'], $b['month'] ?? 0] <=> [$a['year'], $a['month'] ?? 0]);
        CbrClient::emit(['ok' => true, 'db' => $dbOpt ?? CbrClient::DB_DEFAULT, 'n' => count($releases), 'releases' => $releases]);

    case 'fetch':
        $period = $pos[1] ?? '';
        if ($period === '') {
            CbrClient::fail('нужен PERIOD: 2026-10 или 2026-10-25… (ключ выпуска из releases)', ['usage' => $usage]);
        }
        $dir = CbrClient::optString($opt, 'dir') ?? CbrClient::DOWNLOADS_DIR;
        $pdo = db(true, $dbOpt);
        $all = $pdo->query('SELECT period_key, pdf_url, xlsx_url FROM orfr_releases')->fetchAll(PDO::FETCH_ASSOC);
        $row = null;
        foreach ($all as $r) {
            if ($r['period_key'] === $period) {
                $row = $r;
                break;
            }
        }
        if ($row === null) {
            // 2026-10 → выпуски, чьи файлы называются ORFR_2026-10.* (не 2026-1.*)
            foreach ($all as $r) {
                foreach ([$r['xlsx_url'], $r['pdf_url']] as $u) {
                    if (is_string($u) && preg_match('~[/_]' . preg_quote($period, '~') . '(?![0-9])~i', $u) === 1) {
                        $row = $r;
                        break 2;
                    }
                }
            }
        }
        if ($row === null) {
            CbrClient::fail('выпуск не найден в карте: ' . $period . ' (список — orfr.php releases)');
        }
        if (!is_dir($dir) && !mkdir($dir, 0777, true)) {
            CbrClient::fail('не создать каталог: ' . $dir);
        }
        $files = [];
        $failed = [];
        foreach (['xlsx' => $row['xlsx_url'], 'pdf' => $row['pdf_url']] as $kind => $url) {
            if (!is_string($url) || $url === '') {
                continue;
            }
            $res = CbrClient::fetch($url, 180);
            CbrClient::log($pdo, $url, $res['status'], strlen($res['body']), 'orfr fetch');
            $magic = $kind === 'xlsx' ? str_starts_with($res['body'], 'PK') : str_starts_with($res['body'], '%PDF');
            if ($res['status'] !== 200 || !$magic) {
                $failed[] = ['kind' => $kind, 'url' => $url, 'status' => $res['status'], 'note' => $magic ? 'HTTP' : 'тело не ' . strtoupper($kind)];
                fwrite(STDERR, "failed {$url} {$res['status']}\n");
                continue;
            }
            $path = rtrim($dir, '/') . '/' . basename((string)parse_url($url, PHP_URL_PATH));
            file_put_contents($path, $res['body']);
            $files[] = ['kind' => $kind, 'url' => $url, 'path' => realpath($path), 'bytes' => strlen($res['body'])];
            fwrite(STDERR, "saved {$path}\n");
        }
        CbrClient::emit(['ok' => $files !== [], 'period' => $row['period_key'], 'dir' => realpath($dir), 'files' => $files, 'failed' => $failed] + ($files === [] ? ['error' => 'ничего не скачано'] : []), $files === [] ? 1 : 0);

    case 'sheets':
    case 'read':
        $file = $pos[1] ?? '';
        if ($file === '') {
            CbrClient::fail("нужен FILE (xlsx)", ['usage' => $usage]);
        }
        try {
            $x = new CbrXlsx($file);
        } catch (RuntimeException $e) {
            CbrClient::fail($e->getMessage());
        }
        $inventories = [];
        foreach ($x->sheetNames() as $name) {
            $inventories[$name] = $x->inventory($name);
        }
        if ($cmd === 'sheets') {
            if (isset($opt['save'])) {
                $pdo = db(true, $dbOpt);
                $st = $pdo->prepare('INSERT OR REPLACE INTO orfr_sheets(file_name,sheet,title,date_col,range_start,range_end,n_dates,quarterly,scanned_at) VALUES(?,?,?,?,?,?,?,?,?)');
                foreach ($inventories as $name => $inv) {
                    $st->execute([basename($file), $name, $inv['title'], $inv['date_col'], $inv['range_start'], $inv['range_end'], $inv['n_dates'], (int)$inv['quarterly'], CbrClient::now()]);
                }
            }
            CbrClient::emit(['ok' => true, 'file' => realpath($file), 'n' => count($inventories), 'saved' => isset($opt['save']), 'sheets' => array_values($inventories)]);
        }
        $want = CbrClient::requireOpt($opt, 'sheet', $usage);
        $sheet = null;
        foreach ($inventories as $name => $inv) {
            if ($name === $want) {
                $sheet = $name;
                break;
            }
        }
        if ($sheet === null) {
            $cands = [];
            foreach ($inventories as $name => $inv) {
                if (mb_stripos($inv['title'], $want) !== false || mb_stripos($name, $want) !== false) {
                    $cands[] = $name;
                }
            }
            if (count($cands) === 1) {
                $sheet = $cands[0];
            } else {
                CbrClient::fail(count($cands) === 0 ? 'лист не найден: «' . $want . '»' : '«' . $want . '» подходит нескольким листам, укажи точное имя', ['candidates' => $cands, 'sheets' => array_keys($inventories)]);
            }
        }
        $rows = array_map(fn($r) => array_map(CbrXlsx::toJson(...), $r), $x->read($sheet));
        $outFile = CbrClient::optString($opt, 'out');
        $n = count($rows);
        $res = ['ok' => true, 'file' => realpath($file), 'sheet' => $sheet, 'title' => $inventories[$sheet]['title'], 'n_rows' => $n, 'cols' => $n === 0 ? 0 : count($rows[0])];
        if ($outFile !== null) {
            $json = json_encode(['file' => realpath($file), 'sheet' => $sheet, 'title' => $res['title'], 'rows' => $rows], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
            file_put_contents($outFile, (string)$json . "\n");
            $res += ['out' => realpath($outFile), 'rows' => array_slice($rows, 0, 5)];
        } elseif ($n <= 200) {
            $res['rows'] = $rows;
        } else {
            $res['rows'] = array_slice($rows, 0, 20);
            $res['truncated'] = true;
            $res['note'] = 'показаны первые 20 строк из ' . $n . '; полный лист — --out FILE';
        }
        CbrClient::emit($res);

    case 'flows':
        $d1 = CbrClient::optString($opt, 'from');
        $d2 = CbrClient::optString($opt, 'to');
        $dir = CbrClient::optString($opt, 'dir') ?? CbrClient::DOWNLOADS_DIR;
        $outFile = CbrClient::optString($opt, 'out');
        $pdo = db(true, $dbOpt);
        $cands = $pdo->query("SELECT file_name, sheet FROM orfr_sheets WHERE title LIKE '%окупки%продажи акций по категориям%' AND n_dates > 0")->fetchAll(PDO::FETCH_ASSOC);
        if ($cands === [] && is_dir($dir)) {
            // инвентаризации в карте нет — соберём её из DIR
            fwrite(STDERR, "flows: в карте нет инвентаризации листов потоков, сканирую {$dir}\n");
            foreach (scandir($dir) ?: [] as $f) {
                if (preg_match('~\.xlsx$~i', $f) !== 1) {
                    continue;
                }
                try {
                    $x = new CbrXlsx($dir . '/' . $f);
                } catch (RuntimeException) {
                    continue;
                }
                $st = $pdo->prepare('INSERT OR REPLACE INTO orfr_sheets(file_name,sheet,title,date_col,range_start,range_end,n_dates,quarterly,scanned_at) VALUES(?,?,?,?,?,?,?,?,?)');
                foreach ($x->sheetNames() as $name) {
                    $inv = $x->inventory($name);
                    $st->execute([$f, $name, $inv['title'], $inv['date_col'], $inv['range_start'], $inv['range_end'], $inv['n_dates'], (int)$inv['quarterly'], CbrClient::now()]);
                    if (preg_match('~окупки.*продажи акций по категориям~ui', $inv['title']) === 1 && $inv['n_dates'] > 0) {
                        $cands[] = ['file_name' => $f, 'sheet' => $name];
                    }
                }
            }
        }
        if ($cands === []) {
            CbrClient::fail('нет просканированных листов потоков: скачай выпуски (orfr.php fetch) и собери инвентаризацию (map.php --scan-dir DIR или orfr.php sheets FILE --save)', ['dir' => $dir]);
        }
        usort($cands, fn($a, $b) => [CbrClient::filePeriod((string)$a['file_name']), (string)$a['sheet']] <=> [CbrClient::filePeriod((string)$b['file_name']), (string)$b['sheet']]);
        $merged = [];
        $sources = [];
        foreach ($cands as $c) {
            $path = rtrim($dir, '/') . '/' . $c['file_name'];
            if (!is_file($path)) {
                continue;
            }
            try {
                $x = new CbrXlsx($path);
                $rows = $x->read((string)$c['sheet']);
            } catch (RuntimeException $e) {
                fwrite(STDERR, "skip {$path}: {$e->getMessage()}\n");
                continue;
            }
            $hdr = null;
            $dcol = null;
            foreach ($rows as $r) {
                foreach ([0, 1, 2] as $dc) {
                    if (is_string($r[$dc] ?? null) && trim(str_replace("\xC2\xA0", ' ', (string)$r[$dc])) === 'Дата') {
                        $hdr = $r;
                        $dcol = $dc;
                        break 2;
                    }
                }
            }
            if ($hdr === null) {
                continue;
            }
            $used = false;
            foreach ($rows as $r) {
                $key = CbrXlsx::monthKey($r[$dcol] ?? null);
                if ($key === null) {
                    continue;
                }
                // строка месяца берётся целиком из более свежего файла: категория,
                // исчезнувшая из свежего выпуска, не дотягивается из старого
                $vals = [];
                foreach ($hdr as $i => $cat) {
                    $v = $r[$i] ?? null;
                    if ($i > $dcol && is_string($cat) && trim($cat) !== '' && (is_int($v) || is_float($v))) {
                        $vals[trim($cat)] = $v;
                    }
                }
                if ($vals !== []) {
                    $merged[$key] = $vals;
                    $used = true;
                }
            }
            if ($used) {
                $sources[] = $c['file_name'] . ' → ' . $c['sheet'];
            }
        }
        $keys = array_keys(array_filter($merged, fn($v, $k) => ($d1 === null || $k >= $d1) && ($d2 === null || $k <= $d2), ARRAY_FILTER_USE_BOTH));
        sort($keys);
        $cats = [];
        foreach ($keys as $k) {
            foreach (array_keys($merged[$k]) as $c) {
                $cats[$c] = true;
            }
        }
        $cats = array_keys($cats);
        sort($cats);
        $rowsOut = [];
        foreach ($keys as $k) {
            $row = ['month' => $k];
            foreach ($cats as $c) {
                if (array_key_exists($c, $merged[$k])) {
                    $row[$c] = $merged[$k][$c];
                }
            }
            $rowsOut[] = $row;
        }
        $res = ['ok' => true, 'months' => count($keys), 'categories' => $cats, 'sources' => $sources, 'from' => $d1, 'to' => $d2];
        if ($outFile !== null) {
            $fp = fopen($outFile, 'w');
            fputcsv($fp, array_merge(['month'], $cats), ',', '"', '');
            foreach ($rowsOut as $row) {
                $line = [$row['month']];
                foreach ($cats as $c) {
                    $line[] = $row[$c] ?? '';
                }
                fputcsv($fp, $line, ',', '"', '');
            }
            fclose($fp);
            $res += ['out' => realpath($outFile), 'head' => array_slice($rowsOut, 0, 5)];
        } else {
            $res['rows'] = $rowsOut;
        }
        if ($keys === []) {
            $res['ok'] = false;
            $res['error'] = 'нет данных в диапазоне' . ($d1 !== null || $d2 !== null ? ' ' . ($d1 ?? '…') . '–' . ($d2 ?? '…') : '') . '; файлы: ' . implode(', ', array_column($cands, 'file_name'));
        }
        CbrClient::emit($res, $keys === [] ? 1 : 0);

    default:
        CbrClient::fail('неизвестная команда «' . $cmd . '»', ['usage' => $usage]);
}
