---
name: cbr-map
description: "Обновление SQLite-карты сайта ЦБ: sitemap, индекс ОРФР, краулинг разделов, листы xlsx, материалы и API-эндпоинты."
---

# cbr-map

Карта `data/cbr_map.sqlite` — кэш для поиска материалов ЦБ. Таблицы:
`sitemap_pages` (страницы с иерархией и source: sitemap/crawl/search),
`orfr_releases` (94 выпуска, 41 xlsx), `orfr_sheets` (листы скачанных xlsx),
`series`/`series_locations` (ряды и где лежат), `materials` (файлы PDF/xlsx),
`api_endpoints`, `fetch_log`, `meta`.

## Запуск

```bash
python3 skills/map/scripts/map.py                          # sitemap + индекс ОРФР + seed + API
python3 skills/map/scripts/map.py --crawl --max-pages 100  # углубить разделы-сиды
python3 skills/map/scripts/map.py --scan-dir data/downloads
```

Сиды краулинга: `/development/`, `/analytics/finstab/`, `/statistics/data-service/`.
Темп 0.7 с/запрос; robots-aware (`/search/`, `/Content/SaveToPdf/Page*` не ходим).
Апсерты идемпотентны: `first_seen` сохраняется, `last_seen` обновляется.

## Запросы

```sql
SELECT url, title, kind FROM materials WHERE title LIKE '%ликвидн%';
SELECT period_key, xlsx_url FROM orfr_releases WHERE year=2024 AND xlsx_url IS NOT NULL;
SELECT file_name, sheet, range_start, range_end FROM orfr_sheets WHERE title LIKE '%доля физических лиц%';
SELECT url, title, source FROM sitemap_pages WHERE last_seen=(SELECT value FROM meta WHERE key='last_update');
```

## Границы

- HTML-карта /sitemap устаревшая (мета 2019) и только верхний уровень: глубину
  дают индексы разделов, краулинг и поиск (саб-скилл cbr-search).
- Лимит `--max-pages` не снимать без явного решения владельца.
- Seed рядов: `data/seed-series.json`; спека API: `data/cbr-openapi.json`.