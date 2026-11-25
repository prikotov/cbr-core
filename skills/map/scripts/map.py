#!/usr/bin/env python3
"""cbr-map: обновление SQLite-карты сайта ЦБ.

Источники: HTML-карта /sitemap (верхний уровень), индекс выпусков ОРФР
(/analytics/finstab/orfr/, виджеты PDF/XLSX), краулинг разделов-сидов,
инвентаризация листов скачанных xlsx, импорт рядов и API-спеки.

Запуск из любого каталога:
  python3 <repo>/skills/map/scripts/map.py [--crawl --max-pages N] [--scan-dir DIR] [--db PATH]
"""
import argparse
import datetime
import html as H
import json
import os
import re
import sys
import time
import warnings
from collections import deque

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))))
import cbr_client as C  # noqa: E402

ROOT = C.ROOT
CRAWL_SEEDS = ['/development/', '/analytics/finstab/', '/statistics/data-service/']


def update_sitemap(con):
    body, code = C.fetch('https://cbr.ru/sitemap')
    C.log(con, 'https://cbr.ru/sitemap', code, len(body))
    if code != 200:
        print('sitemap fetch failed:', code)
        return 0
    main = re.search(r'<main id="content">(.*?)</main>', body, re.S)
    rows = parse_sitemap(main.group(1) if main else body)
    n_new = 0
    for depth, href, title, parent, section in rows:
        url = C.norm_url(href)
        parent = C.norm_url(parent) if parent else None
        if C.upsert_page(con, url, title, depth, parent, section, 'sitemap', None):
            n_new += 1
    print(f'sitemap: {len(rows)} links, {n_new} new')
    return len(rows)


def parse_sitemap(body):
    """Вложенные ul/li: li закрывается до вложенного ul — уровень ведём по глубине ul."""
    rows, stack, depth, pending = [], [], 0, None
    for m in re.finditer(r'<ul[^>]*>|</ul>|<li[^>]*>|</li>|<a[^>]+href="([^"]+)"[^>]*>(.*?)</a>', body, re.S):
        tok = m.group(0)
        if tok.startswith('<ul'):
            depth += 1
        elif tok == '</ul>':
            depth -= 1
            while stack and stack[-1][0] >= depth:
                stack.pop()
        elif tok.startswith('<li'):
            pending = {'depth': depth - 1}
        elif tok == '</li>':
            pending = None
        else:
            href = m.group(1)
            txt = ' '.join(re.sub(r'<[^>]+>', '', m.group(2)).split())
            if pending is not None and pending.get('url') is None and href and not href.startswith(('#', 'javascript')):
                pending['url'], pending['title'] = href, txt
                d = pending['depth']
                parent = stack[-1][1]['url'] if stack else None
                section = stack[0][1]['title'] if stack else txt
                rows.append((d, href, txt, parent, section))
                stack.append((d, pending))
    return rows


def parse_orfr_index(body):
    widgets = body.split('<div class="versions"')[1:]
    out = []
    for wi, w in enumerate(widgets[:2]):
        for ym in re.finditer(r'data-versions-items="(\d{4}) г\."(.*?)(?=data-versions-items="|\Z)', w, re.S):
            year = int(ym.group(1))
            for am in re.finditer(r'<a class="versions_item" href="([^"]+)"(.*?)>(.*?)</a>', ym.group(2), re.S):
                href, attrs, label = am.groups()
                pub = re.search(r'Опубликовано ([^"]+)', attrs)
                out.append({'widget': wi, 'year': year, 'label': ' '.join(H.unescape(label).split()),
                            'href': href, 'pub': pub.group(1) if pub else None})
    return out


