<?php
/** Тесты shared/CbrXlsx.php: xlsx без внешних библиотек, даты и значения. */
declare(strict_types=1);
require_once __DIR__ . '/../lib.php';
require_once dirname(__DIR__, 2) . '/shared/CbrXlsx.php';

$dir = testTmp('_xlsx');
$file = $dir . '/ORFR_2023-01.xlsx';
makeXlsxFixture($file);
$x = new CbrXlsx($file);
check($x->sheetNames() === ['Потоки'], 'xlsx: chartsheet исключён');
$rows = $x->read('Потоки');
check(count($rows) === 6, 'xlsx: строки');
check($rows[0][0] === 'Покупки/продажи акций по категориям участников', 'xlsx: общая строка');
check($rows[1][0] === 'Дата' && $rows[1][1] === 'Физические лица', 'xlsx: заголовок');
check($rows[2][0] instanceof DateTimeImmutable && $rows[2][0]->format('Y-m-d') === '2023-01-01', 'xlsx: встроенный формат даты');
check($rows[4][0] instanceof DateTimeImmutable && $rows[4][0]->format('Y-m-d') === '2023-03-01', 'xlsx: пользовательский формат даты');
check($rows[2][1] === 1.5 && $rows[3][2] === 3, 'xlsx: числа');
check($rows[5][0] === 'текст' && $rows[5][1] === 3 && $rows[5][2] === 'Тест', 'xlsx: inlineStr и кэш формулы');
$inv = $x->inventory('Потоки');
check($inv['date_col'] === 0 && $inv['n_dates'] === 3 && $inv['range_start'] === '2023-01-01' && $inv['range_end'] === '2023-03-01', 'xlsx: инвентаризация дат');
check($inv['quarterly'] === false, 'xlsx: quarterly=false');
check(CbrXlsx::monthKey($rows[2][0]) === '2023-01', 'xlsx: monthKey');
check(CbrXlsx::toJson($rows[2][0]) === '2023-01-01', 'xlsx: дата в JSON');
$bad = false;
try {
    new CbrXlsx($dir . '/missing.xlsx');
} catch (RuntimeException $e) {
    $bad = str_contains($e->getMessage(), 'не найден');
}
check($bad, 'xlsx: отсутствующий файл — понятная ошибка');
rmrf($dir);
testFinish('shared/cbrxlsx');
