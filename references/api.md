# Справка: сайт и API Банка России (проверено 2026-11-24)

## Доступ: открытый

Все сервисы ниже — без ключей, регистрации и оплаты (проверено живыми вызовами
2026-11-25: REST publications, SOAP POST GetCursOnDate, XML_daily.asp, поиск и
suggest). Документированных лимитов/SLA нет: темп и robots — на нашей стороне.
Кодировки: XML_daily.asp — windows-1251, SOAP/REST — utf-8.

## Карта сайта и поиск

- `https://cbr.ru/sitemap.xml` — 404; в robots.txt директивы `Sitemap:` нет.
- `https://cbr.ru/sitemap` — 200, HTML «Карта сайта»: вложенные ul/li, 437 ссылок
  (423 уникальных), 314 пунктов верхнего уровня. Мета `zoom:last-modified` = 2019-12-06:
  карта устаревшая, выпусков ОРФР и части /analytics/ в ней нет.
- Индекс выпусков ОРФР: `https://cbr.ru/analytics/finstab/orfr/` — два виджета
  «versions» (PDF 2016–2026: 94; XLSX 2023–2026: 41), дропдауны по годам
  (`data-versions-items`), дата публикации в `data-tooltip-content="Опубликовано …"`.
  Свежие PDF-выпуски ведут на страницу `/analytics/fin_stab/orfr/ORFR_YYYY-M/`.
- Поиск сайта: форма `GET /search/?text=…`; autocomplete
  `GET /Content/SearchSuggest/Suggest?prefix=…` → JSON-массив фраз.
- robots.txt `Disallow:` для `*`: `/search/`, `/Content/SaveToPdf/Page*`,
  три конкретных файла. Краулер эти пути не ходит.
- Файлы: `https://cbr.ru/Collection/Collection/File/{id}/{name}` и
  `/Content/Document/File/{id}/{name}`; id не угадывать, брать из индексов/карты.
- Поиск отдаёт ссылки в нижнем регистре — сервер регистронезависим; в карте
  дедупликация по LOWER(url).

## REST «Сервис получения данных»

Base: `https://cbr.ru/dataservice/`. Спека OpenAPI 3.0: `GET /dataservice/swagger`
(отдаёт JSON прямо, копия в `data/cbr-openapi.json`).

| Метод | Параметры | Что |
|---|---|---|
| GET /publications | — | дерево категорий (35): id, parent_id, category_name |
| GET /datasets | publicationId | показатели публикации |
| GET /measures | datasetId | разрезы показателя |
| GET /years | datasetId, measureId? | диапазон лет |
| GET /data | publicationId, datasetId, y1, y2, measureId? | данные таблицы |
| GET /dataEx | publicationId, y1, y2, i_ids?, m1_ids?, m2_ids? | расширенная версия |
| GET /categoryNew | categoryId, y1, y2, … | категории+показатели новым способом |
| GET /DatasetDescription | datasetId | методология показателя |

Категории (publications): статистика процентных ставок (1), кредитования (2),
денежно-кредитная (4), внешнего сектора (6), мониторинг предприятий (24).
Данных по участникам биржевых торгов здесь нет — для них ОРФР (skills/orfr).

## SOAP и XML (раздел /development/ «Технические ресурсы»)

- SEC: `http://www.cbr.ru/secinfo/secinfo.asmx` — рынок ценных бумаг:
  структурный дефицит/профицит ликвидности, параметры/итоги аукционов ОБР,
  объём ОБР в обращении, ставки топ-10 банков по вкладам, итоги аукционов РЕПО,
  бумаги в обеспечении (BankPapers, IDRepoRUB, IDRepoUSD). XSD на странице.
- DWS: `http://www.cbr.ru/DailyInfoWebServ/DailyInfo.asmx` — GetCursOnDate(On_date),
  GetSeldCursOnDate и др. (курсы, драгметаллы).
- SXML: `XML_daily.asp?date_req=dd/mm/yyyy` (курсы на дату), `XML_val.asp?d=0`
  (справочник валют), `XML_dynamic.asp?date_req1&date_req2&VAL_NM_RQ` (динамика),
  `XML_News.asp` (лента новостей), `XML_ostat.asp`, `XML_bic.asp`, `XMLCoinsBase.asp`.
- Прочее: `/development/WSCO/` (кредитные организации), `/development/finorg/`
  (участники финрынка), `/development/warning-list/`, `/development/RSS/`.

## Ловушки xlsx ОРФР

1. Номера листов плывут между выпусками — искать по заголовку.
2. Колонка даты переезжает: рис. 15/14 (2023-12/2024-01) — col 1;
   рис. 27/33/30 (2025-6/7/8) — col 0.
3. Сетка дат дневных листов нового формата — до конца года, хвост пустой.
4. Помесячные потоки обрываются 2025-08; с 2025-10 — кварталы + последний месяц.
5. XLSX только с 2023; раньше PDF, графики растровые.
6. Имена не угадывать: `charts_ORFR_YYYY-MM.xlsx` (старый формат) vs
   `ORFR_YYYY-MM.xlsx` (с 2025-10); часть выпусков без xlsx (2023-01…03, 2025-9).
7. Состав категорий меняется: «Дочерние иностранные организации» до 2023;
   регистр «Прочие Банки»/«Прочие банки».
8. Разрыв методики 2023→2024: доля без РПС (+2–3 п.п.).
9. Объединённые выпуски («Декабрь 2025 – январь 2026») и неразрывные пробелы
   в подписях — нормализовать при склейке.