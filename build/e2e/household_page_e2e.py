#!/usr/bin/env python3
"""Live check of a household's page: the head of the household first (Planning
Center's primary contact), then the other adults, then the children, oldest
first, and each viewer seeing only what the profile rules allow:
- the household's own members and leadership see everyone, children included;
- another member sees the adults, a count of the rest, and no shared address
  when any member hid it;
- a guest is sent to log in;
- a household whose adults are all hidden isn't found by others.

The member view level is set to Registered for the run and put back after.
Usage: household_page_e2e.py <site-id>
"""
import html
import os
import re
import sys

here = os.path.dirname(os.path.abspath(__file__))
SITE_ARG = sys.argv[1]
sys.argv = ['smart_search_e2e.py', SITE_ARG]
ns = {'__file__': os.path.join(here, 'smart_search_e2e.py'), '__name__': 'harness'}
exec(open(ns['__file__']).read().split('plugins = sql(')[0], ns)
if ns['props'].get(f'builder.{SITE_ARG}.role', '').strip() != 'test':
    sys.exit(f'{SITE_ARG} is not a test site (builder.{SITE_ARG}.role=test); refusing to run.')
globals().update({k: ns[k] for k in ('sql', 't', 'admin_login', 'site_login', 'admin_save_user', 'user_id', 'Client', 'PW', 'SITE_ID', 'SITE', 'ADMIN_USER', 'ADMIN_PASS')})
results = []

COMPONENT = "element = 'com_cwmconnect' AND type = 'component'"
USERS = ('hp-e2e-home', 'hp-e2e-other')
STREET = '12 Testwell Lane'


def check(label, ok, detail=''):
    results.append(ok)
    print(('  PASS ' if ok else '  FAIL ') + label + (f'  [{detail}]' if detail and not ok else ''), flush=True)


def household(alias, name, head='NULL'):
    return int(sql(f"INSERT INTO {t('cwmconnect_familyunit')} (name, alias, description, image, published, metakey, metadesc, metadata, params, "
                   f"checked_out_time, modified, created, publish_up, publish_down, pc_primary_contact_id) VALUES ('{name}', '{alias}', '', '', 1, '', '', "
                   f"'', '{{}}', UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP(), '2099-01-01 00:00:00', {head}); SELECT LAST_INSERT_ID();")[0][0])


def member(alias, name, funit, pc, born, child=0, display=1, hidden='', user='NULL'):
    return int(sql(f"INSERT INTO {t('cwmconnect_details')} (name, lname, surname, alias, email_to, telephone, address, params, sortname1, sortname2, "
                   f"sortname3, created_by_alias, metakey, metadesc, metadata, xreference, lat, lng, attribs, published, access, display_in_directory, "
                   f"funitid, pc_person_id, birthdate, is_child, hidden_fields, user_id, created, modified) VALUES ('{name}', 'Testwell', 'Testwell', "
                   f"'{alias}', '', '555-0142', '{STREET}', '{{}}', '', '', '', '', '', '', '{{}}', '', 0, 0, '', 1, 2, {display}, {funit}, {pc}, '{born}', "
                   f"{child}, '{hidden}', {user}, UTC_TIMESTAMP(), UTC_TIMESTAMP()); SELECT LAST_INSERT_ID();")[0][0])


def page(c, hid):
    _, status, body = c.get(SITE + f'/index.php?option=com_cwmconnect&view=household&id={hid}')
    return status, html.unescape(body)


def order(body, names):
    return [n for _, n in sorted((body.find(n), n) for n in names if n in body)]


def cleanup():
    names = '(' + ', '.join(f"'{u}'" for u in USERS) + ')'
    sql(f"DELETE FROM {t('cwmconnect_details')} WHERE alias LIKE 'hp-e2e-%'; DELETE FROM {t('cwmconnect_familyunit')} WHERE alias LIKE 'hp-e2e-%'; "
        f"DELETE m FROM {t('user_usergroup_map')} m JOIN {t('users')} u ON u.id = m.user_id WHERE u.username IN {names}; "
        f"DELETE FROM {t('users')} WHERE username IN {names}")


