<?php
/**
 * Общие помощники офлайн-тестов cbr-core. Сеть — только localhost-сервер фикстур;
 * реальные cbr.ru, карта пользователя и внешние API не трогаются.
 */
declare(strict_types=1);

$GLOBALS['TEST_FAIL'] = 0;
$GLOBALS['TEST_N'] = 0;

function check(bool $cond, string $label): void
{
    $GLOBALS['TEST_N']++;
    if (!$cond) {
        $GLOBALS['TEST_FAIL']++;
        fwrite(STDERR, "FAIL: {$label}\n");
    }
}

function lintOk(string $file): bool
{
    $o = [];
    exec('php -l ' . escapeshellarg($file) . ' 2>&1', $o, $rc);
    return $rc === 0;
}

/** @return array{rc:int,stdout:string,stderr:string} */
function runProc(string $cmd, array $env = [], ?string $cwd = null): array
{
    $envArr = getenv();
    foreach ($env as $k => $v) {
        $envArr[$k] = $v;
    }
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, $envArr);
    if (!is_resource($proc)) {
        throw new RuntimeException('proc_open failed: ' . $cmd);
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]) ?: '';
    $stderr = stream_get_contents($pipes[2]) ?: '';
    fclose($pipes[1]);
    fclose($pipes[2]);
    return ['rc' => proc_close($proc), 'stdout' => $stdout, 'stderr' => $stderr];
}

/** @param list<string> $args @param array<string,string> $env */
function runPhp(string $script, array $args = [], array $env = []): array
{
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script);
    foreach ($args as $a) {
        $cmd .= ' ' . escapeshellarg($a);
    }
    return runProc($cmd, $env);
}

