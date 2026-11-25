---
name: cbr-search
description: "Обёртка над поиском сайта ЦБ: точечные запросы и autocomplete-подсказки; новые находки пишутся в SQLite-карту."
---

# cbr-search

Механика поиска сайта (разобрана 2026-11-24): форма на странице /sitemap
submits в `GET /search/?text=…`; autocomplete —
`GET /Content/SearchSuggest/Suggest?prefix=…` (возвращает JSON-массив фраз, не URL).

## Запуск

```bash
python3 skills/search/scripts/search.py --suggest "обзор рисков"
python3 skills/search/scripts/search.py --query "обзор рисков финансовых рынков"
```

`--query`: один запрос за запуск; ссылки результатов → `sitemap_pages`
(source='search', discovered_via=запрос) и `materials` (файлы). Запрос пишется
в `fetch_log` и `search_queries`.

## Границы

- robots.txt: `Disallow: /search/` — краулер туда не ходит; обёртка делает
  точечный запрос «как человек в форме», результаты не краулит рекурсивно.
- Массовый сбор через /search/ запрещён; для глубины — cbr-map --crawl.
- Подсказки (`--suggest`) — словарь формулировок запросов, не страницы.