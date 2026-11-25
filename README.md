# CBR Core

> Клиент и каталог skills для работы с сайтом и API Банка России (cbr.ru).

По структуре — как `google-analytics-core`: общий клиент в корне, саб-скиллы
**внутри репо** в `skills/<name>/{SKILL.md,scripts/}`, справка в `references/`,
шаблоны в `templates/`. По назначению — как `moex-core`: read-only доступ
к рыночным данным, только Python stdlib (sqlite3, urllib); `openpyxl` нужен
лишь для сканирования xlsx ОРФР.

## Skills

| Skill | Содержание |
|-------|------------|
| [skills/map](skills/map/SKILL.md) | SQLite-карта сайта: sitemap, индекс ОРФР, краулинг разделов, материалы, листы xlsx, API |
| [skills/search](skills/search/SKILL.md) | Обёртка над поиском сайта и autocomplete; находки → карта |
| [skills/orfr](skills/orfr/SKILL.md) | Выпуски ОРФР: список, скачивание, листы, склейка помесячных нетто-потоков |
| [skills/dataservice](skills/dataservice/SKILL.md) | REST-API статистики ЦБ (JSON, OpenAPI 3.0) |

## Установка

Skills совместимы с разными AI-агентами: репо клонируется целиком в каталог
skills агента (корневой `SKILL.md` — umbrella, саб-скиллы читаются по путям).

```bash
git clone https://github.com/prikotov/cbr-core.git .agents/skills/cbr-core
# или симлинк на существующий клон:
ln -s /home/dp/MyProjects/cbr-core .agents/skills/cbr-core
```

Требования: Python 3.10+; `openpyxl` — только для `map.py --scan-dir`,
`orfr.py sheets|flows`.

## Быстрый старт

```bash
python3 skills/map/scripts/map.py                     # построить/обновить карту data/cbr_map.sqlite
python3 skills/search/scripts/search.py --query "обзор рисков финансовых рынков"
python3 skills/orfr/scripts/orfr.py releases --with-xlsx
python3 skills/orfr/scripts/orfr.py fetch 2026-10
python3 skills/orfr/scripts/orfr.py flows --from 2022-04 --to 2025-08 --out flows.csv
python3 skills/dataservice/scripts/dataservice.py publications
```

## Правила

- Только чтение: GET/POST-запросы данных, никаких заявок и операций.
- robots.txt соблюдается краулером; `/search/` — только точечные запросы
  обёртки (один за запуск), без рекурсивного краулинга результатов.
- Темп краулинга 0.7 с/запрос, лимит `--max-pages` (по умолчанию 80).
- Секреты не хранить: токенов/ключей у ЦБ-сервисов нет, конфиг не нужен.
- Кэш (`data/cbr_map.sqlite`) и загрузки (`data/downloads/`) — в `.gitignore`;
  карта пересобирается скриптом, seed рядов и спека API — в репо.

## Данные и отчёты

Карта-кэш: `data/cbr_map.sqlite`. Скачанные выпуски: `data/downloads/`.
Отчёты исследовательских проектов живут в их каталогах (например
`ai-trading-sources/reports/`), не здесь.