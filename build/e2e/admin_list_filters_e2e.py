#!/usr/bin/env python3
"""Live check that every admin list's search and language filters work as typed.

Each list has a row whose name holds an apostrophe, a percent sign and an underscore, and a
look-alike row that the same characters would match if they were read as SQL syntax. A search
for the apostrophe, for "100%" and for "x_y" must show the first row only, and a language
filter must answer HTTP 200 and keep or drop the row by its language. Members also take
the "author:" and "zip:" prefixes. Rows are made at run time and removed at the end.
Usage: admin_list_filters_e2e.py <site-id>
"""
import os
import secrets
import sys
import urllib.parse

here = os.path.dirname(os.path.abspath(__file__))
SITE_ARG = sys.argv[1]
sys.argv = ['smart_search_e2e.py', SITE_ARG]
ns = {'__file__': os.path.join(here, 'smart_search_e2e.py'), '__name__': 'harness'}
exec(open(ns['__file__']).read().split('plugins = sql(')[0], ns)
if ns['props'].get(f'builder.{SITE_ARG}.role', '').strip() != 'test':
    sys.exit(f'{SITE_ARG} is not a test site (builder.{SITE_ARG}.role=test); refusing to run.')
globals().update({k: ns[k] for k in ('sql', 't', 'admin_login', 'SITE', 'SITE_ID')})

TAG = 'E2EB' + secrets.token_hex(3).upper()
NAME_A = TAG + "A 100% x_y O'Brien"
NAME_B = TAG + 'B 1000 xzy OxBrien'
EMPTY = "'{}'"
results = []


def check(label, ok, detail=''):
    results.append(ok)
    print(('  PASS ' if ok else '  FAIL ') + label + (f'  [{detail}]' if detail and not ok else ''), flush=True)


def lit(value):
    return "'" + value.replace('\\', '\\\\').replace("'", "''") + "'"


def now():
    return 'UTC_TIMESTAMP()'


# One INSERT per table: the columns the table needs, then the language, which the filter tests.
def member(name, alias, lang):
    return (f"INSERT INTO {t('cwmconnect_details')} (name, lname, alias, email_to, telephone, address, postcode, params, sortname1, sortname2, "
            f"sortname3, created_by_alias, metakey, metadesc, metadata, xreference, lat, lng, attribs, published, access, display_in_directory, "
            f"language, created, modified) VALUES ({lit(name)}, 'Zanzibar', {lit(alias)}, '', '', '', '99999', {EMPTY}, '', '', '', '', '', '', "
            f"{EMPTY}, '', 0, 0, '', 1, 1, 1, {lit(lang)}, {now()}, {now()})")


def household(name, alias, lang):
    return (f"INSERT INTO {t('cwmconnect_familyunit')} (name, alias, description, image, published, metakey, metadesc, metadata, params, "
            f"language, checked_out_time, modified, created, publish_up, publish_down) VALUES ({lit(name)}, {lit(alias)}, '', '', 1, '', '', "
            f"{EMPTY}, {EMPTY}, {lit(lang)}, {now()}, {now()}, {now()}, {now()}, '2099-01-01 00:00:00')")


def position(name, alias, lang):
    return (f"INSERT INTO {t('cwmconnect_position')} (name, alias, published, metakey, metadesc, metadata, params, language) "
            f"VALUES ({lit(name)}, {lit(alias)}, 1, '', '', {EMPTY}, {EMPTY}, {lit(lang)})")


def kml(name, alias, lang):
    return (f"INSERT INTO {t('cwmconnect_kml')} (name, alias, published, metakey, metadesc, metadata, params, style, language) "
            f"VALUES ({lit(name)}, {lit(alias)}, 1, '', '', {EMPTY}, {EMPTY}, '', {lit(lang)})")


def dirheader(name, alias, lang):
    return (f"INSERT INTO {t('cwmconnect_dirheader')} (name, alias, description, published, metakey, metadesc, metadata, params, language) "
            f"VALUES ({lit(name)}, {lit(alias)}, '', 1, '', '', {EMPTY}, {EMPTY}, {lit(lang)})")


def feedtoken(name, alias, lang):
    return (f"INSERT INTO {t('cwmconnect_feed_tokens')} (user_id, token_hash, label, created_at) "
            f"VALUES (0, {lit(secrets.token_hex(32))}, {lit(name)}, {now()})")


