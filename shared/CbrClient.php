<?php
/**
 * cbr-core — общий клиент сайта и API Банка России (cbr.ru): SQLite-карта сайта
 * как кэш, поиск сайта, индекс выпусков ОРФР.
 *
 * PHP 8.4+, ext-curl, pdo_sqlite, mbstring. Без composer.
 * Схема карты совместима с картой, собранной ранней версией навыка.
 *
 * Env (только для тестов и диагностики): CBR_CORE_BASE_URL — вместо https://cbr.ru,
 * CBR_CORE_CRAWL_PAUSE_US — пауза между запросами краулинга, микросекунды.
 */
declare(strict_types=1);

final class CbrClient
{
    public const UA = 'Mozilla/5.0 (research; cbr-core)';
    public const HOST = 'https://cbr.ru';
    public const DB_DEFAULT = __DIR__ . '/../data/cbr_map.sqlite';
    public const DATA_DIR = __DIR__ . '/../data';
    public const DOWNLOADS_DIR = __DIR__ . '/../data/downloads';
    public const ASSETS_DIR = __DIR__ . '/../assets';
    /** Темп краулинга: пауза между запросами, мкс. */
    public const CRAWL_PAUSE_US = 700000;
    /** Темп обновления индекса ОРФР: пауза между запросами страниц выпусков, мкс. */
    public const ORFR_PAUSE_US = 700000;
    /** Сиды краулинга по умолчанию: разделы сайта. */
    public const CRAWL_SEEDS = ['/development/', '/analytics/finstab/', '/statistics/data-service/'];

    /**
     * Ссылка на файл-материал: файл из коллекций и документов, файл из /vfs/
     * или любой путь с известным расширением. Возвращает kind (расширение) или null.
     */
    public const MATERIAL_RE = '~^/(?:Collection/Collection|Content/Document|Content/SaveToPdf)/File/\d+/[^ ]*$~i';
    public const MATERIAL_EXT_RE = '~\.(pdf|xlsx?|docx?|csv|pptx?|zip|rar|7z|rtf)$~i';

    public const SCHEMA = <<<SQL
CREATE TABLE IF NOT EXISTS meta(key TEXT PRIMARY KEY, value TEXT);
CREATE TABLE IF NOT EXISTS fetch_log(
  id INTEGER PRIMARY KEY, ts TEXT, url TEXT, status INTEGER, bytes INTEGER, note TEXT);
CREATE TABLE IF NOT EXISTS sitemap_pages(
  url TEXT PRIMARY KEY, title TEXT, depth INTEGER, parent_url TEXT, section TEXT,
  first_seen TEXT, last_seen TEXT, source TEXT DEFAULT 'sitemap', discovered_via TEXT);
CREATE TABLE IF NOT EXISTS orfr_releases(
  period_key TEXT PRIMARY KEY, year INTEGER, label TEXT, pub_date TEXT,
  pdf_url TEXT, pdf_page TEXT, xlsx_url TEXT, xlsx_pub TEXT, xlsx_format TEXT,
  first_seen TEXT, last_seen TEXT);
CREATE TABLE IF NOT EXISTS orfr_sheets(
  file_name TEXT, sheet TEXT, title TEXT, date_col INTEGER,
  range_start TEXT, range_end TEXT, n_dates INTEGER, quarterly INTEGER,
  scanned_at TEXT, PRIMARY KEY(file_name, sheet));
CREATE TABLE IF NOT EXISTS series(
  series_id INTEGER PRIMARY KEY, name TEXT, granularity TEXT, coverage TEXT, notes TEXT);
CREATE TABLE IF NOT EXISTS series_locations(
  series_id INTEGER, file_name TEXT, sheet TEXT, date_col TEXT, notes TEXT,
  PRIMARY KEY(series_id, file_name, sheet));
CREATE TABLE IF NOT EXISTS materials(
  url TEXT PRIMARY KEY, kind TEXT, title TEXT, found_on TEXT, first_seen TEXT, last_seen TEXT);
CREATE TABLE IF NOT EXISTS api_endpoints(
  id INTEGER PRIMARY KEY, service TEXT, method TEXT, path TEXT, description TEXT,
  params TEXT, doc_url TEXT);
CREATE TABLE IF NOT EXISTS search_suggest(id INTEGER PRIMARY KEY, prefix TEXT, phrase TEXT, ts TEXT);
CREATE TABLE IF NOT EXISTS search_queries(id INTEGER PRIMARY KEY, ts TEXT, query TEXT, n_results INTEGER);
CREATE INDEX IF NOT EXISTS idx_pages_lower ON sitemap_pages(LOWER(url));
CREATE INDEX IF NOT EXISTS idx_materials_lower ON materials(LOWER(url));
SQL;

