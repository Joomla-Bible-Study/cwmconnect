#!/usr/bin/env python3
"""Live check that every admin list moves to the page a person clicks.

A page link posts the list's form with a new start row, the way Joomla's
pagination script does. Each list gets twelve rows tagged with a run tag,
searched for and shown five to a page: the first post must start at row 6
and a second post at row 11. A filter whose default didn't match what the
form posts used to put every post back on page one. Rows are made at run
time and removed at the end.
Usage: admin_list_paging_e2e.py <site-id>
"""
import os
import re
import secrets
import sys
import urllib.parse

here = os.path.dirname(os.path.abspath(__file__))
SITE_ARG = sys.argv[1]
sys.argv = ['admin_list_filters_e2e.py', SITE_ARG]
ns = {'__file__': os.path.join(here, 'admin_list_filters_e2e.py'), '__name__': 'harness'}
exec(open(ns['__file__']).read().split("print(f'== {SITE_ID}: admin list filters")[0], ns)
globals().update({k: ns[k] for k in ('sql', 't', 'lit', 'admin_login', 'SITE', 'SITE_ID', 'LISTS')})
# The form parser lives in the harness admin_list_filters_e2e.py loads.
globals().update({k: ns['ns'][k] for k in ('Forms', 'Form')})

TAG = 'E2EP' + secrets.token_hex(3).upper()
ROWS = 12
PER_PAGE = 5
results = []


def check(label, ok, detail=''):
    results.append(ok)
    print(('  PASS ' if ok else '  FAIL ') + label + (f'  [{detail}]' if detail and not ok else ''), flush=True)


def first_row(body):
    """The first row number in the pagination counter, such as 6 in '6 - 10 / 12'."""
    found = re.search(r'(\d+) - \d+ / \d+ ', body)
    return int(found.group(1)) if found else None


def admin_form(page_url, body):
    parser = Forms()
    parser.feed(body)
    for raw in parser.forms:
        if raw['attrs'].get('id') == 'adminForm':
            return Form(raw, page_url)
    return None


def cleanup():
    for _, _, table, column, _ in LISTS:
        sql(f"DELETE FROM {t(table)} WHERE {column} LIKE {lit(TAG + '%')}")
    sql(f"DELETE FROM {t('cwmconnect_pc_field_map')} WHERE pc_field_slug LIKE {lit(TAG.lower() + '%')}")


print(f'== {SITE_ID}: admin list paging (tag {TAG})')
try:
    admin = admin_login()
    # Reconcile is a comparison page, not a list with a page form.
    for view, seed, _, _, _ in [row for row in LISTS if row[0] != 'reconcile']:
        for n in range(ROWS):
            sql(seed(f'{TAG} {n:02d}', f'{TAG.lower()}-{n:02d}', '*'))

        query = [('option', 'com_cwmconnect'), ('view', view), ('filter[search]', TAG), ('list[limit]', str(PER_PAGE))]
        if view == 'geostatus':
            # Map Locations shows only members who need attention unless asked for all.
            query.append(('filter[reason]', 'all'))
        page_url, status, body = admin.get(SITE + '/administrator/index.php?' + urllib.parse.urlencode(query))
        check(f'{view}: the first page starts at row 1', first_row(body) == 1, f'HTTP {status}, {first_row(body)}')

        for start in (PER_PAGE, 2 * PER_PAGE):
            form = admin_form(page_url, body)
            if form is None:
                check(f'{view}: the list has its form', False)
                break
            form.set('limitstart', str(start))
            form.set('task', '')
            page_url, status, body = admin.submit(form)
            check(f'{view}: a page click starts at row {start + 1}', first_row(body) == start + 1, f'HTTP {status}, {first_row(body)}')
finally:
    cleanup()

print(f'  {sum(results)}/{len(results)} checks passed')
sys.exit(0 if results and all(results) else 1)
