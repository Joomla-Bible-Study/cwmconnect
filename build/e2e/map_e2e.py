#!/usr/bin/env python3
"""Live check of the member map: who may open it and what its pins show.

Ann and Bob share a household, and Ann keeps its address private; Cal and Cy
share another, open one; Dee hid herself from the directory; Ed has no map
position. Pat is a plain member without the map permission, Viv has it, and
Lea is church leadership (the map permission and "See all member details").
Checks the Map button, the 403, the pins each of them gets, that a directory
search doesn't narrow the map, that a pin's photo and profile addresses reach
the script unescaped, that a guest is sent to log in, and that the map's
scripts and Leaflet's images are served.
Usage: map_e2e.py <site-id>
"""
import json
import re
import sys

src = open(__file__.replace('map_e2e.py', 'e2e_pairing.py')).read()
exec(src.split('# ---------------------------------------------------------------- run')[0])
SITE_ID = sys.argv[1]
ADMIN_USER = props[f'builder.{SITE_ID}.admin_user'].strip()
ADMIN_PASS = props[f'builder.{SITE_ID}.admin_pass'].strip()
if props.get(f'builder.{SITE_ID}.role', '').strip() != 'test':
    sys.exit(f'{SITE_ID} is not a test site (builder.{SITE_ID}.role=test); refusing to run.')

USERS = ('mp-pat', 'mp-viv', 'mp-lea')
ALIASES = ('mp-ann', 'mp-bob', 'mp-cal', 'mp-cy', 'mp-dee', 'mp-ed')
HOUSEHOLDS = ('mp-h1', 'mp-h2')
VIEWERS, LEADERS = 3, 5  # Author and Publisher, given the permissions for the test, then taken back
MAP = '/index.php?option=com_cwmconnect&view=members&layout=map'
LIST = '/index.php?option=com_cwmconnect&view=members'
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


def member(alias, name, funit, street, lat, lng, hidden='', display=1, image=''):
    return int(sql(f"INSERT INTO {t('cwmconnect_details')} (name, lname, alias, email_to, telephone, mobile, address, suburb, state, postcode, "
                   f"image, funitid, hidden_fields, params, sortname1, sortname2, sortname3, created_by_alias, metakey, metadesc, metadata, "
                   f"xreference, lat, lng, attribs, published, access, display_in_directory, created, modified) VALUES ({q(name)}, 'Mapper', {q(alias)}, "
                   f"'{alias}@example.com', '', '', {q(street)}, 'Nashville', 'TN', '37212', {q(image)}, {funit}, {q(hidden)}, '{{}}', "
                   f"'', '', '', '', '', '', '{{}}', '', {lat}, {lng}, '', 1, 2, {display}, UTC_TIMESTAMP(), UTC_TIMESTAMP()); SELECT LAST_INSERT_ID();")[0][0])


def map_options(body):
    """The pins the page hands its script, or None when it hands none."""
    for m in re.finditer(r'<script[^>]*class="joomla-script-options[^"]*"[^>]*>(.*?)</script>', body, re.S):
        opts = json.loads(m.group(1)).get('com_cwmconnect.map')
        if opts is not None:
            return opts
    return None


def names(opts):
    """Each pin's members' names, as a set of sorted tuples, test members only."""
    pins = [tuple(sorted(mb['name'] for mb in pin['members'] if mb['name'].endswith('Mapper'))) for pin in (opts or {}).get('pins', [])]
    return {p for p in pins if p}


def status_of(c, path):
    url, status, _ = c.get(SITE + path)
    return status, url


def cleanup():
    names_ = '(' + ', '.join(q(u) for u in USERS) + ')'
    sql(f"DELETE m FROM {t('user_usergroup_map')} m JOIN {t('users')} u ON u.id = m.user_id WHERE u.username IN {names_}; "
        f"DELETE v FROM {t('cwmconnect_verified_emails')} v JOIN {t('users')} u ON u.id = v.user_id WHERE u.username IN {names_}; "
        f"DELETE FROM {t('users')} WHERE username IN {names_}; "
        f"DELETE FROM {t('cwmconnect_details')} WHERE alias IN ({', '.join(q(a) for a in ALIASES)}); "
        f"DELETE FROM {t('cwmconnect_familyunit')} WHERE alias IN ({', '.join(q(a) for a in HOUSEHOLDS)})")


