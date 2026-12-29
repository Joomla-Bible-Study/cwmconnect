#!/usr/bin/env python3
"""Live check of the directory's household cards. With no search or filter,
the grid shows a card per household, then a card per person in no household:
- a household card opens the household page by number alone, and names the
  household's adults, the head of the household first;
- a card never names a child, nor, to anyone but leadership, an adult who hid
  themselves, and a household whose adults are all hidden has no card;
- the household photo is kept whole, never cropped, and is left off when a
  member hid their photo;
- a household with no family photo the viewer may see shows its adults' own
  photos instead, head first, never a child's nor one an adult hid;
- the members of an unpublished household get cards of their own;
- people in no household come after the households, each opening their profile;
- a search lists people again, and a page number past the end shows the last;
- a page shows 24 cards unless the visitor picks another size, kept as they
  move between pages, and a size that isn't a choice falls back to 24.

The member view level is set to Registered for the run and put back after.
Usage: directory_cards_e2e.py <site-id>
"""
import html
import os
import re
import struct
import subprocess
import sys

here = os.path.dirname(os.path.abspath(__file__))
SITE_ARG = sys.argv[1]
sys.argv = ['smart_search_e2e.py', SITE_ARG]
ns = {'__file__': os.path.join(here, 'smart_search_e2e.py'), '__name__': 'harness'}
exec(open(ns['__file__']).read().split('plugins = sql(')[0], ns)
if ns['props'].get(f'builder.{SITE_ARG}.role', '').strip() != 'test':
    sys.exit(f'{SITE_ARG} is not a test site (builder.{SITE_ARG}.role=test); refusing to run.')
globals().update({k: ns[k] for k in ('sql', 't', 'admin_login', 'site_login', 'admin_save_user', 'PW', 'SITE_ID', 'SITE', 'SITE_DIR', 'ADMIN_USER', 'ADMIN_PASS')})
results = []

COMPONENT = "element = 'com_cwmconnect' AND type = 'component'"
USER = 'dc-e2e-viewer'
HINT = 'Households first, then people not in a household.'
FAMILY_DIR = os.path.join(SITE_DIR, 'media/com_cwmconnect/photos/households')


def check(label, ok, detail=''):
    results.append(ok)
    print(('  PASS ' if ok else '  FAIL ') + label + (f'  [{detail}]' if detail and not ok else ''), flush=True)


def household(alias, name, head='NULL', image='', published=1):
    return int(sql(f"INSERT INTO {t('cwmconnect_familyunit')} (name, alias, description, image, published, metakey, metadesc, metadata, params, "
                   f"checked_out_time, modified, created, publish_up, publish_down, pc_primary_contact_id) VALUES ('{name}', '{alias}', '', '{image}', "
                   f"{published}, '', '', '', '{{}}', UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP(), '2099-01-01 00:00:00', {head}); "
                   f"SELECT LAST_INSERT_ID();")[0][0])


def member(alias, name, funit, pc, child=0, display=1, hidden='', image=''):
    return int(sql(f"INSERT INTO {t('cwmconnect_details')} (name, lname, surname, alias, email_to, telephone, address, image, params, sortname1, sortname2, "
                   f"sortname3, created_by_alias, metakey, metadesc, metadata, xreference, lat, lng, attribs, published, access, display_in_directory, "
                   f"funitid, pc_person_id, is_child, hidden_fields, created, modified) VALUES ('{name}', 'Cardwell', 'Cardwell', '{alias}', '', '', '', '{image}', "
                   f"'{{}}', '', '', '', '', '', '', '{{}}', '', 0, 0, '', 1, 2, {display}, {funit}, {pc}, {child}, '{hidden}', UTC_TIMESTAMP(), "
                   f"UTC_TIMESTAMP()); SELECT LAST_INSERT_ID();")[0][0])


