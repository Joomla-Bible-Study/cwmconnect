#!/usr/bin/env python3
"""Live check of who photo.serve and photo.servehousehold hand a photo to.

Pat is a plain member (no map permission), Viv has the map permission, Hal
lives in a household whose adults all opted out of the directory. Checks that:
- a household whose adults all opted out shows its photo only to its own
  members and leadership; another member gets the placeholder;
- a household with a listed adult shows its photo to other members;
- a member's own `access` level, raised above Pat's, holds the photo back from
  Pat but not from Viv, who holds that level;
- a feed token whose owner lacks the map permission is refused with 403, one
  whose owner has it is served;
- a guest with no token is refused;
- every streamed photo carries `X-Content-Type-Options: nosniff`.
Photos are written to the photo cache for the run and removed after, and the
member view level is set to Registered and put back. Planning Center is never
contacted.
Usage: photo_access_e2e.py <site-id>
"""
import hashlib
import os
import subprocess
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
globals().update({k: ns[k] for k in ('sql', 't', 'admin_login', 'site_login', 'admin_save_user', 'user_id', 'Client', 'PW',
                                     'SITE_ID', 'SITE', 'SITE_DIR', 'ADMIN_USER', 'ADMIN_PASS')})
results = []

COMPONENT = "element = 'com_cwmconnect' AND type = 'component'"
USERS = ('pa-pat', 'pa-viv', 'pa-hal')
ALIASES = ('pa-open', 'pa-raised', 'pa-hal', 'pa-adult')
HOUSEHOLDS = ('pa-h-open', 'pa-h-closed')
ROOT = 'media/com_cwmconnect/photos'
FILES = ('pa-open.png', 'pa-raised.png', 'households/pa-h-open.png', 'households/pa-h-closed.png')
VIEWERS = 3  # Author: holds the Special view level, and is given the map permission for the test
TOKENS = ('pa-token-pat', 'pa-token-viv')


def check(label, ok, detail=''):
    results.append(ok)
    print(('  PASS ' if ok else '  FAIL ') + label + (f'  [{detail}]' if detail and not ok else ''), flush=True)


def ctr(*cmd):
    out = subprocess.run(['ddev', 'exec', '--raw', *cmd], cwd=SITE_DIR, capture_output=True, text=True)
    return out.stdout.strip()


def md5_of(path):
    return ctr('md5sum', path).split()[0]


def fetch(c, path):
    try:
        r = c.op.open(urllib.request.Request(SITE + path), timeout=60)
        return r.status, r.headers, r.read()
    except urllib.error.HTTPError as e:
        return e.code, e.headers, e.read()


def jpeg_size(body):
    """The width and height of a JPEG, from its frame header; None for anything else."""
    i = 2
    while body[:2] == b'\xff\xd8' and i + 9 < len(body):
        if body[i] != 0xFF:
            return None
        marker, length = body[i + 1], int.from_bytes(body[i + 2:i + 4], 'big')
        if 0xC0 <= marker <= 0xC3:
            return int.from_bytes(body[i + 7:i + 9], 'big'), int.from_bytes(body[i + 5:i + 7], 'big')
        i += 2 + length
    return None


def household(alias, name, image):
    return int(sql(f"INSERT INTO {t('cwmconnect_familyunit')} (name, alias, description, image, published, access, metakey, metadesc, metadata, "
                   f"params, checked_out_time, modified, created, publish_up, publish_down) VALUES ('{name}', '{alias}', '', '{image}', 1, 0, '', '', "
                   f"'', '{{}}', UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP(), '2099-01-01 00:00:00'); SELECT LAST_INSERT_ID();")[0][0])


