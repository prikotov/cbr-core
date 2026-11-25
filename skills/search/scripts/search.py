#!/usr/bin/env python3
"""cbr-search: обёртка над поиском сайта ЦБ (форма со страницы /sitemap).

  --suggest PREFIX   autocomplete-фразы: GET /Content/SearchSuggest/Suggest?prefix=…
  --query TEXT       один точечный запрос: GET /search/?text=…; ссылки результатов
                     пишутся в карту (sitemap_pages / materials, source='search').

robots.txt закрывает /search/ для краулеров: только точечные запросы (один за
запуск), результаты не краулим рекурсивно; каждый запрос — в fetch_log.
"""
import argparse
import os
import sys
import urllib.parse

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))))
import cbr_client as C  # noqa: E402


def suggest(con, prefix):
    url = 'https://cbr.ru/Content/SearchSuggest/Suggest?prefix=' + urllib.parse.quote(prefix)
    body, code = C.fetch(url)
    C.log(con, url, code, len(body), 'suggest')
    if code != 200:
        print('suggest failed', code)
        return []
    import json
    try:
        phrases = json.loads(body)
    except Exception:
        phrases = []
    for p in phrases:
        con.execute('INSERT INTO search_suggest(prefix,phrase,ts) VALUES(?,?,?)', (prefix, p, C.now()))
    print(f'suggest "{prefix}": {len(phrases)} phrases')
    for p in phrases:
        print(' -', p)
    return phrases


def site_search(con, query):
    url = 'https://cbr.ru/search/?text=' + urllib.parse.quote(query)
    body, code = C.fetch(url)
    C.log(con, url, code, len(body), 'site search (точечный запрос, не краулинг)')
    if code != 200:
        print('search failed', code)
        return 0
    n = 0
    for href, title in C.page_links(body):
        if not href.startswith('/'):
            continue
        nu = C.norm_url(href)
        if C.MATERIAL_RE.search(href):
            C.upsert_material(con, nu, title, url)
        elif C.upsert_page(con, nu, title, None, None, 'search', 'search', query):
            n += 1
    con.execute('INSERT INTO search_queries(ts,query,n_results) VALUES(?,?,?)', (C.now(), query, n))
    print(f'search "{query}": {n} new pages/materials')
    return n


def main():
    ap = argparse.ArgumentParser(description=__doc__)
    ap.add_argument('--db', default=C.DB_DEFAULT)
    ap.add_argument('--suggest')
    ap.add_argument('--query')
    args = ap.parse_args()
    con = C.connect(args.db)
    if args.suggest:
        suggest(con, args.suggest)
    if args.query:
        site_search(con, args.query)
    con.commit()
    con.close()


if __name__ == '__main__':
    main()