original_rules = sql(f"SELECT rules FROM {t('assets')} WHERE name = 'com_cwmconnect'")[0][0]
cleanup()
try:
    print(f'== {SITE_ID}: setting up Ann, Bob, Cal, Cy, Dee and Ed; Pat, Viv and Lea')
    admin = admin_login()
    for name in USERS:
        admin_save_user(admin, 0, name=name, username=name, email=f'{name}@example.com', password=PW, password2=PW)
    uid = {name: int(user_id(name)) for name in USERS}
    sql(f"INSERT INTO {t('user_usergroup_map')} (user_id, group_id) VALUES ({uid['mp-viv']}, {VIEWERS}), ({uid['mp-lea']}, {LEADERS})")
    sql(f"UPDATE {t('assets')} SET rules = JSON_SET(rules, '$.\"cwmconnect.directory.map\"', JSON_OBJECT('{VIEWERS}', 1), "
        f"'$.\"cwmconnect.directory.full\"', JSON_OBJECT('{LEADERS}', 1)) WHERE name = 'com_cwmconnect'")
    h1, h2 = household('mp-h1', 'Private household'), household('mp-h2', 'Open household')
    member('mp-ann', 'Ann Mapper', h1, '1 Hidden Way', 36.150001, -86.790001, hidden='address')
    member('mp-bob', 'Bob Mapper', h1, '1 Hidden Way', 36.150001, -86.790001)
    cal = member('mp-cal', 'Cal Mapper', h2, '2 Open Road', 36.160002, -86.780002, image='mp-cal.jpg')
    member('mp-cy', 'Cy Mapper', h2, '2 Open Road', 36.160002, -86.780002)
    member('mp-dee', 'Dee Mapper', 0, '3 Quiet Lane', 36.170003, -86.770003, display=0)
    member('mp-ed', 'Ed Mapper', 0, '4 Nowhere St', 0, 0)
    who = {name: site_login(name, PW) for name in USERS}

    print('== a member without the permission')
    _, _, body = who['mp-pat'].get(SITE + LIST)
    check('the directory has no Map button', 'layout=map' not in body)
    status, _ = status_of(who['mp-pat'], MAP)
    check('the map is refused with 403', status == 403, f'HTTP {status}')

    print('== a member with it')
    _, _, body = who['mp-viv'].get(SITE + LIST)
    check('the directory has a Map button', 'layout=map' in body)
    _, status, body = who['mp-viv'].get(SITE + MAP)
    opts = map_options(body)
    check('the map opens', status == 200 and opts is not None, f'HTTP {status}')
    check('Cal and Cy share one pin; the private household, Dee and Ed have none',
          names(opts) == {('Cal Mapper', 'Cy Mapper')}, str(names(opts)))
    check("the private household's street is nowhere on the page", '1 Hidden Way' not in body)
    check("Dee's street is nowhere on the page", '3 Quiet Lane' not in body)
    pin = next((p for p in opts['pins'] if any(m['name'] == 'Cal Mapper' for m in p['members'])), {}) if opts else {}
    check("the open household's pin carries its address", pin.get('address', '').startswith('2 Open Road'), str(pin.get('address')))
    cal_pin = next((m for m in pin.get('members', []) if m['name'] == 'Cal Mapper'), {})
    check("Cal's photo address names Cal, unescaped, since the script sets it as a property",
          bool(re.search(rf'[?&]id={cal}(&|$)', cal_pin.get('photo', ''))) and '&amp;' not in cal_pin.get('photo', ''), str(cal_pin.get('photo')))
    check("and so does Cal's profile link", re.search(rf'(/profile/|[?&]id=){cal}\b', cal_pin.get('url', '')) is not None
          and '&amp;' not in cal_pin.get('url', ''), str(cal_pin.get('url')))
    check('tiles come from OpenStreetMap, with its attribution',
          opts is not None and opts['tiles'].startswith('https://tile.openstreetmap.org/') and 'OpenStreetMap' in opts['attribution'])

    print('== a search on the directory leaves the map whole')
    who['mp-viv'].get(SITE + LIST + '&filter_search=Cal+Mapper')
    _, _, body = who['mp-viv'].get(SITE + MAP)
    check('Cy is still on the map after searching for Cal', ('Cal Mapper', 'Cy Mapper') in names(map_options(body)), str(names(map_options(body))))

    print('== church leadership')
    _, _, body = who['mp-lea'].get(SITE + MAP)
    got = names(map_options(body))
    check('leadership sees every pin, the private household and Dee included',
          got == {('Ann Mapper', 'Bob Mapper'), ('Cal Mapper', 'Cy Mapper'), ('Dee Mapper',)}, str(got))

    print('== a guest')
    url, status, body = Client().get(SITE + MAP)
    check('a guest is sent to log in, with no pins', ('com_users' in url or '/users/login' in url) and map_options(body) is None, f'{status} {url}')

    print("== the map's files")
    _, _, body = who['mp-viv'].get(SITE + MAP)
    for asset in ('vendor/leaflet/leaflet.js', 'vendor/leaflet/leaflet.css', 'vendor/leaflet.markercluster/leaflet.markercluster.js',
                  'vendor/leaflet.markercluster/MarkerCluster.Default.css', 'js/member-map'):
        check(f'the page loads {asset}', f'media/com_cwmconnect/{asset}' in body)
    for path in ('vendor/leaflet/leaflet.js', 'vendor/leaflet/images/marker-icon.png', 'vendor/leaflet/images/layers.png', 'js/member-map.min.js'):
        status, _ = status_of(Client(), f'/media/com_cwmconnect/{path}')
        check(f'{path} is served', status == 200, f'HTTP {status}')
finally:
    sql(f"UPDATE {t('assets')} SET rules = {q(original_rules)} WHERE name = 'com_cwmconnect'")
    cleanup()

print(f'{sum(outcomes)} passed, {len(outcomes) - sum(outcomes)} failed')
sys.exit(0 if all(outcomes) else 1)