def directory(c, query='filter_search=&layout_mode=grid&per_page=0&limitstart=0'):
    _, status, body = c.get(SITE + '/index.php?option=com_cwmconnect&view=members&' + query)
    return status, html.unescape(body)


def card(body, hid):
    """The household card that opens household hid, or ''."""
    match = re.search(rf'<a class="[^"]*cwmconnect-household-card"\s+href="[^"]*(?:/household/{hid}|view=household&id={hid})"[^>]*>(.*?)</a>', body, re.S)
    return match.group(1) if match else ''


def sync_files():
    """Wait for the files the test site and this machine wrote to reach each other (DDEV's Mutagen)."""
    subprocess.run(['ddev', 'mutagen', 'sync'], cwd=SITE_DIR, capture_output=True)


def mosaic(fragment):
    """The members whose photos a card shows in place of a family photo, in order."""
    if 'cwmconnect-household-mosaic' not in fragment:
        return []
    return list(dict.fromkeys(int(i) for i in re.findall(r'task=photo\.serve&id=(\d+)', fragment.split('cwmconnect-household-mosaic', 1)[1])))


def jpeg_size(path):
    """A JPEG file's (width, height), or None."""
    try:
        data = open(path, 'rb').read()
    except OSError:
        return None
    i = 2
    while i + 9 < len(data):
        marker, length = data[i + 1], struct.unpack('>H', data[i + 2:i + 4])[0]
        if marker in (0xC0, 0xC1, 0xC2):
            height, width = struct.unpack('>HH', data[i + 5:i + 9])
            return width, height
        i += 2 + length
    return None


def words(fragment):
    return re.sub(r'\s+', ' ', re.sub(r'<[^>]+>', ' ', fragment)).strip()


def cleanup():
    sync_files()
    for folder in (FAMILY_DIR, os.path.join(FAMILY_DIR, 'web')):
        for name in os.listdir(folder) if os.path.isdir(folder) else []:
            if name.startswith('dc-e2e-'):
                os.remove(os.path.join(folder, name))
    sync_files()
    sql(f"DELETE FROM {t('cwmconnect_details')} WHERE alias LIKE 'dc-e2e-%'; DELETE FROM {t('cwmconnect_familyunit')} WHERE alias LIKE 'dc-e2e-%'; "
        f"DELETE m FROM {t('user_usergroup_map')} m JOIN {t('users')} u ON u.id = m.user_id WHERE u.username = '{USER}'; "
        f"DELETE FROM {t('users')} WHERE username = '{USER}'")