def update_orfr(con):
    body, code = C.fetch('https://cbr.ru/analytics/finstab/orfr/')
    C.log(con, 'https://cbr.ru/analytics/finstab/orfr/', code, len(body))
    if code != 200:
        print('orfr index fetch failed:', code)
        return 0
    entries = parse_orfr_index(body)
    pdfs = [e for e in entries if e['widget'] == 0]
    xlss = {}
    for e in entries:
        if e['widget'] == 1:
            xlss[(e['year'], e['label'])] = e
            stripped = e['label'].replace(' ' + str(e['year']), '')
            if stripped != e['label']:
                xlss.setdefault((e['year'], stripped), e)
    con.execute('DELETE FROM orfr_releases WHERE period_key LIKE ?', ('%\xa0%',))
    con.execute("DELETE FROM orfr_releases WHERE period_key LIKE '%&#%'")
    n = 0
    for e in pdfs:
        label = e['label']
        x = xlss.get((e['year'], label)) or xlss.get((e['year'], label.replace(' ' + str(e['year']), '')))
        pdf = pdf_page = None
        if e['href'].startswith('/Collection'):
            pdf = C.norm_url(e['href'])
        else:
            pdf_page = C.norm_url(e['href'])
            pb, pc = C.fetch(pdf_page)
            C.log(con, pdf_page, pc, len(pb), 'release page')
            m = re.search(r'href="(/Collection/Collection/File/\d+/[^"]+\.pdf)"', pb)
            pdf = C.norm_url(m.group(1)) if m else None
        xurl = C.norm_url(x['href']) if x else None
        fmt = ('new' if os.path.basename(xurl).startswith('ORFR_') else 'old') if xurl else None
        key = f"{e['year']}-{label}"
        cur = con.execute('SELECT first_seen FROM orfr_releases WHERE period_key=?', (key,)).fetchone()
        vals = (e['year'], label, e['pub'], pdf, pdf_page, xurl, x['pub'] if x else None, fmt)
        if cur is None:
            con.execute('INSERT INTO orfr_releases VALUES(?,?,?,?,?,?,?,?,?,?,?)', (key,) + vals + (C.now(), C.now()))
            n += 1
        else:
            con.execute('UPDATE orfr_releases SET year=?,label=?,pub_date=?,pdf_url=?,pdf_page=?,xlsx_url=?,xlsx_pub=?,xlsx_format=?,last_seen=? WHERE period_key=?',
                        vals + (C.now(), key))
    print(f'orfr: {len(pdfs)} releases, {n} new')
    return len(pdfs)


def import_seed(con, path):
    if not os.path.exists(path):
        return
    d = json.load(open(path, encoding='utf-8'))
    for fname, inv in d.get('sheets_inventory', {}).items():
        for s in inv.get('sheets', []):
            con.execute('INSERT OR REPLACE INTO orfr_sheets VALUES(?,?,?,?,?,?,?,?,?)',
                        (fname, s['sheet'], s['title'], s['date_col'],
                         (s['range'] or [None, None])[0], (s['range'] or [None, None])[1],
                         s['n_dates'], int(s['quarterly']), C.now()))
    for i, s in enumerate(d.get('series', []), 1):
        con.execute('INSERT OR REPLACE INTO series VALUES(?,?,?,?,?)',
                    (i, s['series'], s['granularity'], s['coverage'], str(s.get('date_col', ''))))
        for loc in s['where']:
            con.execute('INSERT OR REPLACE INTO series_locations VALUES(?,?,?,?,?)',
                        (i, loc[0], loc[1], str(s.get('date_col', '')), ''))
    print('imported seed sheets/series from', os.path.basename(path))


def import_api(con):
    spec_path = os.path.join(ROOT, 'data', 'cbr-openapi.json')
    if os.path.exists(spec_path):
        d = json.load(open(spec_path, encoding='utf-8'))
        for p, ops in d.get('paths', {}).items():
            for meth, op in ops.items():
                params = json.dumps([{'name': q['name'], 'required': q.get('required', False)} for q in op.get('parameters', [])], ensure_ascii=False)
                con.execute('INSERT OR REPLACE INTO api_endpoints(service,method,path,description,params,doc_url) VALUES(?,?,?,?,?,?)',
                            ('dataservice REST', meth.upper(), p, op.get('description', ''), params, 'https://cbr.ru/dataservice/swagger'))
    static = [
        ('SEC SOAP', 'POST', 'http://www.cbr.ru/secinfo/secinfo.asmx', 'Рынок ценных бумаг: ликвидность, аукционы ОБР/РЕПО, обеспечение (BankPapers, IDRepoRUB…)', 'https://cbr.ru/development/SEC/'),
        ('DWS SOAP', 'POST', 'http://www.cbr.ru/DailyInfoWebServ/DailyInfo.asmx', 'Ежедневные данные: GetCursOnDate, курсы, драгметаллы и др.', 'https://cbr.ru/development/DWS/'),
        ('SXML', 'GET', 'https://cbr.ru/scripts/XML_daily.asp', 'Курсы валют на дату (date_req=dd/mm/yyyy)', 'https://cbr.ru/development/SXML/'),
        ('SXML', 'GET', 'https://cbr.ru/scripts/XML_dynamic.asp', 'Динамика курса за период (date_req1, date_req2, VAL_NM_RQ)', 'https://cbr.ru/development/SXML/'),
        ('SXML', 'GET', 'https://cbr.ru/scripts/XML_News.asp', 'XML-лента новостей Банка России', 'https://cbr.ru/development/SXML/'),
    ]
    for svc, meth, path, desc, doc in static:
        con.execute('INSERT OR REPLACE INTO api_endpoints(service,method,path,description,params,doc_url) VALUES(?,?,?,?,?,?)',
                    (svc, meth, path, desc, '[]', doc))
    print('api_endpoints:', con.execute('SELECT COUNT(*) FROM api_endpoints').fetchone()[0])


