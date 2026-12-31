#!/usr/bin/env python3
"""Live check that a member's own access level is honoured on the site.

Quill's row is raised to a view level only Super Users hold; Bob and Cal are
ordinary members. Pat is an ordinary signed-in member. Checks that Pat does not
find Quill (or her household, which holds no one else) in the members list and
its search, the households page, the household and profile pages, the map, the
KML feed and the directory PDF, that Super Users still do, and that a search
containing quotes and LIKE wildcards still works now that it is bound.
Usage: row_access_e2e.py <site-id>
"""
import hashlib
import json
import os
import re
import subprocess
import sys
import tempfile
import unicodedata
import urllib.request

src = open(__file__.replace('row_access_e2e.py', 'e2e_pairing.py')).read()
exec(src.split('# ---------------------------------------------------------------- run')[0])
SITE_ID = sys.argv[1]
ADMIN_USER = props[f'builder.{SITE_ID}.admin_user'].strip()
ADMIN_PASS = props[f'builder.{SITE_ID}.admin_pass'].strip()
if props.get(f'builder.{SITE_ID}.role', '').strip() != 'test':
    sys.exit(f'{SITE_ID} is not a test site (builder.{SITE_ID}.role=test); refusing to run.')

USERS = ('ra-pat',)
ALIASES = ('ra-quill', 'ra-bob', 'ra-cal', 'ra-ned', 'ra-zed')
HOUSEHOLDS = ('ra-h1', 'ra-h2')
LEVEL = 'ra-private'
REGISTERED = 2  # the group every signed-in member is in; given the map permission for the test
BASE = '/index.php?option=com_cwmconnect&'
outcomes = []


def check(label, ok, detail=''):
    outcomes.append(ok)
    print(('  PASS ' if ok else '  FAIL ') + label + (f'  [{detail}]' if detail else ''), flush=True)


def q(value):
    return "'" + str(value).replace("\\", "\\\\").replace("'", "\\'") + "'"


def household(alias, name):
    return int(sql(f"INSERT INTO {t('cwmconnect_familyunit')} (name, alias, description, image, published, metakey, metadesc, metadata, params, "
                   f"checked_out_time, modified, created, publish_up, publish_down) VALUES ({q(name)}, {q(alias)}, '', '', 1, '', '', '', '{{}}', "
                   f"UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP(), '2099-01-01 00:00:00'); SELECT LAST_INSERT_ID();")[0][0])


def member(alias, name, funit, access, lat, lng):
    return int(sql(f"INSERT INTO {t('cwmconnect_details')} (name, lname, alias, email_to, telephone, mobile, address, suburb, state, postcode, "
                   f"image, funitid, hidden_fields, params, sortname1, sortname2, sortname3, created_by_alias, metakey, metadesc, metadata, "
                   f"xreference, lat, lng, attribs, published, access, display_in_directory, created, modified) VALUES ({q(name)}, {q(name.split()[-1])}, {q(alias)}, "
                   f"'{alias}@example.com', '', '', '{alias} Street', 'Nashville', 'TN', '37212', '', {funit}, '', '{{}}', "
                   f"'', '', '', '', '', '', '{{}}', '', {lat}, {lng}, '', 1, {access}, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP()); SELECT LAST_INSERT_ID();")[0][0])


def get(c, query):
    url = SITE + BASE + query
    if c is None:
        c = Client()
    _, status, body = c.get(url)
    return status, body


def pdf_text(c):
    jar = next(h.cookiejar for h in c.op.handlers if isinstance(h, urllib.request.HTTPCookieProcessor))
    op = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar))
    with op.open(SITE + BASE + 'view=members&format=pdf', timeout=180) as r:
        body = r.read()
    with tempfile.NamedTemporaryFile(suffix='.pdf', delete=False) as fh:
        fh.write(body)
        path = fh.name
    text = subprocess.run(['pdftotext', '-layout', path, '-'], capture_output=True, text=True).stdout
    os.remove(path)
    return ' '.join(unicodedata.normalize('NFKC', text).split())


