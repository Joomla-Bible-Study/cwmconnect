#!/usr/bin/env python3
"""Live check that a fresh install limits the directory to church members.

The install creates the "Church Members" and "Directory Guests" groups and the
"Church Directory" view level, and points Options at them. Checks the setup,
then that a registered non-member is kept out of the directory and the map, a
Church Members account sees both, and a Directory Guests account (the access
code's group) sees the directory but not the map.
Run it on a site made fresh with `cwm-site-create --role test --package ...`:
an updated site keeps its own access settings, by design.
Usage: fresh_access_e2e.py <site-id>
"""
import json
import sys

src = open(__file__.replace('fresh_access_e2e.py', 'e2e_pairing.py')).read()
exec(src.split('# ---------------------------------------------------------------- run')[0])
SITE_ID = sys.argv[1]
ADMIN_USER = props[f'builder.{SITE_ID}.admin_user'].strip()
ADMIN_PASS = props[f'builder.{SITE_ID}.admin_pass'].strip()
if props.get(f'builder.{SITE_ID}.role', '').strip() != 'test':
    sys.exit(f'{SITE_ID} is not a test site (builder.{SITE_ID}.role=test); refusing to run.')

USERS = ('fa-plain', 'fa-member', 'fa-guest')
DIRECTORY = '/index.php?option=com_cwmconnect&view=members'
outcomes = []


def check(label, ok, detail=''):
    outcomes.append(ok)
    print(('  PASS ' if ok else '  FAIL ') + label + (f'  [{detail}]' if detail else ''), flush=True)


def one(query):
    rows = sql(query)
    return rows[0][0] if rows else None


def cleanup():
    names = '(' + ', '.join(f"'{u}'" for u in USERS) + ')'
    sql(f"DELETE m FROM {t('user_usergroup_map')} m JOIN {t('users')} u ON u.id = m.user_id WHERE u.username IN {names}; "
        f"DELETE FROM {t('users')} WHERE username IN {names}; "
        f"DELETE FROM {t('cwmconnect_details')} WHERE alias = 'fa-map'")


print(f'== {SITE_ID}: what the install set up')
members = one(f"SELECT id FROM {t('usergroups')} WHERE title = 'Church Members' AND parent_id = 2")
guests = one(f"SELECT id FROM {t('usergroups')} WHERE title = 'Directory Guests' AND parent_id = 2")
level = sql(f"SELECT id, rules FROM {t('viewlevels')} WHERE title = 'Church Directory'")
params = json.loads(one(f"SELECT params FROM {t('extensions')} WHERE element = 'com_cwmconnect' AND type = 'component'") or '{}')
rules = json.loads(one(f"SELECT rules FROM {t('assets')} WHERE name = 'com_cwmconnect'") or '{}')
check('the Church Members and Directory Guests groups exist under Registered', members is not None and guests is not None)
check('the Church Directory level holds both groups and the Super Users',
      bool(level) and {int(members or 0), int(guests or 0), 8} <= set(json.loads(level[0][1])), str(level))
check('Options point at them', params.get('member_group') == members and params.get('access_code_group') == guests
      and bool(level) and params.get('member_access') == level[0][0], str(params))
check('Church Members may view the map', str(members) in rules.get('cwmconnect.directory.map', {}), str(rules))
hidden = sql(f"SELECT access FROM {t('menu')} WHERE menutype = 'cwmconnect-hidden' AND published = 1")
check("the directory's menu items use the member level", bool(hidden) and bool(level) and all(r[0] == level[0][0] for r in hidden), str(hidden))
if not (members and guests and level):
    sys.exit(f'{sum(outcomes)} passed, {len(outcomes) - sum(outcomes)} failed')

cleanup()
try:
    admin = admin_login()
    for name in USERS:
        admin_save_user(admin, 0, name=name, username=name, email=f'{name}@example.com', password=PW, password2=PW)
    uid = {name: int(user_id(name)) for name in USERS}
    sql(f"INSERT INTO {t('user_usergroup_map')} (user_id, group_id) VALUES ({uid['fa-member']}, {members}), ({uid['fa-guest']}, {guests})")
    sql(f"INSERT INTO {t('cwmconnect_details')} (name, lname, alias, email_to, address, suburb, params, sortname1, sortname2, sortname3, "
        f"created_by_alias, metakey, metadesc, metadata, xreference, lat, lng, attribs, published, access, display_in_directory, created, modified) "
        f"VALUES ('Fresh Mapper', 'Mapper', 'fa-map', '', '1 Road', 'Town', '{{}}', '', '', '', '', '', '', '{{}}', '', 36.1, -86.8, '', 1, "
        f"{level[0][0]}, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())")

    print('== a registered non-member')
    c = site_login('fa-plain', PW)
    url, status, body = c.get(SITE + DIRECTORY)
    check('is kept out of the directory', 'Fresh Mapper' not in body and status != 200, f'{status} {url}')
    url, status, body = c.get(SITE + DIRECTORY + '&layout=map')
    check('and out of the map', 'Fresh Mapper' not in body and status != 200, f'{status}')

    print('== a Church Members account')
    c = site_login('fa-member', PW)
    url, status, body = c.get(SITE + DIRECTORY)
    check('sees the directory, with the Map button', status == 200 and 'Fresh Mapper' in body and 'layout=map' in body, f'{status}')
    url, status, body = c.get(SITE + DIRECTORY + '&layout=map')
    check('and the map', status == 200 and 'Fresh Mapper' in body, f'{status}')

    print('== a Directory Guests account (the access code)')
    c = site_login('fa-guest', PW)
    url, status, body = c.get(SITE + DIRECTORY)
    check('sees the directory', status == 200 and 'Fresh Mapper' in body, f'{status}')
    url, status, body = c.get(SITE + DIRECTORY + '&layout=map')
    check('but not the map, which only Church Members are given', status == 403, f'{status}')
finally:
    cleanup()

print(f'{sum(outcomes)} passed, {len(outcomes) - sum(outcomes)} failed')
sys.exit(0 if all(outcomes) else 1)
