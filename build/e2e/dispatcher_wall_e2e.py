#!/usr/bin/env python3
"""Live check of the site dispatcher's login wall and of Smart Search highlighting.

A public view (the access-code form, an invitation, the KML feed) skips the login
wall only when nothing else decides what runs. With no `task`, Joomla takes the
controller from a `controller` request parameter, so `view=redeem&controller=x`
must meet the wall like any other request. As a guest this checks that the
exempt views still open, that the same views with a `controller` parameter are
sent to the login page, and that an ordinary view is too. Then, signed in, it
finds a member through Smart Search and checks that the result link's
`highlight` parameter decodes the way Joomla's highlight plugin reads it:
base64 of a JSON list of terms.
Usage: dispatcher_wall_e2e.py <site-id>
"""
import base64
import json
import os
import re
import sys
import urllib.error
import urllib.parse
import urllib.request

here = os.path.dirname(os.path.abspath(__file__))
SITE_ARG = sys.argv[1]
sys.argv = ['smart_search_e2e.py', SITE_ARG]
ns = {'__file__': os.path.join(here, 'smart_search_e2e.py'), '__name__': 'harness'}
exec(open(ns['__file__']).read().split('plugins = sql(')[0], ns)
if ns['props'].get(f'builder.{SITE_ARG}.role', '').strip() != 'test':
    sys.exit(f'{SITE_ARG} is not a test site (builder.{SITE_ARG}.role=test); refusing to run.')
sql, t, site_login, SITE, SITE_ID = ns['sql'], ns['t'], ns['site_login'], ns['SITE'], ns['SITE_ID']
admin_login, member, save, link, check = ns['admin_login'], ns['member'], ns['save'], ns['link'], ns['check']
ADMIN_USER, ADMIN_PASS, FINDER = ns['ADMIN_USER'], ns['ADMIN_PASS'], ns['FINDER']
results = ns['results']
ALIAS = 'wall-highlight'
HIGHLIGHT = "type = 'plugin' AND folder = 'system' AND element = 'highlight'"


class Stay(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


GUEST = urllib.request.build_opener(Stay)
GUEST.addheaders = [('User-Agent', 'cwmconnect-e2e')]


def first(url):
    """The guest's first response to url: (status, Location, body)."""
    try:
        with GUEST.open(url, timeout=60) as r:
            return r.status, None, r.read().decode('utf-8', 'replace')
    except urllib.error.HTTPError as e:
        return e.code, e.headers.get('Location'), e.read().decode('utf-8', 'replace')


def walled(status, location):
    return status in (301, 302, 303, 307, 308) and bool(location) and 'login' in urllib.parse.unquote(location).lower()


BASE = f'{SITE}/index.php?option=com_cwmconnect'
plugins = sql(f"SELECT extension_id, enabled FROM {t('extensions')} WHERE {FINDER}")
highlight_was = sql(f"SELECT enabled FROM {t('extensions')} WHERE {HIGHLIGHT}")[0][0]
sql(f"DELETE FROM {t('cwmconnect_details')} WHERE alias = '{ALIAS}'")
try:
    print(f'== {SITE_ID}: a guest at the public views')
    for label, query in (('the access-code form', 'view=redeem'),
                         ('an invitation', 'view=invitation&token=nosuchtoken'),
                         ('the KML feed', 'view=members&format=kml')):
        status, location, _ = first(f'{BASE}&{query}')
        check(f'{label} is not held at the login wall', not walled(status, location), f'{status} {location}')
    status, location, _ = first(f'{BASE}&view=members&format=kml')
    check('the KML feed answers for itself (no token: refused, not redirected)', status == 403, str(status))

    print(f'== {SITE_ID}: the same views with a controller parameter')
    for label, query in (('the access-code form', 'view=redeem'),
                         ('an invitation', 'view=invitation&token=nosuchtoken'),
                         ('the KML feed', 'view=members&format=kml')):
        for controller in ('members', 'profile', 'photo'):
            status, location, _ = first(f'{BASE}&{query}&controller={controller}')
            check(f'{label} with controller={controller} meets the wall', walled(status, location), f'{status} {location}')
    status, location, _ = first(f'{BASE}&view=members')
    check('an ordinary view meets the wall', walled(status, location), f'{status} {location}')

    print(f'== {SITE_ID}: Smart Search highlighting')
    sql(f"UPDATE {t('extensions')} SET enabled = 1 WHERE {FINDER} OR {HIGHLIGHT}")
    admin = admin_login()
    mid = member(ALIAS, 1)
    ok, detail = save(admin, mid)
    check('(setup) a member is saved and indexed', ok and link(mid) is not None, detail)
    c = site_login(ADMIN_USER, ADMIN_PASS)
    _, status, body = c.get(f'{SITE}/index.php?option=com_finder&view=search&q=Zanzibar')
    hrefs = [h.replace('&amp;', '&') for h in re.findall(r'href="([^"]*highlight=[^"]*)"', body)]
    check('a search for the surname lists the member with a highlight link', status == 200 and bool(hrefs),
          f'HTTP {status}, {len(hrefs)} links')
    decoded = []
    for href in hrefs:
        value = urllib.parse.unquote(re.search(r'highlight=([^&]+)', href).group(1))
        try:
            decoded.append(json.loads(base64.b64decode(value + '=' * (-len(value) % 4))))
        except ValueError:
            decoded.append(None)
    check("every highlight value is base64 of a JSON list, as Joomla's highlight plugin reads it",
          bool(decoded) and all(isinstance(d, list) and d for d in decoded), str(decoded[:3]))
    check('and the list holds the searched word', any('zanzibar' in str(d).lower() for d in decoded if d), str(decoded[:3]))
finally:
    # Through the index, while the plugin is on: deleting the rows directly
    # would leave their terms behind, counted as still in use.
    ids = [r[0] for r in sql(f"SELECT id FROM {t('cwmconnect_details')} WHERE alias = '{ALIAS}'")]
    if ids:
        ns['php'](ns['REMOVE'], *ids)
    sql(f"DELETE FROM {t('cwmconnect_details')} WHERE alias = '{ALIAS}'")
    for ext_id, enabled in plugins:
        sql(f"UPDATE {t('extensions')} SET enabled = {int(enabled)} WHERE extension_id = {int(ext_id)}")
    sql(f"UPDATE {t('extensions')} SET enabled = {int(highlight_was)} WHERE {HIGHLIGHT}")

check('the test member is gone', sql(f"SELECT COUNT(*) FROM {t('cwmconnect_details')} WHERE alias = '{ALIAS}'")[0][0] == '0')
print(f'{sum(results)} passed, {len(results) - sum(results)} failed')
sys.exit(0 if all(results) else 1)