def member(alias, name, funit, image='', access=2, display=1, user='NULL'):
    return int(sql(f"INSERT INTO {t('cwmconnect_details')} (name, lname, alias, email_to, image, funitid, user_id, params, sortname1, sortname2, "
                   f"sortname3, created_by_alias, metakey, metadesc, metadata, xreference, lat, lng, attribs, published, access, "
                   f"display_in_directory, is_child, directory_scope, hidden_fields, created, modified) VALUES ('{name}', 'Photoway', '{alias}', "
                   f"'{alias}@example.com', '{image}', {funit}, {user}, '{{}}', '', '', '', '', '', '', '{{}}', '', 0, 0, '', 1, {access}, "
                   f"{display}, 0, 'public', '', UTC_TIMESTAMP(), UTC_TIMESTAMP()); SELECT LAST_INSERT_ID();")[0][0])


def token_for(label, uid):
    clear = os.urandom(32).hex()
    sql(f"INSERT INTO {t('cwmconnect_feed_tokens')} (user_id, token_hash, label, created_at, last_used_at) "
        f"VALUES ({uid}, SHA2('{clear}', 256), '{label}', UTC_TIMESTAMP(), UTC_TIMESTAMP())")
    return clear


def cleanup():
    names = '(' + ', '.join(f"'{u}'" for u in USERS) + ')'
    sql(f"DELETE FROM {t('cwmconnect_feed_tokens')} WHERE label IN ({', '.join(repr(x) for x in TOKENS)}); "
        f"DELETE FROM {t('cwmconnect_details')} WHERE alias IN ({', '.join(repr(a) for a in ALIASES)}); "
        f"DELETE FROM {t('cwmconnect_familyunit')} WHERE alias IN ({', '.join(repr(a) for a in HOUSEHOLDS)}); "
        f"DELETE m FROM {t('user_usergroup_map')} m JOIN {t('users')} u ON u.id = m.user_id WHERE u.username IN {names}; "
        f"DELETE FROM {t('users')} WHERE username IN {names}")
    ctr('bash', '-c', f'cd {ROOT} && rm -f {" ".join(FILES)}')


