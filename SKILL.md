---
name: cbr-core
description: "Банк России (cbr.ru): SQLite-карта сайта как кэш, выпуски ОРФР и ряды из xlsx, обёртка над поиском сайта, REST-API статистики. Применяй, когда нужны документы, выпуски или данные ЦБ: сначала кэш, потом поиск/краулинг, потом разбор материала."
license: MIT
---

# CBR Core

Общий клиент `cbr_client.py` (stdlib: urllib + sqlite3; fetch/fetch_bytes, robots,
upsert-хелперы карты) и каталог саб-скиллов **внутри репо** в `skills/`.
Карта-кэш: `data/cbr_map.sqlite` (создаётся и обновляется саб-скиллом map).

## Доступные skills

### cbr-map — `skills/map/scripts/map.py`
Обновление карты: HTML-карта /sitemap (верхний уровень), индекс выпусков ОРФР
(виджеты PDF/XLSX), краулинг разделов (`--crawl`, robots-aware, 0.7 с/запрос),
инвентаризация листов xlsx (`--scan-dir`), импорт рядов и API-спеки.

### cbr-search — `skills/search/scripts/search.py`
Обёртка над поиском сайта (форма со страницы /sitemap): `--query` (один точечный
запрос, ссылки результатов → карта) и `--suggest` (autocomplete-фразы).
robots.txt закрывает /search/ для краулеров — массовый сбор через поиск запрещён.

### cbr-orfr — `skills/orfr/scripts/orfr.py`
Выпуски «Обзора рисков финансовых рынков»: `releases`, `fetch PERIOD`,
`sheets FILE`, `flows` (склейка помесячных нетто-потоков по категориям из
нескольких выпусков, приоритет у свежего; CSV).

### cbr-dataservice — `skills/dataservice/scripts/dataservice.py`
REST-API статистики ЦБ (JSON): publications → datasets → measures → data/dataEx.
Ставки, кредитование, денежная масса, внешний сектор, мониторинг предприятий.

## Общие параметры

```bash
python3 skills/<skill>/scripts/<script>.py … [--db PATH]   # карта по умолчанию data/cbr_map.sqlite
```

Отчёты и скачанные файлы — в `data/downloads/` и каталогах отчётов текущего
проекта; вывод скриптов — пути и числа строк, не простыни данных.

Подробности — в `skills/<skill>/SKILL.md`, справка по API и ловушки —
в `references/api.md`, шаблон отчёта по данным — в `templates/report.md`.

> **Важно:** кэш не истина. `last_seen` старее месяца — перепроверить индексом
> или поиском перед утверждением «не публикуется». Отрицательные результаты
> датировать и фиксировать. Номера листов xlsx плывут между выпусками, колонка
> даты переезжает (0/1), сетка дат дневных листов размечена до конца года.