level = sql(f"SELECT COALESCE(JSON_UNQUOTE(JSON_EXTRACT(params, '$.member_access')), '<none>') FROM {t('extensions')} WHERE {COMPONENT}")[0][0]
cleanup()
try:
    sql(f"UPDATE {t('extensions')} SET params = JSON_SET(IF(JSON_VALID(params), params, '{{}}'), '$.member_access', '2') WHERE {COMPONENT}")
    admin = admin_login()
    for u in USERS:
        admin_save_user(admin, 0, name=u, username=u, email=f'{u}@example.com', password=PW, password2=PW)
    home = household('hp-e2e-home', 'Testwell household', head=991101)
    member('hp-e2e-zed', 'Zed Testwell', home, 991101, '1981-05-05', user=user_id('hp-e2e-home'))
    member('hp-e2e-amy', 'Amy Testwell', home, 991102, '1979-01-01', hidden='address')
    member('hp-e2e-ben', 'Ben Testwell', home, 991103, '2010-06-01', child=1)
    member('hp-e2e-zoe', 'Zoe Testwell', home, 991104, '2012-03-01', child=1)
    closed = household('hp-e2e-closed', 'Closedwell household')
    member('hp-e2e-hid', 'Hidden Closedwell', closed, 991105, '1970-01-01', display=0)
    everyone = ['Zed Testwell', 'Amy Testwell', 'Ben Testwell', 'Zoe Testwell']

    print(f'== {SITE_ID}: a member of the household')
    status, body = page(site_login('hp-e2e-home', PW), home)
    check('sees the head, then the other adult, then the children oldest first', status == 200 and order(body, everyone) == everyone, f'HTTP {status} {order(body, everyone)}')
    check('with no PHP warning or notice', not re.search(r'<b>(Warning|Notice|Deprecated)</b>', body))

    print(f'== {SITE_ID}: a member of another household')
    status, body = page(site_login('hp-e2e-other', PW), home)
    check('sees the adults, head first', status == 200 and order(body, everyone) == ['Zed Testwell', 'Amy Testwell'], f'HTTP {status} {order(body, everyone)}')
    check('and a count of the rest, not the children', '2 other household members' in body)
    check('and no shared address, since one member hid it', STREET not in body)
    status, _ = page(site_login('hp-e2e-other', PW), closed)
    check('a household whose adults are all hidden is not found', status == 404, f'HTTP {status}')

    print(f'== {SITE_ID}: leadership')
    leader = site_login(ADMIN_USER, ADMIN_PASS)
    status, body = page(leader, home)
    check('sees everyone, in household order', status == 200 and order(body, everyone) == everyone, f'HTTP {status} {order(body, everyone)}')
    status, _ = page(leader, closed)
    check('and the closed household', status == 200, f'HTTP {status}')

    print(f'== {SITE_ID}: links and guests')
    _, _, body = leader.get(SITE + '/index.php?option=com_cwmconnect&view=members&filter_search=Testwell')
    links = re.findall(r'href="([^"]*household[^"]*)"', body)
    check('the directory heading links to the household page by number alone', any(re.search(rf'(household/{home}|view=household&amp;id={home})"?$', l) for l in links)
          and not any('testwell' in l.lower() for l in links), str(links[:3]))
    landed, status, _ = Client().get(SITE + f'/index.php?option=com_cwmconnect&view=household&id={home}')
    check('a guest is sent to log in', 'login' in landed, f'HTTP {status} {landed}')
    status, _ = page(leader, 999999)
    check('a household that does not exist is not found', status == 404, f'HTTP {status}')
finally:
    cleanup()
    if level == '<none>':
        sql(f"UPDATE {t('extensions')} SET params = JSON_REMOVE(params, '$.member_access') WHERE {COMPONENT} AND JSON_VALID(params)")
    else:
        sql(f"UPDATE {t('extensions')} SET params = JSON_SET(params, '$.member_access', '{level}') WHERE {COMPONENT}")

check('the member view level is put back', sql(f"SELECT COALESCE(JSON_UNQUOTE(JSON_EXTRACT(params, '$.member_access')), '<none>') FROM {t('extensions')} WHERE {COMPONENT}")[0][0] == level)
print(f'{sum(results)} passed, {len(results) - sum(results)} failed')
sys.exit(0 if all(results) else 1)
