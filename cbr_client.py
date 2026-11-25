"""Общий клиент и хелперы для саб-скиллов cbr-core.

Только stdlib (urllib, sqlite3, json, re). Сеть: GET с UA исследователя,
редиректы следуются; темп и robots соблюдают вызывающие скрипты.
"""
import datetime
import json
import os
import re
import sqlite3
import urllib.request
from html.parser import HTMLParser  # noqa: F401  (оставлено для совместимости парсеров)

ROOT = os.path.dirname(os.path.abspath(__file__))
DB_DEFAULT = os.path.join(ROOT, 'data', 'cbr_map.sqlite')
UA = 'Mozilla/5.0 (research; cbr-core)'
MATERIAL_RE = re.compile(r'/(Collection/Collection|Content/Document)/File/\d+/[^"<> ]+', re.I)

SCHEMA = """
CREATE TABLE IF NOT EXISTS meta(key TEXT PRIMARY KEY, value TEXT);
CREATE TABLE IF NOT EXISTS fetch_log(
  id INTEGER PRIMARY KEY, ts TEXT, url TEXT, status INTEGER, bytes INTEGER, note TEXT);
CREATE TABLE IF NOT EXISTS sitemap_pages(
  url TEXT PRIMARY KEY, title TEXT, depth INTEGER, parent_url TEXT, section TEXT,
  first_seen TEXT, last_seen TEXT, source TEXT DEFAULT 'sitemap', discovered_via TEXT);
CREATE TABLE IF NOT EXISTS orfr_releases(
  period_key TEXT PRIMARY KEY, year INTEGER, label TEXT, pub_date TEXT,
  pdf_url TEXT, pdf_page TEXT, xlsx_url TEXT, xlsx_pub TEXT, xlsx_format TEXT,
  first_seen TEXT, last_seen TEXT);
CREATE TABLE IF NOT EXISTS orfr_sheets(
  file_name TEXT, sheet TEXT, title TEXT, date_col INTEGER,
  range_start TEXT, range_end TEXT, n_dates INTEGER, quarterly INTEGER,
  scanned_at TEXT, PRIMARY KEY(file_name, sheet));
CREATE TABLE IF NOT EXISTS series(
  series_id INTEGER PRIMARY KEY, name TEXT, granularity TEXT, coverage TEXT, notes TEXT);
CREATE TABLE IF NOT EXISTS series_locations(
  series_id INTEGER, file_name TEXT, sheet TEXT, date_col TEXT, notes TEXT,
  PRIMARY KEY(series_id, file_name, sheet));
CREATE TABLE IF NOT EXISTS materials(
  url TEXT PRIMARY KEY, kind TEXT, title TEXT, found_on TEXT, first_seen TEXT, last_seen TEXT);
CREATE TABLE IF NOT EXISTS api_endpoints(
  id INTEGER PRIMARY KEY, service TEXT, method TEXT, path TEXT, description TEXT,
  params TEXT, doc_url TEXT);
CREATE TABLE IF NOT EXISTS search_suggest(id INTEGER PRIMARY KEY, prefix TEXT, phrase TEXT, ts TEXT);
CREATE TABLE IF NOT EXISTS search_queries(id INTEGER PRIMARY KEY, ts TEXT, query TEXT, n_results INTEGER);
"""


def now():
    return datetime.datetime.now().strftime('%Y-%m-%d %H:%M:%S')


def connect(db=None):
    path = db or DB_DEFAULT
    os.makedirs(os.path.dirname(path), exist_ok=True)
    con = sqlite3.connect(path)
    con.executescript(SCHEMA)
    con.execute('DELETE FROM api_endpoints WHERE id NOT IN (SELECT MIN(id) FROM api_endpoints GROUP BY service, method, path)')
    con.execute('CREATE UNIQUE INDEX IF NOT EXISTS ux_api_endpoint ON api_endpoints(service, method, path)')
    return con


def fetch(url, timeout=60):
    req = urllib.request.Request(url, headers={'User-Agent': UA})
    try:
        with urllib.request.urlopen(req, timeout=timeout) as r:
            return r.read().decode('utf-8', 'replace'), r.status
    except urllib.error.HTTPError as e:
        return e.read().decode('utf-8', 'replace'), e.code
    except Exception as e:
        return str(e), 0


def fetch_bytes(url, timeout=120):
    """Бинарная загрузка (xlsx/pdf): без декодирования."""
    req = urllib.request.Request(url, headers={'User-Agent': UA})
    try:
        with urllib.request.urlopen(req, timeout=timeout) as r:
            return r.read(), r.status
    except urllib.error.HTTPError as e:
        return e.read(), e.code
    except Exception as e:
        return str(e).encode(), 0


def log(con, url, status, nbytes, note=''):
    con.execute('INSERT INTO fetch_log(ts,url,status,bytes,note) VALUES(?,?,?,?,?)',
                (now(), url, status, nbytes, note))


def robots_disallows():
    body, code = fetch('https://cbr.ru/robots.txt')
    rules = []
    if code == 200:
        ua = None
        for line in body.splitlines():
            line = line.strip()
            if line.lower().startswith('user-agent:'):
                ua = line.split(':', 1)[1].strip()
            elif line.lower().startswith('disallow:') and ua == '*':
                p = line.split(':', 1)[1].strip()
                if p:
                    rules.append(p)
    return rules


def allowed(path, rules):
    return not any(path.startswith(r.rstrip('*')) for r in rules)


def norm_url(href):
    return href if href.startswith('http') else 'https://cbr.ru' + href


def page_links(body):
    main = re.search(r'<main id="content">(.*?)</main>', body, re.S)
    b = main.group(1) if main else body
    out = []
    for href, txt in re.findall(r'<a[^>]+href="([^"#]+)"[^>]*>(.*?)</a>', b, re.S):
        title = ' '.join(re.sub(r'<[^>]+>', '', txt).split())
        out.append((href, title))
    return out


def upsert_page(con, url, title, depth, parent, section, source, via):
    row = con.execute('SELECT url FROM sitemap_pages WHERE LOWER(url)=LOWER(?)', (url,)).fetchone()
    if row is None:
        con.execute('INSERT INTO sitemap_pages(url,title,depth,parent_url,section,first_seen,last_seen,source,discovered_via) VALUES(?,?,?,?,?,?,?,?,?)',
                    (url, title, depth, parent, section, now(), now(), source, via))
        return True
    con.execute("UPDATE sitemap_pages SET title=COALESCE(NULLIF(?,''),title), last_seen=?, source=CASE WHEN source='sitemap' THEN ? ELSE source END, discovered_via=COALESCE(discovered_via,?) WHERE url=?",
                (title, now(), source, via, row[0]))
    return False


def upsert_material(con, url, title, found_on):
    kind = 'xlsx' if url.lower().endswith('.xlsx') else 'pdf' if url.lower().endswith('.pdf') else 'file'
    row = con.execute('SELECT url FROM materials WHERE LOWER(url)=LOWER(?)', (url,)).fetchone()
    if row is None:
        con.execute('INSERT INTO materials VALUES(?,?,?,?,?,?)', (url, kind, title, found_on, now(), now()))
    else:
        con.execute('UPDATE materials SET last_seen=? WHERE url=?', (now(), row[0]))