/** @return array{proc:resource,url:string} */
function startFixtureServer(): array
{
    $sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if (!is_resource($sock)) {
        throw new RuntimeException("no free port: {$errstr}");
    }
    $name = (string)stream_socket_get_name($sock, false);
    fclose($sock);
    $port = (int)substr(strrchr($name, ':'), 1);
    $proc = proc_open('php -S 127.0.0.1:' . $port . ' ' . escapeshellarg(__DIR__ . '/fixtures/router.php'), [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    if (!is_resource($proc)) {
        throw new RuntimeException('fixture server not started');
    }
    fclose($pipes[0]);
    $deadline = microtime(true) + 10;
    do {
        $c = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
        if (is_resource($c)) {
            fclose($c);
            return ['proc' => $proc, 'url' => 'http://127.0.0.1:' . $port];
        }
        usleep(50000);
    } while (microtime(true) < $deadline);
    proc_terminate($proc);
    proc_close($proc);
    throw new RuntimeException('fixture server not ready');
}

/** @param array{proc:resource}|null $server */
function stopFixtureServer(?array $server): void
{
    if ($server !== null) {
        proc_terminate($server['proc']);
        proc_close($server['proc']);
    }
}

/** @return array<string,string> */
function fixtureEnv(string $url): array
{
    return ['CBR_CORE_BASE_URL' => $url, 'CBR_CORE_CRAWL_PAUSE_US' => '0'];
}

function testTmp(string $suffix = ''): string
{
    $dir = sys_get_temp_dir() . '/cbr_core_test_' . getmypid() . $suffix;
    if (!is_dir($dir)) {
        mkdir($dir, 0777, true);
    }
    return $dir;
}

function rmrf(string $dir): void
{
    if (is_dir($dir)) {
        exec('rm -rf ' . escapeshellarg($dir));
    }
}

function readJson(string $text): array
{
    $d = json_decode($text, true);
    check(is_array($d), 'stdout — JSON: ' . substr($text, 0, 120));
    return is_array($d) ? $d : [];
}

/**
 * Минимальный xlsx с общими строками, датами, inlineStr, формулой и chartsheet.
 * Собирается ZipArchive, чтобы тесты не зависели от openpyxl и composer.
 */
function makeXlsxFixture(string $path): void
{
    $dir = dirname($path);
    if (!is_dir($dir)) {
        mkdir($dir, 0777, true);
    }
    $main = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    $rel = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    $pkg = 'http://schemas.openxmlformats.org/package/2006/relationships';
    $strings = ['Дата', 'Покупки/продажи акций по категориям участников', 'Физические лица', 'НФО', 'Тест', 'Прочие Банки'];
    $si = '';
    foreach ($strings as $s) {
        $si .= '<si><t>' . htmlspecialchars($s, ENT_XML1) . '</t></si>';
    }
    $row = static function (int $n, array $cells): string {
        $out = '<row r="' . $n . '">';
        foreach ($cells as $ref => $cell) {
            $out .= '<c r="' . $ref . '"' . ($cell['s'] !== null ? ' s="' . $cell['s'] . '"' : '') . ($cell['t'] !== null ? ' t="' . $cell['t'] . '"' : '') . '>' . ($cell['f'] ?? '') . ($cell['v'] !== null ? '<v>' . $cell['v'] . '</v>' : '') . ($cell['is'] ?? '') . '</c>';
        }
        return $out . '</row>';
    };
    $sheet = '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="' . $main . '"><sheetData>'
        . $row(1, ['A1' => ['s' => 0, 't' => 's', 'v' => 1]])
        . $row(2, ['A2' => ['s' => 0, 't' => 's', 'v' => 0], 'B2' => ['s' => 0, 't' => 's', 'v' => 2], 'C2' => ['s' => 0, 't' => 's', 'v' => 3]])
        . $row(3, ['A3' => ['s' => 1, 't' => null, 'v' => 44927], 'B3' => ['s' => 0, 't' => null, 'v' => 1.5], 'C3' => ['s' => 0, 't' => null, 'v' => 2]])
        . $row(4, ['A4' => ['s' => 1, 't' => null, 'v' => 44958], 'B4' => ['s' => 0, 't' => null, 'v' => 2.5], 'C4' => ['s' => 0, 't' => null, 'v' => 3]])
        . $row(5, ['A5' => ['s' => 2, 't' => null, 'v' => 44986], 'B5' => ['s' => 0, 't' => null, 'v' => 3.5], 'C5' => ['s' => 0, 't' => null, 'v' => 4]])
        . $row(6, ['A6' => ['s' => 0, 't' => 'inlineStr', 'v' => null, 'is' => '<is><t>текст</t></is>'], 'B6' => ['s' => 0, 't' => null, 'v' => 3, 'f' => '<f>1+2</f>'], 'C6' => ['s' => 0, 't' => 's', 'v' => 4]])
        . '</sheetData></worksheet>';
    $workbook = '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="' . $main . '" xmlns:r="' . $rel . '"><sheets><sheet name="Потоки" sheetId="1" r:id="rId1"/><sheet name="График" sheetId="2" r:id="rId2"/></sheets></workbook>';
    $rels = '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="' . $pkg . '"><Relationship Id="rId1" Type="' . $rel . '/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="' . $rel . '/chartsheet" Target="chartsheets/sheet2.xml"/></Relationships>';
    $styles = '<?xml version="1.0" encoding="UTF-8"?><styleSheet xmlns="' . $main . '"><numFmts count="1"><numFmt numFmtId="164" formatCode="dd.mm.yyyy"/></numFmts><cellXfs count="3"><xf numFmtId="0"/><xf numFmtId="14" applyNumberFormat="1"/><xf numFmtId="164" applyNumberFormat="1"/></cellXfs></styleSheet>';
    $zip = new ZipArchive();
    check($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true, 'xlsx fixture: архив создан');
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="xml" ContentType="application/xml"/><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/></Types>');
    $zip->addFromString('xl/workbook.xml', $workbook);
    $zip->addFromString('xl/_rels/workbook.xml.rels', $rels);
    $zip->addFromString('xl/styles.xml', $styles);
    $zip->addFromString('xl/sharedStrings.xml', '<?xml version="1.0"?><sst xmlns="' . $main . '" count="6" uniqueCount="6">' . $si . '</sst>');
    $zip->addFromString('xl/worksheets/sheet1.xml', $sheet);
    $zip->addFromString('xl/chartsheets/sheet2.xml', '<?xml version="1.0"?><chartsheet xmlns="' . $main . '"/>');
    $zip->close();
}

function testFinish(string $label): never
{
    $fail = $GLOBALS['TEST_FAIL'];
    $n = $GLOBALS['TEST_N'];
    if ($fail > 0) {
        fwrite(STDERR, "{$label}: {$fail} из {$n} тестов упали\n");
        exit(1);
    }
    echo "{$label}: OK, {$n} тестов\n";
    exit(0);
}