    /** Адрес сайта: https://cbr.ru или CBR_CORE_BASE_URL (тесты). Без завершающего слэша. */
    public static function host(): string
    {
        $h = getenv('CBR_CORE_BASE_URL');
        return rtrim($h !== false && $h !== '' ? $h : self::HOST, '/');
    }

    public static function crawlPauseUs(): int
    {
        $v = getenv('CBR_CORE_CRAWL_PAUSE_US');
        return $v !== false && $v !== '' ? max(0, (int)$v) : self::CRAWL_PAUSE_US;
    }

    public static function now(): string
    {
        return date('Y-m-d H:i:s');
    }

    public static function connect(?string $db = null): PDO
    {
        $path = $db ?? self::DB_DEFAULT;
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        $pdo = new PDO('sqlite:' . $path);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec(self::SCHEMA);
        // уникальный индекс по эндпоинтам: дубли старых карт убираем до его создания
        $pdo->exec('DELETE FROM api_endpoints WHERE id NOT IN (SELECT MIN(id) FROM api_endpoints GROUP BY service, method, path)');
        $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS ux_api_endpoint ON api_endpoints(service, method, path)');
        return $pdo;
    }

    /** Соединение только для чтения; файл карты должен существовать. */
    public static function connectReadonly(?string $db = null): PDO
    {
        $path = $db ?? self::DB_DEFAULT;
        if (!is_file($path)) {
            throw new RuntimeException('карта не создана: ' . $path . ' — сначала запусти map.php');
        }
        $pdo = new PDO('sqlite:file:' . $path . '?mode=ro');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        return $pdo;
    }

