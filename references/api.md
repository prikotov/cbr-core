# Справка: сайт и API Банка России

Факты ниже проверены живыми вызовами 2026-11-24–2026-11-29. Доступ открытый: ключи,
регистрация и оплата не нужны. Документированных лимитов и SLA нет: темп и robots соблюдаем
на своей стороне. Кодировки: XML_daily.asp — windows-1251, SOAP/REST — utf-8.

## Карта сайта и поиск

- `https://cbr.ru/sitemap.xml` — 404; в robots.txt директивы `Sitemap:` нет.
- `https://cbr.ru/sitemap` — 200, HTML «Карта сайта»: 24 блока, 437 пунктов списка и 23
  ссылки разделов; после дедупликации — 444 URL (2026-11-29). Мета `zoom:last-modified` =
  2019-12-06: карта устаревшая, выпусков ОРФР и части `/analytics/` в ней нет.
- Карта размечена блоками `.map_block`, заголовками `.map_block_title` и вложенными списками;
  заголовки содержат HTML-сущности и неразрывные пробелы — их нужно раскрывать.
- Индекс выпусков ОРФР: `https://cbr.ru/analytics/finstab/orfr/` — виджеты «versions»
  (PDF 2016–2026: 94; XLSX 2023–2026: 41), дропдауны по годам (`data-versions-items`).
  Свежие выпуски могут вести на страницу `/analytics/fin_stab/orfr/ORFR_YYYY-M/`; PDF там —
  кнопка «Скачать», а не первая PDF-ссылка в списке других выпусков.
- Поиск сайта: форма `GET /search/?Text=…&PageNum=…`; одна страница — 10 результатов.
  Autocomplete: `GET /Content/SearchSuggest/Suggest?prefix=…` → JSON-массив фраз.
- robots.txt `Disallow:` для `*`: `/search/`, `/Content/SaveToPdf/Page*`, три конкретных файла.
  Краулер эти пути не ходит. Поисковая обёртка делает только точечные запросы.
- Файлы: `/Collection/Collection/File/{id}/{name}`, `/Content/Document/File/{id}/{name}`,
  а также `/vfs/…`. ID и имена не угадывать, брать из индексов, карты или выдачи.
- Поиск отдаёт ссылки в нижнем регистре — сервер регистронезависим; в карте дедупликация по
  `LOWER(url)`.

## REST «Сервис получения данных»

Base: `https://cbr.ru/dataservice/`. Спека OpenAPI 3.0: `GET /dataservice/swagger`;
версионируемая копия — `assets/cbr-openapi.json`.

| Метод | Параметры | Что |
|---|---|---|
| GET /publications | — | дерево категорий: id, parent_id, category_name |
| GET /datasets | publicationId | показатели публикации |
| GET /measures | datasetId | разрезы показателя |
| GET /years | datasetId, measureId? | диапазон лет |
| GET /data | publicationId, datasetId, y1, y2, measureId? | данные таблицы |
| GET /dataEx | publicationId, y1, y2, i_ids?, m1_ids?, m2_ids? | расширенная версия |
| GET /categoryNew | categoryId, y1, y2, … | категории и показатели новым способом |
| GET /DatasetDescription | datasetId | методология показателя |

Категории: статистика процентных ставок (1), кредитования (2), денежно-кредитная (4),
внешнего сектора (6), мониторинг предприятий (24). Данных по участникам биржевых торгов
здесь нет — для них ОРФР.

Ответ `data` содержит `RawData`, `headerData`, `units`, `DTRange`, `SType`; `dataEx` —
`RawData` с полями `indicator_id`, `measure_1_id`, `measure_2_id`, `unit_id`, `value`,
`period`, `periodicity`, `date` и др. Для набора 25 (ставки по кредитам нефинансовым
организациям) `data` 2026-11-29 вернул пустой `RawData` при наличии метаданных, а
`dataEx?publicationId=14&y1=2025&y2=2026&i_ids=25` — 504 точки. Поэтому пустой `data` не
считать отсутствием данных: проверить `dataEx` и зафиксировать выбранный endpoint.

## SOAP и XML (раздел /development/ «Технические ресурсы»)

- SEC: `http://www.cbr.ru/secinfo/secinfo.asmx` — рынок ценных бумаг: структурный
  дефицит/профицит ликвидности, параметры и итоги аукционов ОБР, объём ОБР в обращении,
  ставки топ-10 банков по вкладам, итоги аукционов РЕПО, бумаги в обеспечении
  (BankPapers, IDRepoRUB, IDRepoUSD). XSD на странице.
- DWS: `http://www.cbr.ru/DailyInfoWebServ/DailyInfo.asmx` — GetCursOnDate(On_date),
  GetSeldCursOnDate и др. (курсы, драгметаллы).
- SXML: `XML_daily.asp?date_req=dd/mm/yyyy` (курсы на дату), `XML_val.asp?d=0`
  (справочник валют), `XML_dynamic.asp?date_req1&date_req2&VAL_NM_RQ` (динамика),
  `XML_News.asp` (лента новостей), `XML_ostat.asp`, `XML_bic.asp`, `XMLCoinsBase.asp`.
- Прочее: `/development/WSCO/` (кредитные организации), `/development/finorg/`
  (участники финрынка), `/development/warning-list/`, `/development/RSS/`.

Вызовы только read-only. Ловушки листов ОРФР — `references/orfr.md`; схема карты —
`references/map.md`.