def map_names(body):
    for m in re.finditer(r'<script[^>]*class="joomla-script-options[^"]*"[^>]*>(.*?)</script>', body, re.S):
        opts = json.loads(m.group(1)).get('com_cwmconnect.map')
        if opts is not None:
            return {mb['name'] for pin in opts.get('pins', []) for mb in pin['members']}
    return set()


def cleanup():
    names_ = '(' + ', '.join(q(u) for u in USERS) + ')'
    sql(f"DELETE m FROM {t('user_usergroup_map')} m JOIN {t('users')} u ON u.id = m.user_id WHERE u.username IN {names_}; "
        f"DELETE v FROM {t('cwmconnect_verified_emails')} v JOIN {t('users')} u ON u.id = v.user_id WHERE u.username IN {names_}; "
        f"DELETE f FROM {t('cwmconnect_feed_tokens')} f JOIN {t('users')} u ON u.id = f.user_id WHERE u.username IN {names_}; "
        f"DELETE FROM {t('users')} WHERE username IN {names_}; "
        f"DELETE FROM {t('cwmconnect_details')} WHERE alias IN ({', '.join(q(a) for a in ALIASES)}); "
        f"DELETE FROM {t('cwmconnect_familyunit')} WHERE alias IN ({', '.join(q(a) for a in HOUSEHOLDS)}); "
        f"DELETE FROM {t('viewlevels')} WHERE title = {q(LEVEL)}")


