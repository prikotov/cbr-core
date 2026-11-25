#!/usr/bin/env python3
"""cbr-orfr: выпуски «Обзора рисков финансовых рынков» и ряды из xlsx.

  releases [--year Y] [--with-xlsx]   выпуски из карты (если карты нет — намекнуть map.py)
  fetch PERIOD [--dir DIR]            скачать xlsx/pdf выпуска (PERIOD = '2026-10' или '2026-Октябрь')
  sheets FILE                         инвентаризация листов xlsx (заголовок, колонка даты, покрытие)
  flows [--from YYYY-MM] [--to YYYY-MM] [--out FILE.csv]
                                      склейка помесячных нетто-потоков акций по категориям
                                      из нескольких выпусков (приоритет у свежего)

Ловушки: номера листов плывут (искать по заголовку), колонка даты 0/1,
с 2025-10 потоки только квартальные, помесячные обрываются 2025-08.
"""
import argparse
import csv
import datetime
import os
import re
import sys
import warnings

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))))
import cbr_client as C  # noqa: E402

FLOW_TITLE = 'окупки'  # «Покупки/продажи акций по категориям…» (регистр плавает)


def releases(con, year, with_xlsx):
    q = 'SELECT period_key, pub_date, xlsx_url, xlsx_format, pdf_url FROM orfr_releases'
    cond, args = [], []
    if year:
        cond.append('year=?'); args.append(year)
    if with_xlsx:
        cond.append('xlsx_url IS NOT NULL')
    if cond:
        q += ' WHERE ' + ' AND '.join(cond)
    q += ' ORDER BY year DESC, period_key'
    rows = con.execute(q, args).fetchall()
    if not rows:
        print('карта пуста: сначала python3 skills/map/scripts/map.py')
    for r in rows:
        print(' | '.join(str(x or '-') for x in r))
    return rows


def fetch_release(con, period, directory):
    row = con.execute('SELECT period_key, xlsx_url, pdf_url FROM orfr_releases WHERE period_key=? OR period_key LIKE ?',
                      (period, '%' + period)).fetchone()
    if row is None:
        print('выпуск не найден в карте:', period)
        return
    os.makedirs(directory, exist_ok=True)
    for url in (row[1], row[2]):
        if not url:
            continue
        name = os.path.basename(url)
        path = os.path.join(directory, name)
        body, code = C.fetch_bytes(url)
        C.log(con, url, code, len(body), 'orfr fetch')
        if code == 200 and (body[:2] == b'PK' or body[:4] == b'%PDF'):
            open(path, 'wb').write(body)
            print('saved', path)
        else:
            print('failed', url, code)


def sheet_inventory(path):
    import openpyxl
    warnings.filterwarnings('ignore')
    wb = openpyxl.load_workbook(path, read_only=True, data_only=True)
    out = []
    for name in wb.sheetnames:
        rows = list(wb[name].iter_rows(values_only=True))
        title = ' '.join(str(c) for r in rows[:2] for c in r if c)[:110]
        dcol, dates = None, []
        for dc in (0, 1, 2):
            ds = [r[dc] for r in rows if len(r) > dc and isinstance(r[dc], datetime.datetime)]
            if len(ds) >= 3:
                dcol, dates = dc, ds
                break
        out.append((name, title, dcol,
                    min(dates).strftime('%Y-%m-%d') if dates else None,
                    max(dates).strftime('%Y-%m-%d') if dates else None, len(dates)))
    return out


def flows(con, d1, d2, out):
    """Склейка помесячных потоков: листы ищем по заголовку, колонку даты — авто."""
    import openpyxl
    warnings.filterwarnings('ignore')
    cands = con.execute("SELECT file_name, sheet FROM orfr_sheets WHERE title LIKE '%окупки%продажи акций по категориям%' AND n_dates > 0 ORDER BY file_name").fetchall()
    if not cands:
        print('нет просканированных листов потоков: map.py --scan-dir <каталог с xlsx>')
        return
    merged = {}
    for fname, sheet in cands:
        path = os.path.join(C.ROOT, 'data', 'downloads', fname)
        if not os.path.exists(path):
            continue
        wb = openpyxl.load_workbook(path, read_only=True, data_only=True)
        if sheet not in wb.sheetnames:
            continue
        rows = list(wb[sheet].iter_rows(values_only=True))
        hdr, dcol = None, None
        for dc in (0, 1, 2):
            for r in rows:
                if len(r) > dc and r[dc] == 'Дата':
                    hdr = [str(c) for c in r[dc + 1:] if c is not None]
                    dcol = dc
                    break
            if hdr:
                break
        if not hdr:
            continue
        for r in rows:
            d = r[dcol] if len(r) > dcol else None
            if isinstance(d, datetime.datetime):
                key = f'{d.year}-{d.month:02d}'
                vals = r[dcol + 1:dcol + 1 + len(hdr)]
                merged[key] = {hdr[i]: vals[i] for i in range(len(hdr)) if isinstance(vals[i], (int, float))}
    keys = sorted(k for k in merged if (not d1 or k >= d1) and (not d2 or k <= d2))
    cats = sorted({c for k in keys for c in merged[k]})
    if out:
        with open(out, 'w', newline='', encoding='utf-8') as f:
            w = csv.writer(f)
            w.writerow(['month'] + cats)
            for k in keys:
                w.writerow([k] + [merged[k].get(c, '') for c in cats])
        print(f'flows: {len(keys)} months -> {out}')
    else:
        for k in keys:
            print(k, {c: round(merged[k][c], 1) for c in cats if c in merged[k]})
    return keys


def main():
    ap = argparse.ArgumentParser(description=__doc__)
    ap.add_argument('--db', default=C.DB_DEFAULT)
    sub = ap.add_subparsers(dest='cmd', required=True)
    p = sub.add_parser('releases'); p.add_argument('--year', type=int); p.add_argument('--with-xlsx', action='store_true')
    p = sub.add_parser('fetch'); p.add_argument('period'); p.add_argument('--dir', default=os.path.join(C.ROOT, 'data', 'downloads'))
    p = sub.add_parser('sheets'); p.add_argument('file')
    p = sub.add_parser('flows'); p.add_argument('--from', dest='d1'); p.add_argument('--to', dest='d2'); p.add_argument('--out')
    args = ap.parse_args()
    con = C.connect(args.db)
    if args.cmd == 'releases':
        releases(con, args.year, args.with_xlsx)
    elif args.cmd == 'fetch':
        fetch_release(con, args.period, args.dir)
    elif args.cmd == 'sheets':
        for r in sheet_inventory(args.file):
            print(' | '.join(str(x) for x in r))
    elif args.cmd == 'flows':
        flows(con, args.d1, args.d2, args.out)
    con.commit()
    con.close()


if __name__ == '__main__':
    main()