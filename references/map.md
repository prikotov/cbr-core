# Карта сайта ЦБ и чтение кэша

Карта `data/cbr_map.sqlite` — общий снимок сайта, поставляемый в репозитории, и обновляемый
кэш, а не полный снимок сайта. Обновление —
`php scripts/map.php`; чтение — `php scripts/query.php --sql "SELECT …"`. Пути в командах
ниже — от каталога навыка; агент в SKILL.md использует форму `<skill-dir>/scripts/…`.

## Источники и идемпотентность

| Источник | Таблица | Что сохраняется |
|---|---|---|
| `/sitemap` | `sitemap_pages` | URL, заголовок, глубина, родитель, раздел, `first_seen`, `last_seen` |
| `/analytics/finstab/orfr/` | `orfr_releases` | Период, год, подпись, дата публикации, PDF/XLSX, страница выпуска |
| `assets/seed-series.json` | `series`, `series_locations`, `orfr_sheets` | Заготовки рядов и инвентаризация листов |
| `assets/cbr-openapi.json` | `api_endpoints` | Путь, метод, описание, параметры |
| `--crawl` | `sitemap_pages`, `materials`, `fetch_log` | Страницы разделов и файлы |
| `search.php` | `sitemap_pages`, `materials`, `search_queries` | Находки точечного поиска |
| `orfr.php sheets --save`, `--scan-dir` | `orfr_sheets` | Заголовок, колонка даты, диапазон, число дат |

Апсерты сравнивают URL через `LOWER(url)`: поиск ЦБ отдаёт ссылки в нижнем регистре.
`first_seen` не перезаписывается, `last_seen` обновляется. Поля `source` и `discovered_via`
показывают происхождение записи. Индексы `LOWER(url)` нужны для апсертов без полного скана.

Sitemap обрабатывается как полный снимок своих разделов: записи с `source='sitemap'`,
исчезнувшие из нового ответа, удаляются. Записи, найденные поиском или краулингом, не
удаляются. Для страниц выпусков PDF запоминается: повторный `map.php` не скачивает их заново.

## Схема для запросов

- `sitemap_pages(url,title,depth,parent_url,section,first_seen,last_seen,source,discovered_via)`.
- `materials(url,kind,title,found_on,first_seen,last_seen)`: `kind` — pdf/xlsx/xls/…, `file` —
  файл без известного расширения.
- `orfr_releases(period_key,year,label,pub_date,pdf_url,pdf_page,xlsx_url,xlsx_pub,xlsx_format,first_seen,last_seen)`.
  `xlsx_format`: `old` — `charts_ORFR_…`, `new` — `ORFR_…`.
- `orfr_sheets(file_name,sheet,title,date_col,range_start,range_end,n_dates,quarterly,scanned_at)`.
- `series(series_id,name,granularity,coverage,notes)` и `series_locations(series_id,file_name,sheet,date_col,notes)`.
- `api_endpoints(id,service,method,path,description,params,doc_url)`.
- `fetch_log(id,ts,url,status,bytes,note)`, `search_queries(id,ts,query,n_results)`,
  `search_suggest(id,prefix,phrase,ts)`, `meta(key,value)`.

## Типовые запросы

```sql
SELECT url, title, kind FROM materials WHERE title LIKE '%ликвидн%';
SELECT period_key, xlsx_url FROM orfr_releases WHERE year=2024 AND xlsx_url IS NOT NULL;
SELECT file_name, sheet, range_start, range_end FROM orfr_sheets WHERE title LIKE '%доля физических лиц%';
SELECT url, title, source FROM sitemap_pages WHERE last_seen=(SELECT value FROM meta WHERE key='last_update');
SELECT series_id, name, granularity, coverage FROM series;
```

Для отчёта сохраняй не только цифру, но и URL выпуска, имя файла, лист, период, дату обновления
карты и способ проверки. Кэш старше месяца не используй для отрицательного вывода без новой
проверки источника.