level = sql(f"SELECT COALESCE(JSON_UNQUOTE(JSON_EXTRACT(params, '$.member_access')), '<none>') FROM {t('extensions')} WHERE {COMPONENT}")[0][0]
original_rules = sql(f"SELECT rules FROM {t('assets')} WHERE name = 'com_cwmconnect'")[0][0]
cleanup()
try:
    sql(f"UPDATE {t('assets')} SET rules = JSON_SET(rules, '$.\"cwmconnect.directory.map\"', JSON_OBJECT('2', 1)) WHERE name = 'com_cwmconnect'")
    sql(f"UPDATE {t('extensions')} SET params = JSON_SET(IF(JSON_VALID(params), params, '{{}}'), '$.member_access', '2') WHERE {COMPONENT}")
    admin_save_user(admin_login(), 0, name=USER, username=USER, email=f'{USER}@example.com', password=PW, password2=PW)

    # A 4:3 family photo, which a 3:4 crop would cut down to its middle.
    os.makedirs(FAMILY_DIR, exist_ok=True)
    subprocess.run(['php', '-r', f"$i = imagecreatetruecolor(1000, 750); imagejpeg($i, '{FAMILY_DIR}/dc-e2e-family.jpg');"], check=True)
    sync_files()
    home = household('dc-e2e-home', 'Cardwell household', head=992102, image='dc-e2e-family.jpg')
    member('dc-e2e-amy', 'Amy Cardwell', home, 992101, image='dc-e2e-amy.jpg')
    member('dc-e2e-zed', 'Zed Cardwell', home, 992102, image='dc-e2e-zed.jpg')
    member('dc-e2e-kit', 'Kit Cardwell', home, 992103, child=1)
    member('dc-e2e-hal', 'Hal Cardwell', home, 992104, display=0)
    shy = household('dc-e2e-shy', 'Shywell household', image='dc-e2e-shy.jpg')
    member('dc-e2e-sue', 'Sue Shywell', shy, 992105, hidden='photo', image='dc-e2e-sue.jpg')
    sid = member('dc-e2e-sid', 'Sid Shywell', shy, 992109, image='dc-e2e-sid.jpg')
    mos = household('dc-e2e-mos', 'Moswell household', head=992111)
    ann = member('dc-e2e-ann', 'Ann Moswell', mos, 992110, image='dc-e2e-ann.jpg')
    mo = member('dc-e2e-mo', 'Mo Moswell', mos, 992111, image='dc-e2e-mo.jpg')
    kid = member('dc-e2e-kid', 'Kid Moswell', mos, 992112, child=1, image='dc-e2e-kid.jpg')
    pip = member('dc-e2e-pip', 'Pip Moswell', mos, 992113, hidden='photo', image='dc-e2e-pip.jpg')
    closed = household('dc-e2e-closed', 'Closedwell household')
    member('dc-e2e-cal', 'Cal Closedwell', closed, 992106, display=0)
    gone = household('dc-e2e-gone', 'Gonewell household', published=0)
    member('dc-e2e-gus', 'Gus Gonewell', gone, 992107)
    solo = member('dc-e2e-sol', 'Sol Cardwell', 0, 992108)
    # Enough people for more than one page of 24.
    for i in range(30):
        member(f'dc-e2e-page-{i:02d}', f'Page Person {i:02d}', 0, 993000 + i)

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
    check('whole, fitted into its frame, not cut to fill it', 'object-fit-contain' in card(body, home) and mosaic(card(body, home)) == [])
    _, status, _ = viewer.get(SITE + f'/index.php?option=com_cwmconnect&task=photo.servehousehold&id={home}&size=thumb')
    sync_files()
    size = jpeg_size(os.path.join(FAMILY_DIR, 'web', 'dc-e2e-family-thumb-whole.jpg'))
    check('the photo served is the whole 4:3 picture', status == 200 and size == (400, 300), f'HTTP {status}, {size}')
    check('but not when a member hid their photo', card(body, shy) != '' and f'servehousehold&id={shy}' not in body)
    check('whose card shows the other adult instead', mosaic(card(body, shy)) == [sid], str(mosaic(card(body, shy))))
    check("a household with no family photo shows its adults' photos, the head first", mosaic(card(body, mos)) == [mo, ann],
          str(mosaic(card(body, mos))))
    check("but never a child's, nor one an adult hid", kid not in mosaic(card(body, mos)) and pip not in mosaic(card(body, mos))
          and f'task=photo.serve&id={pip}&' not in body and f'task=photo.serve&id={kid}&' not in body)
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
    check('and every household photo', f'servehousehold&id={shy}' in body and mosaic(card(body, shy)) == [])
    check('and the photo an adult hid', mosaic(card(body, mos)) == [mo, ann, pip], str(mosaic(card(body, mos))))

    print(f'== {SITE_ID}: searching and paging')
    status, body = directory(viewer, 'filter_search=Cardwell&layout_mode=grid')
    check('a search lists people, not household cards', status == 200 and HINT not in body and 'cwmconnect-household-card' not in body
          and 'Amy Cardwell' in body)
    status, body = directory(viewer, 'filter_search=&layout_mode=grid&per_page=12&limitstart=100000')
    check('clearing the search brings the cards back, and a page past the end shows the last page',
          status == 200 and HINT in body and 0 < len(re.findall(r'cwm-member-card', body)) <= 12)

    print(f'== {SITE_ID}: how many to a page')
    total = len(re.findall(r'cwm-member-card', directory(viewer)[1]))
    fresh = site_login(USER, PW)
    status, body = directory(fresh, 'filter_search=&layout_mode=grid')
    cards = len(re.findall(r'cwm-member-card', body))
    check('a page shows 24 cards to start with', total > 24 and cards == 24, f'{cards} of {total}')
    check('the page offers 12, 24, 48, 96 or all, with 24 picked',
          re.search(r'<select name="per_page"[^>]*>.*?</select>', body, re.S) is not None
          and re.findall(r'<option value="(\d+)"', re.search(r'<select name="per_page"[^>]*>(.*?)</select>', body, re.S).group(1)) == ['12', '24', '48', '96', '0']
          and re.search(r'<option value="24" selected', body) is not None)
    search_form = re.search(r'<form[^>]*id="cwm-directory-filter"[^>]*>(.*?)</form>', body, re.S)
    check('the search has its own form, with no other form inside it',
          search_form is not None and '<form' not in search_form.group(1) and 'name="filter_search"' in search_form.group(1))
    check('the layout switch and page size belong to that form',
          len(re.findall(r'<button type="submit" form="cwm-directory-filter" name="layout_mode"', body)) == 2
          and re.search(r'<select name="per_page"[^>]*form="cwm-directory-filter"', body) is not None)
    check('the map feed sits in the More menu, in its own form',
          re.search(r'class="dropdown-menu[^"]*"[^>]*>\s*<form action="[^"]*task=members\.kmlFeed[^"]*" method="post">', body) is not None
          and re.search(r'bootstrap/js/dropdown(\.min)?\.js', body) is not None)
    check('and links to the next page', re.search(r'[?&](?:limit)?start=24\b', body) is not None,
          str(re.findall(r'href="([^"]*start[^"]*)"', body)[:4]))
    _, body = directory(fresh, 'per_page=12&limitstart=0')
    check('picking 12 shows 12', len(re.findall(r'cwm-member-card', body)) == 12)
    _, body = directory(fresh, 'limitstart=12')
    check('and the next page keeps 12', len(re.findall(r'cwm-member-card', body)) == min(12, total - 12)
          and re.search(r'<option value="12" selected', body) is not None)
    _, body = directory(fresh, 'per_page=0&limitstart=0')
    check('picking all shows every card', len(re.findall(r'cwm-member-card', body)) == total)
    _, body = directory(fresh, 'per_page=5&limitstart=0')
    check("a size that isn't a choice shows 24", len(re.findall(r'cwm-member-card', body)) == 24)
