<?php
/**
 * cbr-core — чтение листов xlsx (выпуски ОРФР) без composer: ZipArchive + SimpleXML.
 *
 * Значения ячеек: null | int | float | string | bool | DateTimeImmutable (дата
 * или дата-время; часовой пояс UTC, время 00:00:00 — это дата).
 * Формулы отдаются по кэшированному значению (<v>), как data_only в openpyxl.
 *
 * Поддерживается то, что пишут Excel и openpyxl: общие строки, inlineStr,
 * формулы str/b/e, встроенные и пользовательские форматы дат, система дат 1900/1904.
 * Не поддерживается: наследование формата через cellStyleXfs, макросы, диаграммы.
 */
declare(strict_types=1);

final class CbrXlsx
{
    private const NS_MAIN = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    private const NS_REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    private const NS_PKG = 'http://schemas.openxmlformats.org/package/2006/relationships';

    private ZipArchive $zip;
    /** @var array<string,string> имя листа → путь XML внутри архива */
    private array $sheets = [];
    /** @var list<string> */
    private array $shared = [];
    /** @var array<int,bool> индекс cellXfs → формат даты или времени */
    private array $dateXf = [];
    private bool $date1904 = false;

    public function __construct(string $path)
    {
        if (!is_file($path)) {
            throw new RuntimeException('файл не найден: ' . $path);
        }
        $head = (string)file_get_contents($path, false, null, 0, 2);
        if ($head !== 'PK') {
            throw new RuntimeException('не xlsx (нет сигнатуры PK): ' . $path);
        }
        $this->zip = new ZipArchive();
        if ($this->zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('архив не открылся: ' . $path);
        }
        $this->loadStyles();
        $this->loadSharedStrings();
        $this->loadWorkbook();
    }

    public function __destruct()
    {
        if (isset($this->zip)) {
            $this->zip->close();
        }
    }

    /** @return list<string> */
    public function sheetNames(): array
    {
        return array_keys($this->sheets);
    }

    /**
     * Лист как таблица: строки от первой до последней непустой, в каждой — значения
     * по столбцам от 0 до последнего непустого; пустые ячейки — null.
     * @return list<list<mixed>>
     */
    public function read(string $sheet): array
    {
        if (!isset($this->sheets[$sheet])) {
            throw new RuntimeException('нет листа «' . $sheet . '»; листы: ' . implode(' | ', $this->sheetNames()));
        }
        $xml = $this->xml($this->sheets[$sheet]);
        $sheetData = $xml->children(self::NS_MAIN)->sheetData;
        $sparse = [];
        $maxCol = 0;
        $maxRow = 0;
        if ($sheetData !== null) {
            foreach ($sheetData->row as $row) {
                $r = [];
                foreach ($row->children(self::NS_MAIN)->c as $c) {
                    $attrs = $c->attributes();
                    $col = self::colIndex((string)($attrs['r'] ?? ''));
                    $v = $this->cellValue($c, (int)($attrs['s'] ?? 0));
                    if ($v !== null) {
                        $r[$col] = $v;
                        $maxCol = max($maxCol, $col);
                    }
                }
                $rowNo = (int)($row->attributes()['r'] ?? count($sparse) + 1);
                $sparse[$rowNo] = $r;
                $maxRow = max($maxRow, $rowNo);
            }
        }
        $rows = [];
        for ($i = 1; $i <= $maxRow; $i++) {
            $r = $sparse[$i] ?? [];
            $out = [];
            for ($c = 0; $c <= $maxCol; $c++) {
                $out[] = $r[$c] ?? null;
            }
            $rows[] = $out;
        }
        while ($rows !== [] && self::isEmptyRow($rows[count($rows) - 1])) {
            array_pop($rows);
        }
        return $rows;
    }

