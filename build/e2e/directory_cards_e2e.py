#!/usr/bin/env python3
"""Live check of the directory's household cards. With no search or filter,
the grid shows a card per household, then a card per person in no household:
- a household card opens the household page by number alone, and names the
  household's adults, the head of the household first;
- a card never names a child, nor, to anyone but leadership, an adult who hid
  themselves, and a household whose adults are all hidden has no card;
- the household photo is left off when a member hid their photo;
- the members of an unpublished household get cards of their own;
- people in no household come after the households, each opening their profile;
- a search lists people again, and a page number past the end shows the last.

The member view level is set to Registered for the run and put back after.
Usage: directory_cards_e2e.py <site-id>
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
globals().update({k: ns[k] for k in ('sql', 't', 'admin_login', 'site_login', 'admin_save_user', 'PW', 'SITE_ID', 'SITE', 'ADMIN_USER', 'ADMIN_PASS')})
results = []

COMPONENT = "element = 'com_cwmconnect' AND type = 'component'"
USER = 'dc-e2e-viewer'
HINT = 'Households first, then people not in a household.'


def check(label, ok, detail=''):
    results.append(ok)
    print(('  PASS ' if ok else '  FAIL ') + label + (f'  [{detail}]' if detail and not ok else ''), flush=True)


def household(alias, name, head='NULL', image='', published=1):
    return int(sql(f"INSERT INTO {t('cwmconnect_familyunit')} (name, alias, description, image, published, metakey, metadesc, metadata, params, "
                   f"checked_out_time, modified, created, publish_up, publish_down, pc_primary_contact_id) VALUES ('{name}', '{alias}', '', '{image}', "
                   f"{published}, '', '', '', '{{}}', UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP(), '2099-01-01 00:00:00', {head}); "
                   f"SELECT LAST_INSERT_ID();")[0][0])


def member(alias, name, funit, pc, child=0, display=1, hidden=''):
    return int(sql(f"INSERT INTO {t('cwmconnect_details')} (name, lname, surname, alias, email_to, telephone, address, params, sortname1, sortname2, "
                   f"sortname3, created_by_alias, metakey, metadesc, metadata, xreference, lat, lng, attribs, published, access, display_in_directory, "
                   f"funitid, pc_person_id, is_child, hidden_fields, created, modified) VALUES ('{name}', 'Cardwell', 'Cardwell', '{alias}', '', '', '', "
                   f"'{{}}', '', '', '', '', '', '', '{{}}', '', 0, 0, '', 1, 2, {display}, {funit}, {pc}, {child}, '{hidden}', UTC_TIMESTAMP(), "
                   f"UTC_TIMESTAMP()); SELECT LAST_INSERT_ID();")[0][0])


def directory(c, query='filter_search=&layout_mode=grid&limit=0&limitstart=0'):
    _, status, body = c.get(SITE + '/index.php?option=com_cwmconnect&view=members&' + query)
    return status, html.unescape(body)


def card(body, hid):
    """The household card that opens household hid, or ''."""
    match = re.search(rf'<a class="[^"]*cwmconnect-household-card"\s+href="[^"]*(?:/household/{hid}|view=household&id={hid})"[^>]*>(.*?)</a>', body, re.S)
    return match.group(1) if match else ''


def words(fragment):
    return re.sub(r'\s+', ' ', re.sub(r'<[^>]+>', ' ', fragment)).strip()


def cleanup():
    sql(f"DELETE FROM {t('cwmconnect_details')} WHERE alias LIKE 'dc-e2e-%'; DELETE FROM {t('cwmconnect_familyunit')} WHERE alias LIKE 'dc-e2e-%'; "
        f"DELETE m FROM {t('user_usergroup_map')} m JOIN {t('users')} u ON u.id = m.user_id WHERE u.username = '{USER}'; "
        f"DELETE FROM {t('users')} WHERE username = '{USER}'")


level = sql(f"SELECT COALESCE(JSON_UNQUOTE(JSON_EXTRACT(params, '$.member_access')), '<none>') FROM {t('extensions')} WHERE {COMPONENT}")[0][0]
cleanup()
try:
    sql(f"UPDATE {t('extensions')} SET params = JSON_SET(IF(JSON_VALID(params), params, '{{}}'), '$.member_access', '2') WHERE {COMPONENT}")
    admin_save_user(admin_login(), 0, name=USER, username=USER, email=f'{USER}@example.com', password=PW, password2=PW)

    home = household('dc-e2e-home', 'Cardwell household', head=992102, image='dc-e2e-family.jpg')
    member('dc-e2e-amy', 'Amy Cardwell', home, 992101)
    member('dc-e2e-zed', 'Zed Cardwell', home, 992102)
    member('dc-e2e-kit', 'Kit Cardwell', home, 992103, child=1)
    member('dc-e2e-hal', 'Hal Cardwell', home, 992104, display=0)
    shy = household('dc-e2e-shy', 'Shywell household', image='dc-e2e-shy.jpg')
    member('dc-e2e-sue', 'Sue Shywell', shy, 992105, hidden='photo')
    closed = household('dc-e2e-closed', 'Closedwell household')
    member('dc-e2e-cal', 'Cal Closedwell', closed, 992106, display=0)
    gone = household('dc-e2e-gone', 'Gonewell household', published=0)
    member('dc-e2e-gus', 'Gus Gonewell', gone, 992107)
    solo = member('dc-e2e-sol', 'Sol Cardwell', 0, 992108)

    print(f'== {SITE_ID}: a member, with nothing searched')
    viewer = site_login(USER, PW)
    status, body = directory(viewer)
    home_card = words(card(body, home))
    check('the grid shows household cards, and says so', status == 200 and HINT in body, f'HTTP {status}')
    check("the household's card opens its page by number alone", home_card != '', 'no card for the household')
    check('and names the head of the household first, then the other adult', 'Zed Cardwell Amy Cardwell' in home_card, home_card)
    check('but never the child', 'Kit Cardwell' not in body)
    check('nor the adult who hid themselves', 'Hal Cardwell' not in body)
    check('a household whose adults are all hidden has no card', card(body, closed) == '' and 'Closedwell' not in body)
    check('the household photo is shown', f'servehousehold&id={home}' in body, str(re.findall(r'<img[^>]*src="([^"]*)"', card(body, home))))
    check('but not when a member hid their photo', card(body, shy) != '' and f'servehousehold&id={shy}' not in body)
    check("an unpublished household's member gets a card of their own", card(body, gone) == '' and 'Gus Gonewell' in body
          and not re.search(rf'household/{gone}\b|view=household&id={gone}\b', body))
    tail = body[body.find('Not in a household'):] if 'Not in a household' in body else ''
    check('people in no household come after the households, each opening their profile',
          bool(tail) and 'Sol Cardwell' in tail and re.search(rf'/profile/{solo}"|view=profile&id={solo}"', tail) is not None
          and 'cwmconnect-household-card' not in tail)
    links = re.findall(r'href="([^"]*household/\d+[^"]*)"', body)
    check('no household link carries more than the number', links != [] and not [l for l in links if not re.search(r'household/\d+$', l)], str(links[:3]))
    check('no PHP warning or notice', not re.search(r'<b>(Warning|Notice|Deprecated)</b>', body))

    print(f'== {SITE_ID}: leadership')
    status, body = directory(site_login(ADMIN_USER, ADMIN_PASS))
    check('sees the adult who hid themselves on the card', 'Hal Cardwell' in words(card(body, home)), words(card(body, home)))
    check('and the household whose adults are all hidden', card(body, closed) != '')
    check('and every household photo', f'servehousehold&id={shy}' in body)

    print(f'== {SITE_ID}: searching and paging')
    status, body = directory(viewer, 'filter_search=Cardwell&layout_mode=grid')
    check('a search lists people, not household cards', status == 200 and HINT not in body and 'cwmconnect-household-card' not in body
          and 'Amy Cardwell' in body)
    status, body = directory(viewer, 'filter_search=&layout_mode=grid&limit=5&limitstart=100000')
    check('clearing the search brings the cards back, and a page past the end shows the last page',
          status == 200 and HINT in body and len(re.findall(r'cwm-member-card', body)) > 0)
finally:
    cleanup()
    if level == '<none>':
        sql(f"UPDATE {t('extensions')} SET params = JSON_REMOVE(params, '$.member_access') WHERE {COMPONENT} AND JSON_VALID(params)")
    else:
        sql(f"UPDATE {t('extensions')} SET params = JSON_SET(params, '$.member_access', '{level}') WHERE {COMPONENT}")

check('the member view level is put back', sql(f"SELECT COALESCE(JSON_UNQUOTE(JSON_EXTRACT(params, '$.member_access')), '<none>') FROM {t('extensions')} WHERE {COMPONENT}")[0][0] == level)
check('the test households and members are gone', sql(f"SELECT COUNT(*) FROM {t('cwmconnect_details')} WHERE alias LIKE 'dc-e2e-%'")[0][0] == '0')
print(f'{sum(results)} passed, {len(results) - sum(results)} failed')
sys.exit(0 if all(results) else 1)
