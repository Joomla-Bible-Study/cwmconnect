#!/usr/bin/env python3
"""Live check that a profile URL never names its member.

With the SEF plugin's Strict Routing on, Joomla redirects a guest's
`?option=com_cwmconnect&view=profile&id=N` to its SEF form before the login
wall runs. That form used to end in the member's alias, which holds their name
and Planning Center id, so anyone counting through the ids could read the
whole directory, children included. This turns Strict Routing on and asks for
an adult's, a child's and a missing member's profile as a guest. It checks that
the redirects carry only the id and that the guest ends at the login page. Then,
signed in, it checks that the directory's links, to profiles and to
households, carry only ids, and that a link
made before the change still opens the right member. Strict Routing is put back
as it was.
Usage: profile_urls_e2e.py <site-id>
"""
import base64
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
ADMIN_USER, ADMIN_PASS = ns['ADMIN_USER'], ns['ADMIN_PASS']
results = []

SEF = "type = 'plugin' AND folder = 'system' AND element = 'sef'"
# alias, name, Planning Center id, is_child: the alias is shaped as the sync makes it.
ADULT = ('pua-zanzibar-pc-990991', 'Pua Zanzibar', 990991, 0)
CHILD = ('kitra-zanzibar-pc-990992', 'Kitra Zanzibar', 990992, 1)
ALIASES = f"('{ADULT[0]}', '{CHILD[0]}')"


def check(label, ok, detail=''):
    results.append(ok)
    print(('  PASS ' if ok else '  FAIL ') + label + (f'  [{detail}]' if detail and not ok else ''), flush=True)


def q(value):
    return "'" + str(value).replace("\\", "\\\\").replace("'", "\\'") + "'"


def member(alias, name, pc, child):
    return int(sql(f"INSERT INTO {t('cwmconnect_details')} (name, lname, alias, email_to, telephone, address, params, sortname1, sortname2, "
                   f"sortname3, created_by_alias, metakey, metadesc, metadata, xreference, lat, lng, attribs, published, access, "
                   f"display_in_directory, pc_person_id, is_child, created, modified) VALUES ({q(name)}, 'Zanzibar', {q(alias)}, '', '', '', "
                   f"'{{}}', '', '', '', '', '', '', '{{}}', '', 0, 0, '', 1, 2, 1, {pc}, {child}, UTC_TIMESTAMP(), UTC_TIMESTAMP()); "
                   f"SELECT LAST_INSERT_ID();")[0][0])