    /** Инвентаризация листа: как в orfr_sheets карты. */
    public function inventory(string $sheet): array
    {
        $rows = $this->read($sheet);
        $titleParts = [];
        foreach (array_slice($rows, 0, 2) as $r) {
            foreach ($r as $v) {
                if ($v !== null && $v !== '') {
                    $titleParts[] = self::toText($v);
                }
            }
        }
        $dcol = null;
        $dates = [];
        foreach ([0, 1, 2] as $dc) {
            $ds = [];
            foreach ($rows as $r) {
                if (($r[$dc] ?? null) instanceof DateTimeInterface) {
                    $ds[] = $r[$dc];
                }
            }
            if (count($ds) >= 3) {
                $dcol = $dc;
                $dates = $ds;
                break;
            }
        }
        $quarterly = false;
        foreach (array_slice($rows, 3, 9) as $r) {
            if (isset($r[1]) && is_string($r[1]) && stripos($r[1], 'квартал') !== false) {
                $quarterly = true;
                break;
            }
        }
        return [
            'sheet' => $sheet,
            'title' => mb_substr(implode(' ', $titleParts), 0, 110),
            'date_col' => $dcol,
            'range_start' => $dates === [] ? null : min($dates)->format('Y-m-d'),
            'range_end' => $dates === [] ? null : max($dates)->format('Y-m-d'),
            'n_dates' => count($dates),
            'quarterly' => $quarterly,
            'rows' => count($rows),
            'cols' => $rows === [] ? 0 : count($rows[0]),
        ];
    }

    /** Значение для JSON: дата → 'YYYY-MM-DD' (или с временем), остальное как есть. */
    public static function toJson(mixed $v): mixed
    {
        if ($v instanceof DateTimeInterface) {
            $t = $v->format('H:i:s');
            return $t === '00:00:00' ? $v->format('Y-m-d') : $v->format('Y-m-d H:i:s');
        }
        return $v;
    }

    /** Значение как текст (для заголовков). */
    public static function toText(mixed $v): string
    {
        if ($v === null) {
            return '';
        }
        if ($v instanceof DateTimeInterface) {
            return (string)self::toJson($v);
        }
        if (is_bool($v)) {
            return $v ? '1' : '0';
        }
        if (is_float($v)) {
            return (string)($v == (int)$v ? (int)$v : $v);
        }
        return (string)$v;
    }

    /** Ключ месяца «YYYY-MM» по дате или null. */
    public static function monthKey(mixed $v): ?string
    {
        return $v instanceof DateTimeInterface ? $v->format('Y-m') : null;
    }

    private static function isEmptyRow(array $r): bool
    {
        foreach ($r as $v) {
            if ($v !== null && $v !== '') {
                return false;
            }
        }
        return true;
    }

    /** «B3» → 1 (A=0). */
    private static function colIndex(string $ref): int
    {
        $n = 0;
        foreach (str_split(strtoupper((string)preg_replace('~[^A-Z]~', '', $ref))) as $ch) {
            $n = $n * 26 + (ord($ch) - 64);
        }
        return $n - 1;
    }

    private function xml(string $name): SimpleXMLElement
    {
        $s = $this->zip->getFromName($name);
        if ($s === false) {
            throw new RuntimeException('в архиве нет ' . $name);
        }
        $prev = libxml_use_internal_errors(true);
        $x = simplexml_load_string($s, SimpleXMLElement::class, 0, self::NS_MAIN);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if ($x === false) {
            throw new RuntimeException('XML не разобран: ' . $name);
        }
        return $x;
    }

    private function loadWorkbook(): void
    {
        $wb = $this->xml('xl/workbook.xml');
        $pr = $wb->children(self::NS_MAIN)->workbookPr;
        $this->date1904 = $pr !== null && (string)($pr->attributes()['date1904'] ?? '0') === '1';
        $targets = [];
        $rels = $this->xml('xl/_rels/workbook.xml.rels');
        foreach ($rels->children(self::NS_PKG)->Relationship as $rel) {
            $a = $rel->attributes();
            if (str_ends_with((string)$a['Type'], '/worksheet') === false) {
                continue; // листы-диаграммы и прочие части книги не читаем
            }
            $t = (string)$a['Target'];
            $targets[(string)$a['Id']] = str_starts_with($t, '/') ? ltrim($t, '/') : 'xl/' . $t;
        }
        foreach ($wb->children(self::NS_MAIN)->sheets->sheet as $sheet) {
            $id = (string)$sheet->attributes(self::NS_REL)['id'];
            if (isset($targets[$id])) {
                $this->sheets[(string)$sheet->attributes()['name']] = $targets[$id];
            }
        }
    }

