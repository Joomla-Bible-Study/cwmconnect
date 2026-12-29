#!/usr/bin/env python3
"""Live check that the Options page never shows the Planning Center token or the
geocoding key, keeps them when the field is saved empty, replaces them when a
new value is typed, and removes them through the "remove" box.

Nothing is sent to Planning Center or Google: the Client ID is emptied while
the page loads, so the membership-type picker uses its built-in list.
Every setting it changes is put back exactly. Usage: pc_options_e2e.py <site-id>
"""
import os
import secrets
import sys

here = os.path.dirname(os.path.abspath(__file__))
SITE_ARG = sys.argv[1]
sys.argv = ['smart_search_e2e.py', SITE_ARG]
ns = {'__file__': os.path.join(here, 'smart_search_e2e.py'), '__name__': 'harness'}
exec(open(ns['__file__']).read().split('plugins = sql(')[0], ns)
if ns['props'].get(f'builder.{SITE_ARG}.role', '').strip() != 'test':
    sys.exit(f'{SITE_ARG} is not a test site (builder.{SITE_ARG}.role=test); refusing to run.')
globals().update({k: ns[k] for k in ('sql', 't', 'admin_login', 'messages', 'SITE_ID', 'SITE')})
results = []

COMPONENT = "element = 'com_cwmconnect' AND type = 'component'"
OPTIONS = SITE + '/administrator/index.php?option=com_config&view=component&component=com_cwmconnect'
TOKEN, GEO = 'pc_personal_access_token', 'geocode_api_key'


def check(label, ok, detail=''):
    results.append(ok)
    print(('  PASS ' if ok else '  FAIL ') + label + (f'  [{detail}]' if detail and not ok else ''), flush=True)


def stored(key):
    rows = sql(f"SELECT COALESCE(JSON_UNQUOTE(JSON_EXTRACT(params, '$.{key}')), '<none>') FROM {t('extensions')} WHERE {COMPONENT}")
    # sql() drops an empty value, so no row means the key holds ''.
    return rows[0][0] if rows and rows[0] else ''


def setting(key, value):
    sql(f"UPDATE {t('extensions')} SET params = JSON_SET(IF(JSON_VALID(params), params, '{{}}'), '$.{key}', '{value}') WHERE {COMPONENT}")


def options_form(c):
    return c.form(OPTIONS, lambda f: f.attrs.get('id') == 'component-form')


def save(c, **posted):
    form = options_form(c)
    for name, value in posted.items():
        form.set(f'jform[{name}]', value)
    form.set('task', 'component.apply')
    _, status, body = c.submit(form)
    return status, messages(body)


params = sql(f"SELECT params FROM {t('extensions')} WHERE {COMPONENT}")[0][0]
token, geo, token2 = (f'e2e-{secrets.token_hex(12)}' for _ in range(3))
try:
    admin = admin_login()
    setting('pc_application_id', '')
    setting(TOKEN, token)
    setting(GEO, geo)

    print(f'== {SITE_ID}: the Options page')
    _, status, body = admin.get(OPTIONS)
    check('the Options page loads', status == 200, f'HTTP {status}')
    check('the page does not contain the token or the key', token not in body and geo not in body)
    check('it says a value is stored', 'A value is stored' in body)

    print(f'== {SITE_ID}: saving with the fields empty')
    status, msgs = save(admin)
    check('the save works', status == 200, f'HTTP {status} {msgs}')
    check('the stored token is kept', stored(TOKEN) == token, stored(TOKEN))
    check('the stored key is kept', stored(GEO) == geo, stored(GEO))
    check('the remove boxes are not stored', stored(TOKEN + '_clear') == '<none>' and stored(GEO + '_clear') == '<none>')

    print(f'== {SITE_ID}: typing a new value')
    save(admin, **{TOKEN: token2})
    check('a typed token replaces the stored one', stored(TOKEN) == token2, stored(TOKEN))
    check('the key is untouched', stored(GEO) == geo)

    print(f'== {SITE_ID}: the remove box')
    save(admin, **{TOKEN + '_clear': '1'})
    check('the token is removed', stored(TOKEN) == '', repr(stored(TOKEN)))
    check('the key is kept', stored(GEO) == geo)
    check('the box is not stored', stored(TOKEN + '_clear') == '<none>')
    _, _, body = admin.get(OPTIONS)
    check('the page says nothing is stored for the token', 'Nothing is stored yet' in body)
    check('and still hides the key', geo not in body)
finally:
    sql(f"UPDATE {t('extensions')} SET params = CONVERT(UNHEX('{params.encode().hex()}') USING utf8mb4) WHERE {COMPONENT}")

print(f'{sum(results)} passed, {len(results) - sum(results)} failed')
sys.exit(0 if all(results) else 1)
