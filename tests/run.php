<?php
/**
 * Раннер тестов cbr-core. Один тестовый файл — на один тестируемый:
 * scripts/x.php → tests/scripts/x.php, shared/X.php → tests/shared/x.php.
 * Запуск: php tests/run.php (из любого каталога). Код выхода 0/1.
 */
declare(strict_types=1);
$tests = [
    'docs/skill-md.php', 'docs/md-hygiene.php',
    'shared/cbrclient.php', 'shared/cbrxlsx.php',
    'scripts/map.php', 'scripts/search.php', 'scripts/orfr.php',
    'scripts/dataservice.php', 'scripts/query.php',
];
$fail = [];
foreach ($tests as $t) {
    $o = [];
    exec('php ' . escapeshellarg(__DIR__ . '/' . $t) . ' 2>&1', $o, $rc);
    echo ($rc === 0 ? 'OK  ' : 'FAIL ') . $t . "\n";
    if ($rc !== 0) {
        $fail[] = $t;
        echo implode("\n", $o), "\n";
    }
}
if ($fail !== []) {
    fwrite(STDERR, 'FAIL: ' . implode(', ', $fail) . "\n");
    exit(1);
}