finally:
    sql(f"UPDATE {t('assets')} SET rules = '" + original_rules.replace("\\", "\\\\").replace("'", "\\'") + "' WHERE name = 'com_cwmconnect'")
    cleanup()
    if level == '<none>':
        sql(f"UPDATE {t('extensions')} SET params = JSON_REMOVE(params, '$.member_access') WHERE {COMPONENT} AND JSON_VALID(params)")
    else:
        sql(f"UPDATE {t('extensions')} SET params = JSON_SET(params, '$.member_access', '{level}') WHERE {COMPONENT}")

check('the member view level is put back', sql(f"SELECT COALESCE(JSON_UNQUOTE(JSON_EXTRACT(params, '$.member_access')), '<none>') FROM {t('extensions')} WHERE {COMPONENT}")[0][0] == level)
check('the test households and members are gone', sql(f"SELECT COUNT(*) FROM {t('cwmconnect_details')} WHERE alias LIKE 'dc-e2e-%'")[0][0] == '0')
check('and so are the test photos', not [n for d in (FAMILY_DIR, os.path.join(FAMILY_DIR, 'web')) if os.path.isdir(d) for n in os.listdir(d) if n.startswith('dc-e2e-')])
print(f'{sum(results)} passed, {len(results) - sum(results)} failed')
sys.exit(0 if all(results) else 1)
