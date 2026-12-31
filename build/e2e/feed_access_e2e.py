#!/usr/bin/env python3
"""Live check of who may use the live map feeds and the KML download.

Viv has the map permission, Pat is a plain member without it, and Blk has the
permission but is blocked partway through. Checks that a feed token works for
Viv and not for Pat, that the session KML and the feed-making tasks follow the
same permission, that the feed forms are offered only to who may use them, that
a feed stops when its owner is blocked (even before the account's save runs the
revoke) and is revoked when an administrator blocks it, that the KML leaves out
the free-text "children" column, and that feed replies are never cached.
Usage: feed_access_e2e.py <site-id>
"""
import hashlib
import re
import sys
import urllib.error
import urllib.request

src = open(__file__.replace('feed_access_e2e.py', 'e2e_pairing.py')).read()
exec(src.split('# ---------------------------------------------------------------- run')[0])
SITE_ID = sys.argv[1]
ADMIN_USER = props[f'builder.{SITE_ID}.admin_user'].strip()
ADMIN_PASS = props[f'builder.{SITE_ID}.admin_pass'].strip()
if props.get(f'builder.{SITE_ID}.role', '').strip() != 'test':
    sys.exit(f'{SITE_ID} is not a test site (builder.{SITE_ID}.role=test); refusing to run.')

USERS = ('fa-pat', 'fa-viv', 'fa-blk')
ALIASES = ('fa-pat', 'fa-viv', 'fa-blk', 'fa-kid')
TOKENS = {name: f'fa-secret-{name}-0123456789abcdef' for name in USERS}
VIEWERS = 3  # Author, given the map permission for the test, then taken back
KML = '/index.php?option=com_cwmconnect&view=members&format=kml'
LIST = '/index.php?option=com_cwmconnect&view=members'
PORTAL = '/index.php?option=com_cwmconnect&view=myprofile'
outcomes = []


def check(label, ok, detail=''):
    outcomes.append(ok)
    print(('  PASS ' if ok else '  FAIL ') + label + (f'  [{detail}]' if detail else ''), flush=True)


def q(value):
    return "'" + str(value).replace("\\", "\\\\").replace("'", "\\'") + "'"


def member(alias, name, user=None, children=''):
    return int(sql(f"INSERT INTO {t('cwmconnect_details')} (name, lname, alias, email_to, telephone, mobile, address, suburb, state, postcode, "
                   f"image, funitid, hidden_fields, params, sortname1, sortname2, sortname3, created_by_alias, metakey, metadesc, metadata, "
                   f"xreference, lat, lng, attribs, published, access, display_in_directory, children, user_id, created, modified) VALUES "
                   f"({q(name)}, 'Feeder', {q(alias)}, '{alias}@example.com', '', '', '5 Feed Road', 'Nashville', 'TN', '37212', '', 0, '', '{{}}', "
                   f"'', '', '', '', '', '', '{{}}', '', 36.15, -86.79, '', 1, 2, 1, {q(children)}, {user or 'NULL'}, UTC_TIMESTAMP(), UTC_TIMESTAMP()); "
                   f"SELECT LAST_INSERT_ID();")[0][0])


def fetch(path, cookie_client=None):
    """(status, headers, body) of a GET, with the token or session of the client."""
    if cookie_client is None:
        req = urllib.request.Request(SITE + path, headers={'User-Agent': 'cwmconnect-e2e'})
        op = urllib.request.build_opener()
    else:
        req = urllib.request.Request(SITE + path)
        op = cookie_client.op
    try:
        r = op.open(req)
        return r.status, r.headers, r.read().decode('utf-8', 'replace')
    except urllib.error.HTTPError as e:
        return e.code, e.headers, e.read().decode('utf-8', 'replace')


def feed_rows(uid, where='1=1'):
    return int(sql(f"SELECT COUNT(*) FROM {t('cwmconnect_feed_tokens')} WHERE user_id = {uid} AND {where}")[0][0])


