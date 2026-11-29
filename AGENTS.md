# AGENTS.md — для ИИ-агентов, разрабатывающих этот репозиторий

## Что это за проект

**cbr-core** — навык для ИИ-агентов: открытые материалы и статистика Банка России.
Агент получает документы и ряды через карту сайта, точечный поиск, выпуски ОРФР и REST-API.
Скрипты — примитивы доступа и чтения, а не аналитический вывод; решение о значении данных
остаётся за агентом и навыком разбора.

Назначение файлов:

- `SKILL.md` — агенту-пользователю: когда применять, шаги, опции, результат и границы.
- `README.md` — человеку: зачем навык, установка, зависимости, устройство и правила.
- `AGENTS.md` — агенту-разработчику: архитектура, контракты и разработка.
- `CHANGELOG.md` — история улучшений: проблема → решение → PR.
- `references/` — переиспользуемые факты о сайте и данных с датой проверки.

Навык устанавливается в рабочие проекты симлинком или git-клоном. После мержа в `main`
синхронизируй установленные клоны (`git pull --ff-only`); симлинки обновляются сами.

## Архитектура

```
shared/CbrClient.php  — HTTP curl, PDO-схема, robots, апсерты, argv, JSON/ошибки
shared/CbrXlsx.php    — xlsx через ZipArchive + SimpleXML, даты и инвентаризация
scripts/map.php       — sitemap → sitemap_pages; индекс ОРФР → orfr_releases;
                        assets/seed-series.json → series/orfr_sheets; OpenAPI → api_endpoints;
                        --crawl и --scan-dir
scripts/search.php    — /search/?Text=… и /Content/SearchSuggest/Suggest; находки → карта
scripts/orfr.php      — releases/fetch/sheets/read/flows
scripts/dataservice.php — publications/datasets/measures/years/description/data/dataex
scripts/query.php     — один SELECT/WITH к read-only PDO
assets/               — seed-series.json и cbr-openapi.json (версионируются)
references/api.md     — механика API, sitemap, robots и доступ
references/map.md     — схема карты и типовые запросы
references/orfr.md    — покрытие и ловушки xlsx ОРФР
tests/                — зеркальные офлайн-тесты, фикстуры и раннер
.github/workflows/ci.yml — php -l и php tests/run.php на push/PR
```

Все скрипты: результат — JSON в stdout, прогресс и предупреждения — в stderr, код выхода 0/1.
Секреты в JSON не попадают. Скрипт определяет свой корень через `__DIR__`, поэтому каталог
запуска не важен. По умолчанию пишут только в `data/` навыка или в явный `--db`/`--out`.

Контракты (менять только с записью в CHANGELOG и обновлением тестов):

- `map.php`: `ok`, `db`, `last_update`, `sitemap{blocks,links,new,removed,status}`,
  `orfr{releases,xlsx,new,pages_fetched,status}`, `seed`, `api_endpoints`, `counts`;
  опционально `crawl`, `scan`, `errors[]`, `warnings[]`.
- `search.php`: `ok`, `query`, `page`, `total`, `new`, `results[]{rank,url,title,kind,date,section}`;
  для suggest — `suggest{prefix,status,phrases[]}`.
- `orfr.php releases`: `releases[]{period,year,month,label,pub_date,pdf_url,xlsx_url,xlsx_format}`.
  `fetch`: `files[]{kind,url,path,bytes}`, `failed[]`. `sheets`: `sheets[]{sheet,title,date_col,
  range_start,range_end,n_dates,quarterly,rows,cols}`. `read`: `rows[]`, `n_rows`, `cols`,
  `out`, `truncated`. `flows`: `months`, `categories[]`, `sources[]`, `rows[]`/`out`.
- `dataservice.php`: справочники — `data`; ряды — `n`, `rows[]`, `meta`, опционально `out`,
  `bytes`, `head`, `truncated`, `note`. Полный ответ сохраняется только через `--out`.
- `query.php`: `rows[]`, `columns[]`, `n`, `truncated`, `limit`, `db`; разрешён один SELECT/WITH.

## Правила разработки

- Прямые коммиты в `main` запрещены: ветка → PR → merge. После мержа обнови установленные клоны.
- PHP 8.4+, без composer. Общий код — в `shared/`, скрипты — в `scripts/`.
- Для каждого скрипта — зеркальный тест: `scripts/x.php` → `tests/scripts/x.php`,
  `shared/X.php` → `tests/shared/x.php`; зарегистрируй в `tests/run.php`.
- Тесты офлайн: HTTP — `tests/fixtures/router.php` на localhost; xlsx — синтетическая фикстура
  через ZipArchive. Реальные cbr.ru, карта пользователя и внешние API тесты не трогают.
- Перед PR: `php -l` для всех PHP и `php tests/run.php`. CI повторяет эти проверки.
- Только чтение сайта; robots.txt и пауза 0,7 с обязательны. `/search/` не краулить.
- Секретов у API нет; конфиг не добавлять без необходимости. `data/cbr_map.sqlite` — общий
  снимок, коммитим его; `data/downloads/` — в `.gitignore`. После намеренного обновления карты
  запускай `map.php`, проверяй состав и коммить SQLite вместе с изменением навыка.
- Новые факты о сайте, API и xlsx фиксируй в `references/` с датой; отрицательные результаты
  тоже. Тестовые запросы владельца и частные пути в документацию не переносить.
- Изменения вывода, схемы и алгоритма flows требуют регрессионного теста. Склейка потоков:
  лист ищется по заголовку, дата определяется автоматически, месяц берётся целиком из более
  свежего выпуска.
- Улучшение оформляй по skill-creator: запись в CHANGELOG, затем `version`, `updated` (UTC)
  и `hash` через `php <skill-creator>/scripts/hash.php --write <skill-dir>`; тест docs сверяет их.