def pcmapping(name, alias, lang):
    return (f"INSERT INTO {t('cwmconnect_pc_field_map')} (pc_field_id, pc_field_name, pc_field_slug, joomla_field_id, created_at) "
            f"VALUES ({secrets.randbelow(10**12) + 10**12}, {lit(name)}, {lit(alias)}, {secrets.randbelow(10**9) + 10**9}, {now()})")


# view, seed, the table and column to clean up by, whether the list has a language filter.
LISTS = [
    ('members', member, 'cwmconnect_details', 'name', True),
    ('geostatus', member, 'cwmconnect_details', 'name', True),
    ('reconcile', member, 'cwmconnect_details', 'name', False),
    ('familyunits', household, 'cwmconnect_familyunit', 'name', True),
    ('positions', position, 'cwmconnect_position', 'name', True),
    ('kmls', kml, 'cwmconnect_kml', 'name', True),
    ('dirheaders', dirheader, 'cwmconnect_dirheader', 'name', True),
    ('feedtokens', feedtoken, 'cwmconnect_feed_tokens', 'label', False),
    ('pcmappings', pcmapping, 'cwmconnect_pc_field_map', 'pc_field_name', False),
]


def listing(admin, view, **filters):
    query = [('option', 'com_cwmconnect'), ('view', view), ('list[limit]', '100')]
    query += [(f'filter[{k}]', v) for k, v in filters.items()]
    if view == 'geostatus':
        # Map Locations shows only members who need attention unless asked for all.
        query.append(('filter[reason]', 'all'))
    _, status, body = admin.get(SITE + '/administrator/index.php?' + urllib.parse.urlencode(query))
    return status, body


def seen(body, marker):
    return marker in body


def cleanup():
    for _, _, table, column, _ in LISTS:
        sql(f"DELETE FROM {t(table)} WHERE {column} LIKE {lit(TAG + '%')}")
    # The alias column carries the tag too, for tables whose name column isn't the one searched.
    sql(f"DELETE FROM {t('cwmconnect_pc_field_map')} WHERE pc_field_slug LIKE {lit(TAG.lower() + '%')}")


print(f'== {SITE_ID}: admin list filters (tag {TAG})')
try:
    admin = admin_login()
    for view, seed, table, column, has_language in LISTS:
        alias_a, alias_b = (TAG + 'a').lower(), (TAG + 'b').lower()
        sql(seed(NAME_A, alias_a, '*'))
        sql(seed(NAME_B, alias_b, '*'))
        a, b = TAG + 'A', TAG + 'B'

        for label, term, want_a, want_b in (
            ('an apostrophe', "O'Brien", True, False),
            ('a percent sign', '100%', True, False),
            ('an underscore', 'x_y', True, False),
            ('the run tag', TAG, True, True),
        ):
            status, body = listing(admin, view, search=term)
            ok = status == 200 and seen(body, a) == want_a and seen(body, b) == want_b
            check(f'{view}: searching {label} answers 200 and lists the right rows', ok,
                  f'HTTP {status}, A {seen(body, a)}, B {seen(body, b)}')

        if has_language:
            for lang, shown in (('*', True), ('en-GB', False)):
                status, body = listing(admin, view, search=TAG, language=lang)
                check(f'{view}: language {lang} answers 200 and {"keeps" if shown else "drops"} the rows',
                      status == 200 and seen(body, a) == shown, f'HTTP {status}, A {seen(body, a)}')

        if view == 'members':
            status, _ = listing(admin, view, search='author:' + "O'Brien 100%")
            check('members: an author: search answers 200', status == 200, f'HTTP {status}')
            status, body = listing(admin, view, search='zip: 99 99')
            check('members: a zip: search with a space answers 200', status == 200, f'HTTP {status}')
            status, body = listing(admin, view, search='zip:99999')
            check('members: a zip: search finds the postcode', status == 200 and seen(body, a), f'HTTP {status}')
            status, body = listing(admin, view, search='id:0')
            check('members: an id: search answers 200', status == 200, f'HTTP {status}')

        if view == 'dirheaders':
            status, body = listing(admin, view, search=TAG, section="x' OR '1'='1")
            check('dirheaders: a section filter is a value, not SQL (200, no rows)', status == 200 and not seen(body, a), f'HTTP {status}')
        sql(f"DELETE FROM {t(table)} WHERE {column} LIKE {lit(TAG + '%')}")
finally:
    cleanup()

print(f'{sum(results)} passed, {len(results) - sum(results)} failed')
sys.exit(0 if all(results) else 1)
