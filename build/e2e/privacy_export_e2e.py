#!/usr/bin/env python3
"""Live check of privacy exports found by email, and of the note on the site's
privacy request form.

An account linked to no entry, or a request with no account, gets the one entry
with its email address. An address on several entries, or on an entry linked to
another account, gets a note instead of an entry. A removal never goes by
address: the entry an unlinked account's address finds is left exactly as it
was. The privacy request form points a member to My Profile, or to the church
office when they can't open the directory, and the admin's form has no note.
Usage: privacy_export_e2e.py <site-id>
"""
import html
import os
import re
import sys
import xml.etree.ElementTree as ET

here = os.path.dirname(os.path.abspath(__file__))
SITE_ARG = sys.argv[1] if len(sys.argv) > 1 else ''
sys.argv = ['smart_search_e2e.py', SITE_ARG]
ns = {'__file__': os.path.join(here, 'smart_search_e2e.py'), '__name__': 'harness'}
exec(open(ns['__file__']).read().split('plugins = sql(')[0], ns)
globals().update({k: ns[k] for k in ('sql', 't', 'admin_login', 'site_login', 'admin_save_user', 'user_id',
                                     'messages', 'form_token', 'PW', 'SITE_ID', 'SITE')})

USERS = {'px-solo': 'px-one@example.com', 'px-holder': 'px-holder@example.com', 'px-owner': 'px-both@example.com'}
ALIASES = ('px-one', 'px-lone', 'px-twin-a', 'px-twin-b', 'px-held', 'px-own', 'px-other')
COMPONENT = "element = 'com_cwmconnect' AND type = 'component'"
SHARED_NOTE = 'more than one church directory entry'
LINKED_NOTE = 'linked to another account'
FORM_NOTE = "You don't need a privacy request"
results = []


def check(label, ok, detail=''):
    results.append(ok)
    print(('  PASS ' if ok else '  FAIL ') + label + (f'  [{detail}]' if detail else ''), flush=True)


def q(value):
    return "'" + str(value).replace("\\", "\\\\").replace("'", "\\'") + "'"


def member(alias, name, uid, email):
    return int(sql(f"INSERT INTO {t('cwmconnect_details')} (name, lname, alias, email_to, telephone, mobile, address, suburb, state, postcode, "
                   f"funitid, user_id, hidden_fields, params, sortname1, sortname2, sortname3, created_by_alias, metakey, metadesc, metadata, "
                   f"xreference, lat, lng, attribs, published, access, display_in_directory, created, modified) VALUES ({q(name)}, 'Exporter', {q(alias)}, "
                   f"{q(email)}, '555-0111', '555-0112', '2 Export Lane', 'Zanzibar', 'TN', '37212', 0, {uid}, '', '{{}}', "
                   f"'', '', '', '', '', '', '{{}}', '', 0, 0, '', 1, 2, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP()); SELECT LAST_INSERT_ID();")[0][0])


def privacy_request(email, kind):
    return int(sql(f"INSERT INTO {t('privacy_requests')} (email, requested_at, status, request_type, confirm_token) "
                   f"VALUES ({q(email)}, UTC_TIMESTAMP(), 1, {q(kind)}, ''); SELECT LAST_INSERT_ID();")[0][0])


def export(admin, email):
    """The cwmconnect_member items of an export for this address, and the raw reply."""
    rid = privacy_request(email, 'export')
    _, status, body = admin.get(SITE + f'/administrator/index.php?option=com_privacy&task=request.export&format=xml&id={rid}')
    try:
        root = ET.fromstring(body)
    except ET.ParseError:
        return None, f'HTTP {status}: {body[:200]}'
    # Core writes each field as a child element named after it: <item><name>…</name>…</item>.
    items = [{field.tag: (field.text or '') for field in item}
             for domain in root.iter('domain') if domain.get('name') == 'cwmconnect_member'
             for item in domain.iter('item')]
    return items, body


def shown(items, raw):
    """A short account of an export's entries: their names, or the note."""
    if items is None:
        return raw
    return str([i.get('name') or i.get('note', '?') for i in items])


def row(mid):
    return sql(f"SELECT * FROM {t('cwmconnect_details')} WHERE id = {mid}")


def note_of(page):
    """The privacy form note's text and link, read from the page."""
    m = re.search(r'Your church directory entry</h4>(.*?)</div>', page, re.S)
    if not m:
        return None, None
    link = re.search(r'href="([^"]+)"', m.group(1))
    return re.sub(r'<[^>]+>', '', m.group(1)).strip(), html.unescape(link.group(1)) if link else None


def cleanup(user_ids=()):
    names = '(' + ', '.join(q(u) for u in USERS) + ')'
    aliases = '(' + ', '.join(q(a) for a in ALIASES) + ')'
    ids = ', '.join(str(i) for i in user_ids) or '0'
    sql(f"DELETE FROM {t('privacy_requests')} WHERE email LIKE 'px-%@example.com' OR email LIKE 'PX-%'; "
        f"DELETE m FROM {t('user_usergroup_map')} m JOIN {t('users')} u ON u.id = m.user_id WHERE u.username IN {names} OR u.id IN ({ids}); "
        f"DELETE FROM {t('users')} WHERE username IN {names} OR id IN ({ids}); "
        f"DELETE FROM {t('cwmconnect_details')} WHERE alias IN {aliases}")