    private function loadSharedStrings(): void
    {
        if ($this->zip->locateName('xl/sharedStrings.xml') === false) {
            return;
        }
        $sx = $this->xml('xl/sharedStrings.xml');
        foreach ($sx->children(self::NS_MAIN)->si as $si) {
            $text = '';
            foreach ($si->children(self::NS_MAIN) as $child) {
                if ($child->getName() === 't') {
                    $text .= (string)$child;
                } elseif ($child->getName() === 'r') {
                    foreach ($child->children(self::NS_MAIN) as $rc) {
                        if ($rc->getName() === 't') {
                            $text .= (string)$rc;
                        }
                    }
                }
            }
            $this->shared[] = $text;
        }
    }

    private function loadStyles(): void
    {
        if ($this->zip->locateName('xl/styles.xml') === false) {
            return;
        }
        $st = $this->xml('xl/styles.xml')->children(self::NS_MAIN);
        $custom = [];
        if (isset($st->numFmts)) {
            foreach ($st->numFmts->numFmt as $nf) {
                $custom[(int)$nf->attributes()['numFmtId']] = (string)$nf->attributes()['formatCode'];
            }
        }
        if (isset($st->cellXfs)) {
            // индекс cellXf = позиция элемента (ключи SimpleXML тут — имена тегов, не номера)
            $i = 0;
            foreach ($st->cellXfs->xf as $xf) {
                $id = (int)($xf->attributes()['numFmtId'] ?? 0);
                $this->dateXf[$i] = self::isDateFormat($id, $custom[$id] ?? '');
                $i++;
            }
        }
    }

    /** Встроенные форматы даты и времени: 14–22, 45–47; пользовательские — по коду формата. */
    private static function isDateFormat(int $numFmtId, string $code): bool
    {
        if (($numFmtId >= 14 && $numFmtId <= 22) || ($numFmtId >= 45 && $numFmtId <= 47)) {
            return true;
        }
        if ($numFmtId < 164) {
            return false;
        }
        // убираем литералы в кавычках, секции в скобках ([Red], [$-419]), экранированные символы и заполнители
        $c = preg_replace(['~"[^"]*"~', '~\[[^\]]*\]~', '~\\\\.~', '~_.~', '~\*~'], '', $code) ?? '';
        return preg_match('~[ymdhs]~i', $c) === 1;
    }

    private function cellValue(SimpleXMLElement $c, int $style): mixed
    {
        $t = (string)($c->attributes()['t'] ?? 'n');
        $children = $c->children(self::NS_MAIN);
        if ($t === 'inlineStr') {
            $text = '';
            if (isset($children->is)) {
                foreach ($children->is->children(self::NS_MAIN) as $child) {
                    if ($child->getName() === 't') {
                        $text .= (string)$child;
                    } elseif ($child->getName() === 'r') {
                        foreach ($child->children(self::NS_MAIN) as $rc) {
                            if ($rc->getName() === 't') {
                                $text .= (string)$rc;
                            }
                        }
                    }
                }
            }
            return $text;
        }
        if (!isset($children->v)) {
            return null;
        }
        $raw = (string)$children->v;
        if ($t === 's') {
            return $this->shared[(int)$raw] ?? null;
        }
        if ($t === 'str' || $t === 'e') {
            return $raw;
        }
        if ($t === 'b') {
            return $raw === '1';
        }
        if ($raw === '') {
            return null;
        }
        if (!is_numeric($raw)) {
            return $raw;
        }
        if (($this->dateXf[$style] ?? false) && (float)$raw >= 1) {
            return self::serialToDate((float)$raw, $this->date1904);
        }
        if (preg_match('~^-?\d{1,15}$~', $raw) === 1) {
            return (int)$raw;
        }
        return (float)$raw;
    }

    /** Серийное число Excel → дата (UTC). Эпоха: 1900-12-30 (система 1900) или 1904-01-01. */
    private static function serialToDate(float $serial, bool $date1904): DateTimeImmutable
    {
        $epochDays = $date1904 ? 24107 : 25569;
        $ts = (int)round(($serial - $epochDays) * 86400);
        return (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone('UTC'));
    }
}