def cleanup():
    names_ = '(' + ', '.join(q(u) for u in USERS) + ')'
    sql(f"DELETE ft FROM {t('cwmconnect_feed_tokens')} ft JOIN {t('users')} u ON u.id = ft.user_id WHERE u.username IN {names_}; "
        f"DELETE m FROM {t('user_usergroup_map')} m JOIN {t('users')} u ON u.id = m.user_id WHERE u.username IN {names_}; "
        f"DELETE v FROM {t('cwmconnect_verified_emails')} v JOIN {t('users')} u ON u.id = v.user_id WHERE u.username IN {names_}; "
        f"DELETE FROM {t('cwmconnect_details')} WHERE alias IN ({', '.join(q(a) for a in ALIASES)}); "
        f"DELETE FROM {t('users')} WHERE username IN {names_}")


original_rules = sql(f"SELECT rules FROM {t('assets')} WHERE name = 'com_cwmconnect'")[0][0]
cleanup()
try:
    print(f'== {SITE_ID}: setting up Pat, Viv and Blk')
    admin = admin_login()
    for name in USERS:
        admin_save_user(admin, 0, name=name, username=name, email=f'{name}@example.com', password=PW, password2=PW)
    uid = {name: int(user_id(name)) for name in USERS}
    sql(f"INSERT INTO {t('user_usergroup_map')} (user_id, group_id) VALUES ({uid['fa-viv']}, {VIEWERS}), ({uid['fa-blk']}, {VIEWERS})")
    sql(f"UPDATE {t('assets')} SET rules = JSON_SET(rules, '$.\"cwmconnect.directory.map\"', JSON_OBJECT('{VIEWERS}', 1)) WHERE name = 'com_cwmconnect'")
    for name in USERS:
        member(name, f'{name} Feeder', user=uid[name])
    member('fa-kid', 'Kid Feeder', children='Zebediah-and-Zorbulon')
    for name in USERS:
        sql(f"INSERT INTO {t('cwmconnect_feed_tokens')} (user_id, token_hash, label, created_at, last_used_at) VALUES "
            f"({uid[name]}, '{hashlib.sha256(TOKENS[name].encode()).hexdigest()}', 'fa-feed', UTC_TIMESTAMP(), UTC_TIMESTAMP())")
    who = {name: site_login(name, PW) for name in USERS}

    print('== a feed token: owner with the map permission')
    status, headers, body = fetch(f"{KML}&token={TOKENS['fa-viv']}")
    check('the KML is served', status == 200 and '<kml' in body, f'HTTP {status}')
    check('it lists the test members', 'Kid Feeder' in body)
    check('a balloon names the member once, without the surname doubled', '<name>Kid Feeder</name>' in body and 'Feeder Feeder' not in body)
    check('the free-text children column is not in it', 'Zebediah-and-Zorbulon' not in body)
    check('the reply is never cached', 'no-store' in (headers.get('Cache-Control') or ''), str(headers.get('Cache-Control')))
    status, headers, body = fetch(f"{KML}&networklink=1&token={TOKENS['fa-viv']}")
    check('the NetworkLink wrapper is served and never cached', status == 200 and 'NetworkLink' in body
          and 'no-store' in (headers.get('Cache-Control') or ''), f"HTTP {status} {headers.get('Cache-Control')}")

    print('== a feed token: owner without the map permission')
    status, _, body = fetch(f"{KML}&token={TOKENS['fa-pat']}")
    check('the KML is refused with 403', status == 403 and '<kml' not in body, f'HTTP {status}')

    print('== the session KML')
    status, _, body = fetch(KML, who['fa-pat'])
    check('without the permission it is refused with 403', status == 403 and '<kml' not in body, f'HTTP {status}')
    status, _, body = fetch(KML, who['fa-viv'])
    check('with the permission it is served', status == 200 and '<kml' in body, f'HTTP {status}')

    print('== the feed forms')
    _, _, pat_list = who['fa-pat'].get(SITE + LIST)
    _, _, viv_list = who['fa-viv'].get(SITE + LIST)
    check('the directory offers no feed form without the permission', 'members.kmlFeed' not in pat_list)
    check('the directory offers it with the permission', 'members.kmlFeed' in viv_list)
    _, _, pat_portal = who['fa-pat'].get(SITE + PORTAL)
    _, _, viv_portal = who['fa-viv'].get(SITE + PORTAL)
    check('My Profile has no feeds card without the permission', 'createKmlFeed' not in pat_portal)
    check('My Profile has it with the permission', 'createKmlFeed' in viv_portal)
    check('the feeds card spans the page, not a narrow side column', 'createKmlFeed' in viv_portal and 'col-lg-4' not in viv_portal)

    print('== making a feed')
    token = form_token(pat_list) or form_token(pat_portal)
    before = feed_rows(uid['fa-pat'])
    _, status, body = who['fa-pat'].post(SITE + '/index.php?option=com_cwmconnect&task=members.kmlFeed', [['feed_label', 'x'], (token, '1')])
    check('members.kmlFeed without the permission makes no feed and sends no KML', feed_rows(uid['fa-pat']) == before and '<kml' not in body, f'HTTP {status}')
    _, status, body = who['fa-pat'].post(SITE + '/index.php?option=com_cwmconnect&task=myprofile.createKmlFeed', [['feed_label', 'x'], (token, '1')])
    check('myprofile.createKmlFeed without the permission makes no feed', feed_rows(uid['fa-pat']) == before, f'HTTP {status}')
    f = who['fa-viv'].form(SITE + LIST, lambda f: 'members.kmlFeed' in f.action)
    before = feed_rows(uid['fa-viv'])
    _, status, body = who['fa-viv'].submit(f)
    check('members.kmlFeed with the permission makes a feed and sends its KML', feed_rows(uid['fa-viv']) == before + 1 and '<kml' in body, f'HTTP {status}')
    f = who['fa-viv'].form(SITE + PORTAL, lambda f: 'myprofile.createKmlFeed' in f.action)
    _, status, body = who['fa-viv'].submit(f)
    check('myprofile.createKmlFeed with the permission makes a feed', feed_rows(uid['fa-viv']) == before + 2, f'HTTP {status} {messages(body)}')

    print('== an owner who is blocked')
    status, _, _ = fetch(f"{KML}&token={TOKENS['fa-blk']}")
    check('before it, the feed works', status == 200, f'HTTP {status}')
    sql(f"UPDATE {t('users')} SET block = 1 WHERE id = {uid['fa-blk']}")
    status, _, body = fetch(f"{KML}&token={TOKENS['fa-blk']}")
    check('blocked behind the plugin\'s back, the feed is refused at once', status == 403 and '<kml' not in body, f'HTTP {status}')
    sql(f"UPDATE {t('users')} SET block = 0 WHERE id = {uid['fa-blk']}")
    status, _, _ = fetch(f"{KML}&token={TOKENS['fa-blk']}")
    check('unblocked the same way, it works again', status == 200, f'HTTP {status}')
    msgs = admin_save_user(admin, uid['fa-blk'], block='1')
    check('an administrator blocks the account', user_row(uid['fa-blk'])[1] == '1', str(msgs))
    check('its feeds are revoked', feed_rows(uid['fa-blk'], 'revoked_at IS NULL') == 0)
    admin_save_user(admin, uid['fa-blk'], block='0')
    status, _, _ = fetch(f"{KML}&token={TOKENS['fa-blk']}")
    check('unblocking does not bring a revoked feed back', status == 403, f'HTTP {status}')
finally:
    sql(f"UPDATE {t('assets')} SET rules = {q(original_rules)} WHERE name = 'com_cwmconnect'")
    cleanup()

print(f'{sum(outcomes)} passed, {len(outcomes) - sum(outcomes)} failed')
sys.exit(0 if all(outcomes) else 1)
