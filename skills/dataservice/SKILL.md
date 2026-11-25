---
name: cbr-dataservice
description: "REST-API статистики Банка России (JSON): категории, показатели, разрезы, ряды данных; OpenAPI-спека."
---

# cbr-dataservice

«Сервис получения данных» ЦБ: `https://cbr.ru/dataservice/`, JSON, OpenAPI 3.0
(`GET /dataservice/swagger`; копия спеки — `data/cbr-openapi.json`).
Категории: процентные ставки, кредитование, денежно-кредитная статистика,
внешний сектор, мониторинг предприятий. Данных по участникам торгов здесь нет —
для них cbr-orfr.

## Запуск

```bash
python3 skills/dataservice/scripts/dataservice.py publications
python3 skills/dataservice/scripts/dataservice.py datasets --pub 14
python3 skills/dataservice/scripts/dataservice.py measures --dataset ID
python3 skills/dataservice/scripts/dataservice.py data --pub 14 --dataset ID --y1 2022 --y2 2026 --out rates.json
python3 skills/dataservice/scripts/dataservice.py dataex --pub ID --y1 2022 --y2 2026 --i-ids …
```

Цепочка: publications (дерево категорий, parent_id) → datasets (publicationId)
→ measures (datasetId) → data (publicationId+datasetId+y1+y2, опц. measureId).
Годы — целые; диапазон доступных лет: `years --dataset ID`.

## Прочие API ЦБ (см. references/api.md)

SOAP `secinfo.asmx` (рынок ценных бумаг), `DailyInfo.asmx` (ежедневные курсы),
XML-скрипты `XML_daily.asp`, `XML_dynamic.asp`, `XML_News.asp` (лента новостей).
Вызовы только read-only.