original_rules = sql(f"SELECT rules FROM {t('assets')} WHERE name = 'com_cwmconnect'")[0][0]
cleanup()
try:
    print(f'== {SITE_ID}: setting up Quill (access raised), Bob, Cal, Ned; Pat')
    admin = admin_login()
    admin_save_user(admin, 0, name='ra-pat', username='ra-pat', email='ra-pat@example.com', password=PW, password2=PW)
    pat = int(user_id('ra-pat'))
    # Options never saved leaves member_access unset (the mysql client prints NULL); the component then uses Registered (2).
    member_level_raw = sql(f"SELECT JSON_UNQUOTE(JSON_EXTRACT(params, '$.member_access')) FROM {t('extensions')} WHERE element = 'com_cwmconnect' AND type = 'component'")[0][0]
    member_level = int(member_level_raw) if member_level_raw and member_level_raw != 'NULL' else 2
    sql(f"INSERT INTO {t('viewlevels')} (title, ordering, rules) VALUES ({q(LEVEL)}, 99, '[8]')")
    private = int(sql(f"SELECT id FROM {t('viewlevels')} WHERE title = {q(LEVEL)}")[0][0])
    sql(f"UPDATE {t('assets')} SET rules = JSON_SET(rules, '$.\"cwmconnect.directory.map\"', JSON_OBJECT('{REGISTERED}', 1)) WHERE name = 'com_cwmconnect'")
    h1, h2 = household('ra-h1', 'Quillhold'), household('ra-h2', 'Openhold')
    quill = member('ra-quill', 'Rowena Quillfeather', h1, private, 36.150001, -86.790001)
    bob = member('ra-bob', 'Bob Openfield', h2, member_level, 36.160002, -86.780002)
    member('ra-cal', 'Cal Openfield', h2, member_level, 36.160002, -86.780002)
    member('ra-ned', "Ned O'Quill", 0, member_level, 36.170003, -86.770003)
    zed = member('ra-zed', 'Zelda Neverset', 0, 0, 36.18, -86.76)  # access never set (0): left to the members-only wall
    cleartext = hashlib.sha256(f'ra-{pat}'.encode()).hexdigest()
    sql(f"INSERT INTO {t('cwmconnect_feed_tokens')} (user_id, token_hash, label, created_at) VALUES ({pat}, '{hashlib.sha256(cleartext.encode()).hexdigest()}', 'ra', UTC_TIMESTAMP())")
    pat_c, root = site_login('ra-pat', PW), site_login(ADMIN_USER, ADMIN_PASS)
    search = 'view=members&filter_search=Quillfeather'

    print('== the members list')
    for who, c, sees in (('Pat', pat_c, False), ('a Super User', root, True)):
        _, body = get(c, 'view=members&filter_search=ra-')
        check(f'{who} {"finds" if sees else "does not find"} Quill in the members list', ('Rowena' in body) == sees)
        _, body = get(c, search)
        check(f'{who} {"finds" if sees else "does not find"} Quill by searching', ('Rowena' in body) == sees)
        _, body = get(c, 'view=members&filter_search=Openfield')
        check(f'{who} finds Bob', 'Bob Openfield' in body)

    print('== a member whose access was never set')
    for who, c in (('Pat', pat_c), ('a Super User', root)):
        _, body = get(c, 'view=members&filter_search=Neverset')
        check(f'{who} finds Zelda, whose access is 0, in the members list', 'Zelda' in body)
        status, _ = get(c, f'view=profile&id={zed}')
        check(f"{who} opens Zelda's profile", status == 200, f'HTTP {status}')

    print('== a bound search')
    _, body = get(pat_c, "view=members&filter_search=O'Quill")
    check("a search with an apostrophe finds Ned O'Quill", 'Ned' in body and 'Rowena' not in body)
    _, body = get(pat_c, 'view=members&filter_search=%25')
    check('a search for a bare % matches nothing, as a literal', 'Openfield' not in body and 'Bob' not in body)
    _, body = get(pat_c, 'view=households&filter_search=Open%25')
    check('a household search for Open% matches no household', 'Openhold' not in body)

    print('== households')
    for who, c, sees in (('Pat', pat_c, False), ('a Super User', root, True)):
        _, body = get(c, 'view=households&filter_search=hold')
        check(f"{who} {'sees' if sees else 'does not see'} Quill's household on the households page", ('Quillhold' in body) == sees)
        check(f'{who} sees the open household', 'Openhold' in body)
        status, body = get(c, f'view=household&id={h1}')
        check(f"{who} {'opens' if sees else 'cannot open'} Quill's household page", (status == 200) == sees and ('Quillfeather' in body) == sees, f'HTTP {status}')
        status, _ = get(c, f'view=household&id={h2}')
        check(f'{who} opens the open household page', status == 200, f'HTTP {status}')

    print('== profiles')
    for who, c, sees in (('Pat', pat_c, False), ('a Super User', root, True)):
        status, body = get(c, f'view=profile&id={quill}')
        check(f"{who} {'opens' if sees else 'cannot open'} Quill's profile", (status == 200) == sees and ('Quillfeather' in body) == sees, f'HTTP {status}')
        status, _ = get(c, f'view=profile&id={bob}')
        check(f"{who} opens Bob's profile", status == 200, f'HTTP {status}')

    print('== the map, the KML feed and the PDF')
    for who, c, sees in (('Pat', pat_c, False), ('a Super User', root, True)):
        get(c, 'view=members&filter_search=')  # the PDF follows the list's search
        _, body = get(c, 'view=members&layout=map')
        names = map_names(body)
        check(f"{who} {'has' if sees else 'has no'} pin for Quill; Bob's pin is there", ('Rowena Quillfeather' in names) == sees and 'Bob Openfield' in names, str(sorted(names))[:120])
        text = pdf_text(c)
        check(f"the PDF for {who} {'lists' if sees else 'leaves out'} Quill, and lists Bob", ('Rowena' in text) == sees and 'Bob' in text)
    _, body = get(None, f'view=members&format=kml&token={cleartext}')
    check("Pat's KML feed leaves out Quill and has Bob", 'Quillfeather' not in body and 'Bob Openfield' in body, body[:100])

    print('== Quill, back at the member level')
    sql(f"UPDATE {t('cwmconnect_details')} SET access = {member_level} WHERE id = {quill}")
    _, body = get(pat_c, search)
    check('Pat then finds her', 'Rowena' in body)
finally:
    sql(f"UPDATE {t('assets')} SET rules = {q(original_rules)} WHERE name = 'com_cwmconnect'")
    cleanup()

print(f'{sum(outcomes)} passed, {len(outcomes) - sum(outcomes)} failed')
sys.exit(0 if all(outcomes) else 1)