    /** GET через curl (gzip запрашивается и распаковывается curl; магия тела — запас). */
    public static function fetch(string $url, int $timeout = 60): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_ENCODING => '',
            CURLOPT_USERAGENT => self::UA,
        ]);
        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if (!is_string($body)) {
            return ['body' => $err, 'status' => 0];
        }
        if (str_starts_with($body, "\x1f\x8b")) {
            $un = gzdecode($body);
            if ($un !== false) {
                $body = $un;
            }
        }
        return ['body' => $body, 'status' => $status];
    }

    public static function log(PDO $pdo, string $url, int $status, int $bytes, string $note = ''): void
    {
        $pdo->prepare('INSERT INTO fetch_log(ts,url,status,bytes,note) VALUES(?,?,?,?,?)')
            ->execute([self::now(), $url, $status, $bytes, $note]);
    }

    /** Disallow-правила robots.txt для User-agent: *. */
    public static function robotsDisallows(): array
    {
        $r = self::fetch(self::host() . '/robots.txt');
        $rules = [];
        if ($r['status'] !== 200) {
            return $rules;
        }
        $ua = null;
        foreach (preg_split('/\r\n|\r|\n/', $r['body']) as $line) {
            $line = trim($line);
            if (stripos($line, 'user-agent:') === 0) {
                $ua = trim(substr($line, 11));
            } elseif (stripos($line, 'disallow:') === 0 && $ua === '*') {
                $p = trim(substr($line, 9));
                if ($p !== '') {
                    $rules[] = $p;
                }
            }
        }
        return $rules;
    }

    /** Путь разрешён robots, если ни одно правило не накрывает его (префикс или *). */
    public static function allowed(string $path, array $rules): bool
    {
        foreach ($rules as $r) {
            if (str_contains($r, '*')) {
                $pat = '~^' . str_replace('\*', '.*', preg_quote($r, '~')) . '~';
                if (preg_match($pat, $path) === 1) {
                    return false;
                }
            } elseif (str_starts_with($path, rtrim($r, '*'))) {
                return false;
            }
        }
        return true;
    }

    /** Путь того же сайта: абсолютный адрес или путь от корня. */
    public static function normUrl(string $href): string
    {
        return str_starts_with($href, 'http') ? $href : self::host() . $href;
    }

    /** Вид материала по ссылке: расширение в нижнем регистре, `file` — без расширения, null — не файл. */
    public static function materialKind(string $href): ?string
    {
        $path = parse_url($href, PHP_URL_PATH) ?: $href;
        if (preg_match(self::MATERIAL_RE, $path) === 1) {
            $ext = self::materialExt($path);
            return $ext ?? 'file';
        }
        if (str_starts_with($path, '/vfs/')) {
            return self::materialExt($path) ?? 'file';
        }
        return self::materialExt($path);
    }

    private static function materialExt(string $path): ?string
    {
        return preg_match(self::MATERIAL_EXT_RE, $path, $m) === 1 ? strtolower($m[1]) : null;
    }

    /** Текст без тегов и сущностей HTML, с одинарными пробелами. */
    public static function cleanText(string $s): string
    {
        $s = html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $s = str_replace("\xC2\xA0", ' ', $s);
        $s = preg_replace('~\s+~u', ' ', $s) ?? '';
        return trim(mb_scrub($s));
    }

    /**
     * Ссылки страницы: [href, title]. Если есть <main id="content"> — только из него.
     * Фрагмент (#…) отбрасывается, сущности HTML раскрываются.
     * @return list<array{0:string,1:string}>
     */
    public static function pageLinks(string $body): array
    {
        $b = $body;
        if (preg_match('~<main id="content">(.*?)</main>~s', $body, $m) === 1) {
            $b = $m[1];
        }
        $out = [];
        if (preg_match_all('~<a\b[^>]*\bhref="([^"]*)"[^>]*>(.*?)</a>~s', $b, $m, PREG_SET_ORDER) === 0) {
            return $out;
        }
        foreach ($m as $a) {
            $href = explode('#', $a[1], 2)[0];
            $href = html_entity_decode($href, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($href === '' || stripos($href, 'javascript:') === 0) {
                continue;
            }
            $out[] = [$href, self::cleanText($a[2])];
        }
        return $out;
    }

    /**
     * Идемпотентный апсерт страницы: first_seen не трогаем, last_seen обновляем.
     * $hierarchy = true — обновить и depth/parent_url/section (источник — полная карта раздела).
     * Возвращает true, если страница новая.
     */
    public static function upsertPage(PDO $pdo, string $url, ?string $title, ?int $depth, ?string $parent, ?string $section, string $source, ?string $via, bool $hierarchy = false): bool
    {
        $st = $pdo->prepare('SELECT url FROM sitemap_pages WHERE LOWER(url)=LOWER(?)');
        $st->execute([$url]);
        $row = $st->fetch(PDO::FETCH_COLUMN);
        if ($row === false) {
            $pdo->prepare('INSERT INTO sitemap_pages(url,title,depth,parent_url,section,first_seen,last_seen,source,discovered_via) VALUES(?,?,?,?,?,?,?,?,?)')
                ->execute([$url, $title, $depth, $parent, $section, self::now(), self::now(), $source, $via]);
            return true;
        }
        if ($hierarchy) {
            $pdo->prepare("UPDATE sitemap_pages SET title=COALESCE(NULLIF(?,''),title), depth=?, parent_url=?, section=?, last_seen=?, source=CASE WHEN source='sitemap' THEN ? ELSE source END, discovered_via=COALESCE(discovered_via,?) WHERE url=?")
                ->execute([$title ?? '', $depth, $parent, $section, self::now(), $source, $via, $row]);
        } else {
            $pdo->prepare("UPDATE sitemap_pages SET title=COALESCE(NULLIF(?,''),title), last_seen=?, source=CASE WHEN source='sitemap' THEN ? ELSE source END, discovered_via=COALESCE(discovered_via,?) WHERE url=?")
                ->execute([$title ?? '', self::now(), $source, $via, $row]);
        }
        return false;
    }

    /** Итемпотентный апсерт материала (файла). Возвращает true, если материал новый. */
    public static function upsertMaterial(PDO $pdo, string $url, ?string $title, string $foundOn): bool
    {
        $kind = self::materialKind($url) ?? 'file';
        $st = $pdo->prepare('SELECT url FROM materials WHERE LOWER(url)=LOWER(?)');
        $st->execute([$url]);
        $row = $st->fetch(PDO::FETCH_COLUMN);
        if ($row === false) {
            $pdo->prepare('INSERT INTO materials(url,kind,title,found_on,first_seen,last_seen) VALUES(?,?,?,?,?,?)')
                ->execute([$url, $kind, $title, $foundOn, self::now(), self::now()]);
            return true;
        }
        $pdo->prepare("UPDATE materials SET kind=?, title=COALESCE(NULLIF(?,''),title), last_seen=? WHERE url=?")
            ->execute([$kind, $title ?? '', self::now(), $row]);
        return false;
    }

    /** Разбор аргументов: позиционные + --key value + флаги. */
    public static function argv(array $argv, array $flags = []): array
    {
        $opt = [];
        $pos = [];
        $n = count($argv);
        for ($i = 1; $i < $n; $i++) {
            $a = $argv[$i];
            if (str_starts_with($a, '--')) {
                $k = substr($a, 2);
                if (in_array($k, $flags, true)) {
                    $opt[$k] = true;
                } else {
                    $opt[$k] = $argv[$i + 1] ?? '';
                    $i++;
                }
            } else {
                $pos[] = $a;
            }
        }
        return [$pos, $opt];
    }

    /** Период выпуска из имени файла: charts_ORFR_2023-12.xlsx / ORFR_2025-10.xlsx → 202312, нет — 0. */
    public static function filePeriod(string $name): int
    {
        return preg_match('~(\d{4})-(\d{1,2})~i', $name, $m) === 1 ? (int)$m[1] * 100 + (int)$m[2] : 0;
    }

    /** Значение опции как строка или null, если опция не задана или пуста. */
    public static function optString(array $opt, string $key): ?string
    {
        $v = $opt[$key] ?? null;
        return is_string($v) && $v !== '' ? $v : null;
    }

    /** Значение опции как целое ≥ $min или null; иначе — отказ с JSON-ошибкой. */
    public static function optInt(array $opt, string $key, int $min, ?int $default = null): ?int
    {
        $v = self::optString($opt, $key);
        if ($v === null) {
            return $default;
        }
        if (preg_match('~^-?\d+$~', $v) !== 1 || (int)$v < $min) {
            self::fail("--{$key}: ожидалось целое ≥ {$min}, получено «{$v}»");
        }
        return (int)$v;
    }

    /** Обязательная опция; без неё — отказ с JSON-ошибкой. */
    public static function requireOpt(array $opt, string $key, string $usage): string
    {
        $v = self::optString($opt, $key);
        if ($v === null) {
            self::fail("нужна опция --{$key}", ['usage' => $usage]);
        }
        return $v;
    }

    /** Печать результата: JSON в stdout, код выхода 0/1. */
    public static function emit(array $json, int $exit = 0): never
    {
        echo json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE), "\n";
        exit($exit);
    }

    /** Отказ: причина в stderr и в JSON (ok=false, error), код выхода 1. */
    public static function fail(string $error, array $extra = [], int $exit = 1): never
    {
        fwrite(STDERR, 'error: ' . $error . "\n");
        self::emit(['ok' => false, 'error' => $error] + $extra, $exit);
    }

    /** Пауза темпа (мкс), если пауза задана. */
    public static function pauseUs(int $us): void
    {
        if ($us > 0) {
            usleep($us);
        }
    }
}
