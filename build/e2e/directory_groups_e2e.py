#!/usr/bin/env python3
"""Live check that the directory lists members by household: each household
under its own heading, households in name order, then everyone in no household
under one more heading. Checks the grid and the table.
Usage: directory_groups_e2e.py <site-id>
"""
import html
import os
import re
import sys

here = os.path.dirname(os.path.abspath(__file__))
SITE_ARG = sys.argv[1]
sys.argv = ['smart_search_e2e.py', SITE_ARG]
ns = {'__file__': os.path.join(here, 'smart_search_e2e.py'), '__name__': 'harness'}
exec(open(ns['__file__']).read().split('plugins = sql(')[0], ns)
if ns['props'].get(f'builder.{SITE_ARG}.role', '').strip() != 'test':
    sys.exit(f'{SITE_ARG} is not a test site (builder.{SITE_ARG}.role=test); refusing to run.')
globals().update({k: ns[k] for k in ('sql', 't', 'site_login', 'SITE_ID', 'SITE', 'ADMIN_USER', 'ADMIN_PASS')})
results = []

SURNAME = 'Groupwell'


def check(label, ok, detail=''):
    results.append(ok)
    print(('  PASS ' if ok else '  FAIL ') + label + (f'  [{detail}]' if detail and not ok else ''), flush=True)


def household(alias, name):
    return int(sql(f"INSERT INTO {t('cwmconnect_familyunit')} (name, alias, description, image, published, metakey, metadesc, metadata, params, "
                   f"checked_out_time, modified, created, publish_up, publish_down) VALUES ('{name}', '{alias}', '', '', 1, '', '', '', '{{}}', "
                   f"UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP(), '2099-01-01 00:00:00'); SELECT LAST_INSERT_ID();")[0][0])


def member(alias, first, funit):
    sql(f"INSERT INTO {t('cwmconnect_details')} (name, lname, surname, alias, email_to, telephone, params, sortname1, sortname2, sortname3, "
        f"created_by_alias, metakey, metadesc, metadata, xreference, lat, lng, attribs, published, access, display_in_directory, funitid, "
        f"created, modified) VALUES ('{first} {SURNAME}', '{SURNAME}', '{SURNAME}', '{alias}', '', '', '{{}}', '', '', '', '', '', '', '{{}}', '', "
        f"0, 0, '', 1, 2, 1, {funit}, UTC_TIMESTAMP(), UTC_TIMESTAMP())")


def text(body):
    """The page's text in order, without tags."""
    return re.sub(r'\s+', ' ', html.unescape(re.sub(r'<[^>]+>', ' ', body)))


def order_of(body, words):
    page = text(body)
    return sorted(words, key=lambda w: page.find(w) if w in page else 10 ** 9), [w for w in words if w not in page]


def cleanup():
    sql(f"DELETE FROM {t('cwmconnect_details')} WHERE alias LIKE 'dg-e2e-%'; DELETE FROM {t('cwmconnect_familyunit')} WHERE alias LIKE 'dg-e2e-%'")


cleanup()
try:
    zeta = household('dg-e2e-zeta', 'Zeta household')
    alpha = household('dg-e2e-alpha', 'Alpha household')
    member('dg-e2e-aaron', 'Aaron', 0)
    member('dg-e2e-zoe', 'Zoe', zeta)
    member('dg-e2e-zack', 'Zack', zeta)
    member('dg-e2e-bea', 'Bea', alpha)
    c = site_login(ADMIN_USER, ADMIN_PASS)

    expected = ['Alpha household', f'Bea {SURNAME}', 'Zeta household', f'Zack {SURNAME}', f'Zoe {SURNAME}', 'Not in a household', f'Aaron {SURNAME}']
    for mode in ('grid', 'table'):
        print(f'== {SITE_ID}: the directory as a {mode}')
        _, status, body = c.get(SITE + f'/index.php?option=com_cwmconnect&view=members&filter_search={SURNAME}&layout_mode={mode}')
        seen, missing = order_of(body, expected)
        check('every household and member is listed', status == 200 and not missing, f'HTTP {status}, missing {missing}')
        check('households in name order, each with its members, then people in no household', seen == expected, str(seen))
        check('no PHP warning or notice', not re.search(r'<b>(Warning|Notice|Deprecated)</b>', body))
finally:
    cleanup()

check('the test households and members are gone', sql(f"SELECT COUNT(*) FROM {t('cwmconnect_details')} WHERE alias LIKE 'dg-e2e-%'")[0][0] == '0')
print(f'{sum(results)} passed, {len(results) - sum(results)} failed')
sys.exit(0 if all(results) else 1)
