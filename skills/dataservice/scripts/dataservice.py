#!/usr/bin/env python3
"""cbr-dataservice: REST-API статистики Банка России (JSON).

  publications                     дерево категорий (35)
  datasets --pub ID                показатели публикации
  measures --dataset ID            разрезы показателя
  years --dataset ID               доступный диапазон лет
  data --pub ID --dataset ID --y1 Y --y2 Y [--measure ID]   ряд данных
  dataex --pub ID --y1 Y --y2 Y [--i-ids …] [--m1-ids …]    расширенная версия

Спека OpenAPI 3.0: GET https://cbr.ru/dataservice/swagger (копия data/cbr-openapi.json).
Только чтение. Результат: JSON в stdout или --out FILE.
"""
import argparse
import json
import os
import sys
import urllib.parse

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))))
import cbr_client as C  # noqa: E402

BASE = 'https://cbr.ru/dataservice/'


def call(path, params):
    url = BASE + path + ('?' + urllib.parse.urlencode(params) if params else '')
    body, code = C.fetch(url)
    if code != 200:
        print('HTTP', code, url)
        return None
    try:
        return json.loads(body)
    except Exception:
        print('not JSON:', body[:200])
        return None


def main():
    ap = argparse.ArgumentParser(description=__doc__)
    ap.add_argument('cmd', choices=['publications', 'datasets', 'measures', 'years', 'data', 'dataex'])
    ap.add_argument('--pub', type=int)
    ap.add_argument('--dataset', type=int)
    ap.add_argument('--measure', type=int)
    ap.add_argument('--y1', type=int)
    ap.add_argument('--y2', type=int)
    ap.add_argument('--i-ids')
    ap.add_argument('--m1-ids')
    ap.add_argument('--m2-ids')
    ap.add_argument('--out')
    args = ap.parse_args()
    if args.cmd == 'publications':
        d = call('publications', {})
    elif args.cmd == 'datasets':
        d = call('datasets', {'publicationId': args.pub})
    elif args.cmd == 'measures':
        d = call('measures', {'datasetId': args.dataset})
    elif args.cmd == 'years':
        d = call('years', {'datasetId': args.dataset})
    elif args.cmd == 'data':
        d = call('data', {'publicationId': args.pub, 'datasetId': args.dataset,
                          'y1': args.y1, 'y2': args.y2,
                          **({'measureId': args.measure} if args.measure else {})})
    else:
        p = {'publicationId': args.pub, 'y1': args.y1, 'y2': args.y2}
        for k, v in (('i_ids', args.i_ids), ('m1_ids', args.m1_ids), ('m2_ids', args.m2_ids)):
            if v:
                p[k] = v
        d = call('dataEx', p)
    if d is None:
        return
    text = json.dumps(d, ensure_ascii=False, indent=1)
    if args.out:
        open(args.out, 'w', encoding='utf-8').write(text)
        print('saved', args.out)
    else:
        print(text[:4000])


if __name__ == '__main__':
    main()