original_params = sql(f"SELECT params FROM {t('extensions')} WHERE {COMPONENT}")[0][0]
cleanup()
uid = {}
try:
    print(f'== {SITE_ID}: setting up Oona, Lou, the Twins, Hal, Owen and Otto')
    admin = admin_login()
    sql(f"UPDATE {t('extensions')} SET params = JSON_SET(IF(JSON_VALID(params), params, '{{}}'), '$.member_access', '2') WHERE {COMPONENT}")
    # Accounts first: the user plugin pairs a new account to an entry with its email.
    for name, email in USERS.items():
        admin_save_user(admin, 0, name=name.replace('px-', '').title() + ' Exporter', username=name, email=email, password=PW, password2=PW)
    uid = {name: int(user_id(name)) for name in USERS}
    one = member('px-one', 'Oona Single', 'NULL', 'px-one@example.com')
    member('px-lone', 'Lou Lone', 'NULL', 'px-lone@example.com')
    member('px-twin-a', 'Tam Twin', 'NULL', 'px-shared@example.com')
    member('px-twin-b', 'Tia Twin', 'NULL', 'px-shared@example.com')
    member('px-held', 'Hal Held', uid['px-holder'], 'px-held@example.com')
    member('px-own', 'Owen Owner', uid['px-owner'], 'px-own@example.com')
    member('px-other', 'Otto Other', 'NULL', 'px-both@example.com')

    print('== the privacy request form')
    solo = site_login('px-solo', PW)
    _, status, page = solo.get(SITE + '/index.php?option=com_privacy&view=request')
    text, link = note_of(page)
    check('an unlinked account sees the note, in words', text is not None and FORM_NOTE in text and 'PLG_CONTENT_CWMCONNECT_' not in page,
          f'HTTP {status} {text!r}')
    check('... linking to My Profile', link is not None and 'myprofile' in link.lower().replace('-', ''), str(link))
    if link:
        _, status, profile = solo.get(link if link.startswith('http') else SITE + link)
        check('... which opens on the page that points them to "This is me"',
              status == 200 and 'linked to a directory entry yet' in profile and 'This is me' in profile, f'HTTP {status}')
    sql(f"UPDATE {t('extensions')} SET params = JSON_SET(params, '$.member_access', '3') WHERE {COMPONENT}")
    _, status, page = solo.get(SITE + '/index.php?option=com_privacy&view=request')
    text, link = note_of(page)
    check('someone who can\'t open the directory is sent to the church office instead',
          text is not None and 'ask the church office' in text and link is None and 'PLG_CONTENT_CWMCONNECT_' not in page, f'{text!r} {link!r}')
    sql(f"UPDATE {t('extensions')} SET params = JSON_SET(params, '$.member_access', '2') WHERE {COMPONENT}")
    _, status, page = admin.get(SITE + '/administrator/index.php?option=com_privacy&task=request.add')
    check("the admin's request form has no note", 'jform[email]' in page and 'Your church directory entry' not in page, f'HTTP {status}')

    print('== exports')
    items, raw = export(admin, 'px-one@example.com')
    check("an account linked to no entry gets the one entry with its address",
          items is not None and len(items) == 1 and items[0].get('name') == 'Oona Single' and items[0].get('email_to') == 'px-one@example.com',
          shown(items, raw))
    items, raw = export(admin, 'PX-Lone@Example.COM')
    check('a request with no account gets it too, whatever the case of the address',
          items is not None and [i.get('name') for i in items] == ['Lou Lone'], shown(items, raw))
    items, raw = export(admin, 'px-shared@example.com')
    check('an address on two entries gets neither, and a note in words',
          items is not None and len(items) == 1 and SHARED_NOTE in items[0].get('note', '') and 'Twin' not in raw
          and 'PLG_PRIVACY_CWMCONNECT_' not in raw, shown(items, raw))
    items, raw = export(admin, 'px-held@example.com')
    check('an address on an entry linked to another account gets a note, not the entry',
          items is not None and len(items) == 1 and LINKED_NOTE in items[0].get('note', '') and 'Hal Held' not in raw
          and 'PLG_PRIVACY_CWMCONNECT_' not in raw, shown(items, raw))
    items, raw = export(admin, 'px-both@example.com')
    check("a linked account gets its own entry, not another with its address",
          items is not None and [i.get('name') for i in items] == ['Owen Owner'] and 'Otto Other' not in raw, shown(items, raw))

    print('== removal never goes by address')
    before = row(one)
    rid = privacy_request('px-one@example.com', 'remove')
    _, _, page = admin.get(SITE + '/administrator/index.php?option=com_privacy&view=requests')
    _, status, body = admin.get(SITE + f'/administrator/index.php?option=com_privacy&task=request.remove&id={rid}&{form_token(page)}=1')
    msgs = messages(body)
    check("an unlinked account's removal runs", any('removed' in m.lower() for m in msgs), str(msgs))
    check('... and leaves the entry its address finds exactly as it was', row(one) == before and before != [], f'{len(before)} row')
finally:
    sql(f"UPDATE {t('extensions')} SET params = {q(original_params)} WHERE {COMPONENT}")
    cleanup(uid.values())

passed = sum(results)
print(f'{passed} passed, {len(results) - passed} failed')
sys.exit(0 if passed == len(results) else 1)