level = sql(f"SELECT COALESCE(JSON_UNQUOTE(JSON_EXTRACT(params, '$.member_access')), '<none>') FROM {t('extensions')} WHERE {COMPONENT}")[0][0]
original_rules = sql(f"SELECT rules FROM {t('assets')} WHERE name = 'com_cwmconnect'")[0][0]
cleanup()
try:
    sql(f"UPDATE {t('extensions')} SET params = JSON_SET(IF(JSON_VALID(params), params, '{{}}'), '$.member_access', '2') WHERE {COMPONENT}")
    sql(f"UPDATE {t('assets')} SET rules = JSON_SET(rules, '$.\"cwmconnect.directory.map\"', JSON_OBJECT('{VIEWERS}', 1)) WHERE name = 'com_cwmconnect'")
    admin = admin_login()
    for u in USERS:
        admin_save_user(admin, 0, name=u, username=u, email=f'{u}@example.com', password=PW, password2=PW)
    uid = {u: int(user_id(u)) for u in USERS}
    sql(f"INSERT INTO {t('user_usergroup_map')} (user_id, group_id) VALUES ({uid['pa-viv']}, {VIEWERS})")

    # Three distinct pictures, so a response says which file it came from.
    ctr('mkdir', '-p', f'{ROOT}/households')
    for i, f in enumerate(FILES):
        ctr('php', '-r', f'$i = imagecreatetruecolor(20 + {i}, 20); imagepng($i, "{ROOT}/{f}");')
    digest = {f: md5_of(f'{ROOT}/{f}') for f in FILES}
    placeholder = md5_of('media/com_cwmconnect/images/200-photo_not_available.jpg')

    h_open, h_closed = household('pa-h-open', 'Open household', 'pa-h-open.png'), household('pa-h-closed', 'Closed household', 'pa-h-closed.png')
    member('pa-adult', 'Ada Photoway', h_open, display=1)
    member('pa-hal', 'Hal Photoway', h_closed, display=0, user=uid['pa-hal'])
    m_open = member('pa-open', 'Opal Photoway', 0, image='pa-open.png')
    m_raised = member('pa-raised', 'Rae Photoway', 0, image='pa-raised.png', access=3)
    pat, viv, hal = (site_login(u, PW) for u in USERS)
    leader = site_login(ADMIN_USER, ADMIN_PASS)
    hh = lambda hid: f'/index.php?option=com_cwmconnect&task=photo.servehousehold&id={hid}'
    mm = lambda mid, extra='': f'/index.php?option=com_cwmconnect&task=photo.serve&id={mid}{extra}'

    def which(c, path):
        status, headers, body = fetch(c, path)
        got = hashlib.md5(body).hexdigest()
        return status, headers, ('placeholder' if got == placeholder else next((f for f, d in digest.items() if d == got), f'other({len(body)}b)'))

    print(f'== {SITE_ID}: household photos')
    status, headers, got = which(pat, hh(h_closed))
    check('a household whose adults all opted out gives another member the placeholder', status == 200 and got == 'placeholder', f'{status} {got}')
    status, headers, got = which(hal, hh(h_closed))
    check('but its own member gets the photo', got == 'households/pa-h-closed.png', f'{status} {got}')
    status, headers, got = which(leader, hh(h_closed))
    check('and leadership too', got == 'households/pa-h-closed.png', f'{status} {got}')
    status, headers, got = which(pat, hh(h_open))
    check('a household with a listed adult gives other members the photo', got == 'households/pa-h-open.png', f'{status} {got}')
    check('the photo carries nosniff', headers.get('X-Content-Type-Options', '').lower() == 'nosniff', str(headers.get('X-Content-Type-Options')))
    guest_status, _, guest_body = fetch(Client(), hh(h_open))
    check('a guest never gets the photo', hashlib.md5(guest_body).hexdigest() != digest['households/pa-h-open.png'], f'{guest_status}')

    print(f'== {SITE_ID}: a member row\'s own access level')
    status, headers, got = which(pat, mm(m_open))
    check('a plain member photo is served to a member', got == 'pa-open.png', f'{status} {got}')
    check('with nosniff', headers.get('X-Content-Type-Options', '').lower() == 'nosniff')
    status, headers, got = which(pat, mm(m_raised))
    check('a photo whose row access is above the viewer is the placeholder', got == 'placeholder', f'{status} {got}')
    status, headers, got = which(viv, mm(m_raised))
    check('a viewer who holds that level gets it', got == 'pa-raised.png', f'{status} {got}')
    status, headers, got = which(leader, mm(m_raised))
    check('and the administrator does', got == 'pa-raised.png', f'{status} {got}')

    print(f'== {SITE_ID}: feed tokens')
    pat_token, viv_token = token_for(TOKENS[0], uid['pa-pat']), token_for(TOKENS[1], uid['pa-viv'])
    status, headers, got = which(Client(), mm(m_open, f'&token={viv_token}'))
    check("a token whose owner has the map permission gets the photo", status == 200 and got == 'pa-open.png', f'{status} {got}')
    check('with nosniff', headers.get('X-Content-Type-Options', '').lower() == 'nosniff')
    status, _, got = which(Client(), mm(m_open, f'&token={pat_token}'))
    check("a token whose owner lacks the map permission is refused", status == 403 and got != 'pa-open.png', f'{status} {got}')
    sql(f"UPDATE {t('users')} SET block = 1 WHERE id = {uid['pa-viv']}")
    status, _, got = which(Client(), mm(m_open, f'&token={viv_token}'))
    check("a token whose owner is blocked is refused", status == 403 and got != 'pa-open.png', f'{status} {got}')
    sql(f"UPDATE {t('users')} SET block = 0 WHERE id = {uid['pa-viv']}")
    status, _, got = which(Client(), mm(m_open))
    check('no token and no session is refused', status == 403, f'{status} {got}')
    status, _, got = which(Client(), mm(m_raised, f'&token={viv_token}'))
    check("a token is held to the row's access level by its owner's levels", got == 'pa-raised.png', f'{status} {got}')
    print('== the admin members list shows small photos')
    seeded = sql(f"SELECT id FROM {t('cwmconnect_details')} WHERE alias LIKE 'seed-dir-%' AND image LIKE '%.jpg' LIMIT 1")
    if seeded:
        sid = int(seeded[0][0])
        admin_photo = lambda extra: f'/administrator/index.php?option=com_cwmconnect&task=photo.serve&id={sid}{extra}'
        _, _, original = fetch(admin, admin_photo(''))
        status, _, thumb = fetch(admin, admin_photo('&size=thumb'))
        check('the list asks for a 300 x 400 thumbnail, smaller than the photo', status == 200 and jpeg_size(thumb) == (300, 400)
              and len(thumb) < len(original), f'{status} {jpeg_size(thumb)} {len(thumb)}b vs {len(original)}b')
        status, _, medium = fetch(admin, admin_photo('&size=medium'))
        check('the hover size falls back to the photo when the sync made no copy of it', status == 200 and medium == original, f'{status} {len(medium)}b')
        _, _, body = fetch(admin, '/administrator/index.php?option=com_cwmconnect&view=members&filter[search]=' + urllib.parse.quote(f'id:{sid}'))
        body = body.decode('utf-8', 'replace')
        check('... and the list sizes it, with the larger copy only on hover', 'size=thumb' in body and 'width="60"' in body
              and 'cwm-photo-peek-large' in body and 'size=medium' in body and 'loading="lazy"' in body)
    print("== a household's edit form shows its family photo")
    family = sql(f"SELECT id FROM {t('cwmconnect_familyunit')} WHERE alias LIKE 'seed-dir-%' AND image LIKE 'seed-dir-family-%' LIMIT 1")
    if family:
        fid = int(family[0][0])
        _, _, body = fetch(admin, f'/administrator/index.php?option=com_cwmconnect&task=familyunit.edit&id={fid}')
        body = body.decode('utf-8', 'replace')
        check('the form previews the photo through the gated photo task, not the media picker',
              f'task=photo.servehousehold&amp;size=medium&amp;id={fid}' in body and '<joomla-field-media' not in body)
        status, _, picture = fetch(admin, f'/administrator/index.php?option=com_cwmconnect&task=photo.servehousehold&size=medium&id={fid}')
        check('... which streams the whole family photo, at most 800 x 600', status == 200 and jpeg_size(picture) is not None
              and jpeg_size(picture)[0] <= 800 and jpeg_size(picture)[1] <= 600, f'{status} {jpeg_size(picture)}')
        fetch(admin, f'/administrator/index.php?option=com_cwmconnect&task=familyunit.cancel&id={fid}')
        _, _, guest = fetch(Client(), f'/administrator/index.php?option=com_cwmconnect&task=photo.servehousehold&id={fid}')
        check('... and only to a manager', jpeg_size(guest) is None and not guest.startswith(b'\x89PNG'), f'{len(guest)}b')

finally:
    cleanup()
    if level == '<none>':
        sql(f"UPDATE {t('extensions')} SET params = JSON_REMOVE(params, '$.member_access') WHERE {COMPONENT} AND JSON_VALID(params)")
    else:
        sql(f"UPDATE {t('extensions')} SET params = JSON_SET(params, '$.member_access', '{level}') WHERE {COMPONENT}")
    sql(f"UPDATE {t('assets')} SET rules = '{original_rules}' WHERE name = 'com_cwmconnect'")

check('the member view level and permissions are put back',
      sql(f"SELECT COALESCE(JSON_UNQUOTE(JSON_EXTRACT(params, '$.member_access')), '<none>') FROM {t('extensions')} WHERE {COMPONENT}")[0][0] == level
      and sql(f"SELECT rules FROM {t('assets')} WHERE name = 'com_cwmconnect'")[0][0] == original_rules)
print(f'{sum(results)} passed, {len(results) - sum(results)} failed')
sys.exit(0 if all(results) else 1)