class Stay(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


GUEST = urllib.request.build_opener(Stay)
GUEST.addheaders = [('User-Agent', 'cwmconnect-e2e')]


def hops(url):
    """The guest's way from url: (status, Location) per response, ending with the page it lands on."""
    out = []
    for _ in range(6):
        try:
            with GUEST.open(url, timeout=60) as r:
                out.append((r.status, None))
                return out
        except urllib.error.HTTPError as e:
            location = e.headers.get('Location')
            out.append((e.code, location))
            if e.code not in (301, 302, 303, 307, 308) or not location:
                return out
            url = urllib.parse.urljoin(url, location)
    return out


def readable(location):
    """A Location as a reader sees it, with the login page's base64 `return` decoded too."""
    text = urllib.parse.unquote(location)
    for value in urllib.parse.parse_qs(urllib.parse.urlsplit(location).query).get('return', []):
        try:
            text += ' ' + base64.b64decode(value + '=' * (-len(value) % 4)).decode('utf-8', 'replace')
        except ValueError:
            pass
    return text.lower()


def naming(chain, person):
    alias, name, pc, _ = person
    words = [alias, str(pc), *name.lower().split()]
    return [loc for _, loc in chain if loc and any(w in readable(loc) for w in words)]


def to_profile(chain, mid):
    return [loc for _, loc in chain if loc and re.search(rf'/profile/{mid}$', urllib.parse.urlsplit(loc).path)]


strict = sql(f"SELECT enabled, COALESCE(JSON_UNQUOTE(JSON_EXTRACT(params, '$.strictrouting')), 'none') FROM {t('extensions')} WHERE {SEF}")[0]
sql(f"DELETE FROM {t('cwmconnect_details')} WHERE alias IN {ALIASES}")
try:
    print(f'== {SITE_ID}: Strict Routing on, a guest asks for profiles by number')
    sql(f"UPDATE {t('extensions')} SET enabled = 1, "
        f"params = JSON_SET(IF(JSON_VALID(params), params, '{{}}'), '$.strictrouting', '1') WHERE {SEF}")
    ids = {person: member(*person) for person in (ADULT, CHILD)}
    landing = {}
    for label, person in (('an adult', ADULT), ('a child', CHILD)):
        mid = ids[person]
        chain = hops(f'{SITE}/index.php?option=com_cwmconnect&view=profile&id={mid}')
        landing[person] = to_profile(chain, mid)
        check(f"{label}'s profile redirects to its SEF form, so Strict Routing is acting", bool(landing[person]), str(chain))
        check(f'no redirect names {label}, in its path or in the login page\'s return address', not naming(chain, person),
              str(naming(chain, person)))
        check('and the guest lands on the login page', chain[-1][0] == 200 and any(loc and 'login' in loc for _, loc in chain), str(chain))

    missing = int(sql(f"SELECT COALESCE(MAX(id), 0) + 1000 FROM {t('cwmconnect_details')}")[0][0])
    chain = hops(f'{SITE}/index.php?option=com_cwmconnect&view=profile&id={missing}')
    check("a missing member's number redirects the same way, so the redirect shows no one exists", bool(to_profile(chain, missing)), str(chain))

    print(f'== {SITE_ID}: signed in')
    c = site_login(ADMIN_USER, ADMIN_PASS)
    # The grid shows household cards when nothing is searched; the table lists people.
    _, status, body = c.get(f'{SITE}/index.php?option=com_cwmconnect&view=members&filter_search=&layout_mode=table')
    links = re.findall(r'/profile/(\d+)([^"\'?#<\s]*)', body)
    named = [link for link in links if link[1].startswith('-')]
    check('the directory table links to profiles', status == 200 and bool(links), f'HTTP {status}, {len(links)} profile links')
    check('and none of its links carries more than the id', not named, str(named[:3]))
    _, status, body = c.get(f'{SITE}/index.php?option=com_cwmconnect&view=members&filter_search=&layout_mode=grid')
    links = re.findall(r'/(profile|household)/(\d+)([^"\'?#<\s]*)', body)
    named = [link for link in links if link[2].startswith('-')]
    check("the directory grid's profile and household links carry only the id", status == 200 and bool(links) and not named,
          f'HTTP {status}, {len(links)} links, named {named[:3]}')

    url = urllib.parse.urljoin(SITE + '/', landing[ADULT][0]) if landing[ADULT] else ''
    _, status, body = c.get(url) if url else ('', 0, '')
    check("the id-only link opens the member's profile", status == 200 and ADULT[1] in body, f'HTTP {status} {url}')
    _, status, body = c.get(url + '-' + ADULT[0]) if url else ('', 0, '')
    check('a link made before the change, ending in the alias, opens the same profile', status == 200 and ADULT[1] in body, f'HTTP {status}')
finally:
    restore = "JSON_REMOVE(params, '$.strictrouting')" if strict[1] == 'none' else f"JSON_SET(params, '$.strictrouting', {q(strict[1])})"
    sql(f"UPDATE {t('extensions')} SET enabled = {int(strict[0])}, params = {restore} WHERE {SEF}")
    sql(f"DELETE FROM {t('cwmconnect_details')} WHERE alias IN {ALIASES}")

after = sql(f"SELECT enabled, COALESCE(JSON_UNQUOTE(JSON_EXTRACT(params, '$.strictrouting')), 'none') FROM {t('extensions')} WHERE {SEF}")[0]
check('Strict Routing is put back as it was', after == strict, f'{strict} -> {after}')
check('the test members are gone', sql(f"SELECT COUNT(*) FROM {t('cwmconnect_details')} WHERE alias IN {ALIASES}")[0][0] == '0')

print(f'{sum(results)} passed, {len(results) - sum(results)} failed')
sys.exit(0 if all(results) else 1)