def scan_dir(con, directory):
    import openpyxl
    warnings.filterwarnings('ignore')
    n = 0
    for f in sorted(os.listdir(directory)):
        if not f.endswith('.xlsx'):
            continue
        try:
            wb = openpyxl.load_workbook(os.path.join(directory, f), read_only=True, data_only=True)
        except Exception:
            continue
        for name in wb.sheetnames:
            rows = list(wb[name].iter_rows(values_only=True))
            title = ' '.join(str(c) for r in rows[:2] for c in r if c)[:110]
            dcol, dates = None, []
            for dc in (0, 1, 2):
                ds = [r[dc] for r in rows if len(r) > dc and isinstance(r[dc], datetime.datetime)]
                if len(ds) >= 3:
                    dcol, dates = dc, ds
                    break
            q = any(len(r) > 1 and r[1] and 'квартал' in str(r[1]) for r in rows[3:12])
            con.execute('INSERT OR REPLACE INTO orfr_sheets VALUES(?,?,?,?,?,?,?,?,?)',
                        (f, name, title, dcol,
                         min(dates).strftime('%Y-%m-%d') if dates else None,
                         max(dates).strftime('%Y-%m-%d') if dates else None,
                         len(dates), int(q), C.now()))
            n += 1
    print(f'scanned {n} sheets from {directory}')


def crawl(con, max_pages, seeds=None):
    rules = C.robots_disallows()
    seeds = seeds or CRAWL_SEEDS
    q = deque((C.norm_url(s), 0, C.norm_url(s)) for s in seeds)
    seen = set()
    n = 0
    while q and n < max_pages:
        url, depth, section = q.popleft()
        key = url.lower()
        if key in seen:
            continue
        seen.add(key)
        path = url.replace('https://cbr.ru', '')
        if not C.allowed(path, rules):
            continue
        body, code = C.fetch(url)
        C.log(con, url, code, len(body), 'crawl')
        n += 1
        time.sleep(0.7)
        if code != 200:
            continue
        tm = re.search(r'<title>(.*?)</title>', body, re.S)
        title = ' '.join(tm.group(1).split()) if tm else ''
        C.upsert_page(con, url, title, depth, None, section, 'crawl', None)
        for href, ltitle in C.page_links(body):
            if href.startswith('/'):
                nu = C.norm_url(href)
                np = nu.replace('https://cbr.ru', '')
                if C.MATERIAL_RE.search(href):
                    C.upsert_material(con, nu, ltitle, url)
                elif any(np.startswith(s) for s in seeds) and C.allowed(np, rules):
                    q.append((nu, depth + 1, section))
    print(f'crawl: {n} pages fetched, queue left {len(q)}')
    return n


def main():
    ap = argparse.ArgumentParser(description=__doc__)
    ap.add_argument('--db', default=C.DB_DEFAULT)
    ap.add_argument('--crawl', action='store_true')
    ap.add_argument('--max-pages', type=int, default=80)
    ap.add_argument('--seeds', help='разделы-сиды краулинга через запятую (вместо стандартных)')
    ap.add_argument('--scan-dir')
    ap.add_argument('--seed', default=os.path.join(ROOT, 'data', 'seed-series.json'))
    args = ap.parse_args()
    con = C.connect(args.db)
    update_sitemap(con)
    update_orfr(con)
    import_seed(con, args.seed)
    import_api(con)
    if args.crawl:
        seeds = [s.strip() for s in args.seeds.split(',')] if args.seeds else None
        crawl(con, args.max_pages, seeds)
    if args.scan_dir:
        scan_dir(con, args.scan_dir)
    con.execute('INSERT OR REPLACE INTO meta VALUES(?,?)', ('last_update', C.now()))
    con.commit()
    for t in ('sitemap_pages', 'orfr_releases', 'orfr_sheets', 'series', 'materials', 'api_endpoints'):
        print(t, con.execute(f'SELECT COUNT(*) FROM {t}').fetchone()[0])
    con.close()


if __name__ == '__main__':
    main()