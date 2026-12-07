#!/usr/bin/env python3
"""Birthdate/anniversary round trips through every save path on a non-UTC site.

Usage: tz_roundtrip.py <site-id>   (set the site's offset first, e.g. America/Chicago)
"""
import sys

src = open(__file__.replace('tz_roundtrip.py', 'e2e_pairing.py')).read()
exec(src.split('# ---------------------------------------------------------------- run')[0])
SITE_ID = sys.argv[1]
props = dict(line.split('=', 1) for line in open(PROPS).read().splitlines() if '=' in line and not line.startswith('#'))
SITE = props[f'builder.{SITE_ID}.url'].strip().replace('https://', 'http://')
SITE_DIR = props[f'builder.{SITE_ID}.path'].strip()
ADMIN_USER = props[f'builder.{SITE_ID}.admin_user'].strip()
ADMIN_PASS = props[f'builder.{SITE_ID}.admin_pass'].strip()
PREFIX = sql("SHOW TABLES LIKE '%\\_cwmconnect\\_details'")[0][0].split('cwmconnect_details')[0]
results = []


def check(label, ok, detail=''):
    results.append(ok)
    print(('  PASS ' if ok else '  FAIL ') + label + (f'  [{detail}]' if detail else ''))


def dates(alias):
    return sql(f"SELECT DATE(birthdate), DATE(anniversary) FROM {t('cwmconnect_details')} WHERE alias = '{alias}'")[0]


offset = subprocess.run(['ddev', 'exec', 'php', 'cli/joomla.php', 'config:get', 'offset'], cwd=SITE_DIR, capture_output=True, text=True).stdout
print(f'== {SITE_ID} offset:', next((w for w in offset.split() if '/' in w or w == 'UTC'), '?'))
admin = admin_login()


def account(username):
    if user_id(username) is None:
        admin_save_user(admin, 0, name=username, username=username, email=f'{username}@example.com', password=PW, password2=PW)
    return user_id(username)


def member(alias, pc_person_id='NULL', user='NULL', birth='1990-05-04 00:00:00', anniv='2010-06-12 00:00:00'):
    sql(f"DELETE FROM {t('cwmconnect_details')} WHERE alias = '{alias}'; "
        f"INSERT INTO {t('cwmconnect_details')} (name, lname, alias, published, access, display_in_directory, pc_person_id, user_id, birthdate, anniversary, "
        f"params, sortname1, sortname2, sortname3, created_by_alias, metakey, metadesc, metadata, xreference, lat, lng, attribs, created, modified) "
        f"VALUES ('{alias}', 'Probe', '{alias}', 1, 1, 1, {pc_person_id}, {user}, '{birth}', '{anniv}', '{{}}', '', '', '', '', '', '', '{{}}', '', 0, 0, '', "
        f"'2026-01-01 00:00:00', '2026-01-01 00:00:00')")


member('probe-tz-manual')
member('probe-tz-linked', pc_person_id=990010)
member('probe-tz-local', user=account('probe-local'))
member('probe-portal', pc_person_id=990002, user=account('probe-portal'), anniv='0000-00-00 00:00:00')
for alias in ('probe-tz-manual', 'probe-tz-linked'):
    mid = int(sql(f"SELECT id FROM {t('cwmconnect_details')} WHERE alias = '{alias}'")[0][0])
    open_form = lambda: admin.form(SITE + f'/administrator/index.php?option=com_cwmconnect&task=member.edit&id={mid}', lambda f: f.attrs.get('name') == 'adminForm')
    before = dates(alias)
    f = open_form()
    shown = [f.get('jform[birthdate]'), f.get('jform[anniversary]')]
    check(f'admin {alias}: shows the stored dates', shown == before, f'shown {shown}, stored {before}')
    f.set('task', 'member.save')
    msgs = messages(admin.submit(f)[2])
    check(f'admin {alias}: untouched save keeps them', dates(alias) == before, f'{msgs} -> {dates(alias)}')
    if alias == 'probe-tz-manual':
        f = open_form()
        f.set('jform[birthdate]', '1985-11-23')
        f.set('task', 'member.save')
        admin.submit(f)
        check('admin: a new date is stored as entered', dates(alias)[0] == '1985-11-23', str(dates(alias)))
        f = open_form()
        check('admin: and shown as entered', f.get('jform[birthdate]') == '1985-11-23', str(f.get('jform[birthdate]')))
        f.set('task', 'member.save')
        admin.submit(f)
        check('admin: and kept by the next save', dates(alias)[0] == '1985-11-23', str(dates(alias)))

for user, alias in (('probe-portal', 'probe-portal'), ('probe-local', 'probe-tz-local')):
    before = dates(alias)
    c = site_login(user, PW)
    open_form = lambda: c.form(SITE + '/index.php?option=com_cwmconnect&view=myprofile', has_task('myprofile.save'))
    f = open_form()
    shown = [f.get('jform[birthdate]') or None, f.get('jform[anniversary]') or None]
    expect = [d if d and d != '0000-00-00' else None for d in before]
    check(f'portal {alias}: shows the stored dates', shown == expect, f'shown {shown}, stored {before}')
    msgs = messages(c.submit(f)[2])
    check(f'portal {alias}: untouched save accepted and keeps them', not any(m.startswith('danger') for m in msgs) and dates(alias) == before,
          f'{msgs} -> {dates(alias)}')
    if alias == 'probe-tz-local':
        f = open_form()
        f.set('jform[anniversary]', '2011-07-30')
        c.submit(f)
        check('portal: a new date is stored as entered', dates(alias)[1] == '2011-07-30', str(dates(alias)))
        f = open_form()
        check('portal: and shown as entered', f.get('jform[anniversary]') == '2011-07-30', str(f.get('jform[anniversary]')))
        c.submit(f)
        check('portal: and kept by the next save', dates(alias)[1] == '2011-07-30', str(dates(alias)))

print(f'{sum(results)} passed, {len(results) - sum(results)} failed')
sys.exit(0 if all(results) else 1)
