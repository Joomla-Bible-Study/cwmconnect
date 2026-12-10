#!/usr/bin/env python3
"""Save every admin member / family-unit path, and the portal, as a browser would.

On a failure it reads the failing column out of the error, fills that one field,
and tries again, so one run lists every cause. Usage:
    probe_member_save.py <site-id> [--compat]
      <site-id>  a test site from build.properties, such as cwmconnect-j6
      --compat   switch on compat6 class aliases (J6) for the run
"""
import re
import sys

src = open(__file__.replace('probe_member_save.py', 'e2e_pairing.py')).read()
exec(src.split('# ---------------------------------------------------------------- run')[0])

SITE_ID = sys.argv[1]
props = dict(line.split('=', 1) for line in open(PROPS).read().splitlines() if '=' in line and not line.startswith('#'))
SITE = props[f'builder.{SITE_ID}.url'].strip().replace('https://', 'http://')
SITE_DIR = props[f'builder.{SITE_ID}.path'].strip()
ADMIN_USER = props[f'builder.{SITE_ID}.admin_user'].strip()
ADMIN_PASS = props[f'builder.{SITE_ID}.admin_pass'].strip()
PREFIX = sql("SHOW TABLES LIKE '%\\_cwmconnect\\_details'")[0][0].split('cwmconnect_details')[0]
GROUP = 3  # stands in for the "Church Members" group

FILL = {'birthdate': '2000-01-01 00:00:00', 'anniversary': '2000-01-01 00:00:00', 'funitid': '0', 'lat': '0', 'lng': '0'}
results = []


def throwable(body):
    m = re.search(r'Uncaught Throwable of type (\S+) thrown with message (.{0,300})', body)
    return f'{m.group(1)}: {m.group(2)}' if m else re.sub(r'\s+', ' ', re.sub(r'<[^>]+>', ' ', body))[:160]


def failing_column(err):
    names = re.findall(r"[`'](\w+)[`']", re.split(r" at row | doesn't ", err)[0])
    return names[-1] if names else None


def save(label, open_form, task, extra=None, fill=True):
    """Submit the form; with fill, retry once per failing column. Returns the columns it had to fill."""
    filled = {}
    for _ in range(12):
        f = open_form()
        for k, v in list((extra or {}).items()) + list(filled.items()):
            f.set(f'jform[{k}]', v)
        f.set('task', task)
        _, status, body = (admin if task.split('.')[0] != 'myprofile' else portal).submit(f)
        msgs = messages(body)
        err = 'HTTP %d %s' % (status, throwable(body)) if status >= 500 else next(
            (m for m in msgs if m.startswith('danger') or m.startswith('error')), None)
        if err is None:
            ok = not filled
            results.append((label, ok))
            print(('  PASS ' if ok else '  FAIL ') + label + ('' if ok else f'  [saved only once filled: {sorted(filled)}]') + f'  {msgs}')
            return filled
        col = failing_column(err) if fill else None
        if col is None or col in filled:
            results.append((label, False))
            print(f'  FAIL {label}  [{err[:240]}]')
            return filled
        filled[col] = FILL.get(col, 'x')


def seed(table, **values):
    cols = sql(f"SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{t(table)}' "
               f"AND IS_NULLABLE = 'NO' AND COLUMN_DEFAULT IS NULL AND EXTRA NOT LIKE '%auto_increment%'")
    row = {c: ('0' if dt in ('int', 'tinyint', 'smallint', 'bigint', 'float', 'double', 'decimal') else
               'UTC_TIMESTAMP()' if dt in ('datetime', 'timestamp') else "''") for c, dt in cols}
    # Real rows always carry these: the sync and the admin form both stamp them.
    values = {'created': '2026-01-01 00:00:00', 'modified': '2026-01-01 00:00:00', **values}
    row.update({k: (str(v) if isinstance(v, int) else f"'{v}'") for k, v in values.items()})
    return int(sql(f"INSERT INTO {t(table)} ({', '.join(row)}) VALUES ({', '.join(row.values())}); SELECT LAST_INSERT_ID();")[0][0])


def admin_form(url):
    return lambda: admin.form(SITE + '/administrator/index.php?' + url, lambda f: f.attrs.get('name') == 'adminForm')


compat = '--compat' in sys.argv
compat6 = sql(f"SELECT enabled, params FROM {t('extensions')} WHERE folder = 'behaviour' AND element = 'compat6'")
component_params = sql(f"SELECT params FROM {t('extensions')} WHERE element = 'com_cwmconnect' AND type = 'component'")[0][0]
if compat and compat6:
    sql(f"UPDATE {t('extensions')} SET enabled = 1, params = JSON_SET(params, '$.classes_aliases', '1') WHERE folder = 'behaviour' AND element = 'compat6'")
sql(f"UPDATE {t('extensions')} SET params = JSON_SET(IF(params = '', '{{}}', params), '$.member_group', '{GROUP}') WHERE element = 'com_cwmconnect' AND type = 'component'")
PROBE_USERS = "('probe-pair', 'probe-portal')"
sql(f"DELETE FROM {t('cwmconnect_details')} WHERE alias LIKE 'probe-%'; DELETE FROM {t('cwmconnect_familyunit')} WHERE alias LIKE 'probe-%'; "
    f"DELETE m FROM {t('user_usergroup_map')} m JOIN {t('users')} u ON u.id = m.user_id WHERE u.username IN {PROBE_USERS}; "
    f"DELETE FROM {t('users')} WHERE username IN {PROBE_USERS}")
try:
    admin = admin_login()
    print(f'== {SITE_ID}: compat6 class aliases', 'ON' if compat else 'as installed', f'({compat6})')

    manual = seed('cwmconnect_details', name='Probe Manual', lname='Manual', alias='probe-manual', published=1, access=1)
    linked = seed('cwmconnect_details', name='Probe Linked', lname='Linked', alias='probe-linked', published=1, access=1, pc_person_id=990001)
    save('member: edit a hand-entered member, no family unit, no dates', admin_form(f'option=com_cwmconnect&task=member.edit&id={manual}'), 'member.save')
    save('member: edit a PC-linked member, no dates', admin_form(f'option=com_cwmconnect&task=member.edit&id={linked}'), 'member.save')
    save('member: create', admin_form('option=com_cwmconnect&task=member.add'), 'member.save',
         {'name': 'Probe New', 'lname': 'New', 'alias': 'probe-new'})

    unit = seed('cwmconnect_familyunit', name='Probe Unit', alias='probe-unit', published=1, access=1)
    save('family unit: edit', admin_form(f'option=com_cwmconnect&task=familyunit.edit&id={unit}'), 'familyunit.save')
    save('family unit: create', admin_form('option=com_cwmconnect&task=familyunit.add'), 'familyunit.save',
         {'name': 'Probe Unit New', 'alias': 'probe-unit-new'})

    admin_save_user(admin, 0, name='Probe Pair', username='probe-pair', email='probe-pair@example.com', password=PW, password2=PW)
    pair_uid = user_id('probe-pair')
    save('pair by hand: set Linked Joomla User', admin_form(f'option=com_cwmconnect&task=member.edit&id={manual}'), 'member.save',
         {'user_id': str(pair_uid)}, fill=False)
    paired = sql(f"SELECT IFNULL(user_id, 0) FROM {t('cwmconnect_details')} WHERE id = {manual}")[0][0] == str(pair_uid)
    results.append(('pair by hand: user_id stored', paired))
    print(('  PASS' if paired else '  FAIL') + ' pair by hand: user_id stored')
    granted = bool(sql(f"SELECT 1 FROM {t('user_usergroup_map')} WHERE user_id = {pair_uid} AND group_id = {GROUP}"))
    results.append(('pair by hand: member group granted', granted))
    print(('  PASS' if granted else '  FAIL') + ' pair by hand: member group granted')

    admin_save_user(admin, 0, name='Probe Portal', username='probe-portal', email='probe-portal@example.com', password=PW, password2=PW)
    portal_uid = user_id('probe-portal')
    portal_member = seed('cwmconnect_details', name='Probe Portal', lname='Portal', alias='probe-portal', published=1, access=1,
                         pc_person_id=990002, user_id=portal_uid, email_to='probe-portal@example.com', birthdate='1990-05-04 00:00:00')
    before = sql(f"SELECT birthdate, anniversary FROM {t('cwmconnect_details')} WHERE id = {portal_member}")[0]
    portal = site_login('probe-portal', PW)
    save('portal: PC-linked member saves My Profile untouched (real birthdate, no anniversary)',
         lambda: portal.form(SITE + '/index.php?option=com_cwmconnect&view=myprofile', has_task('myprofile.save')), 'myprofile.save', fill=False)
    after = sql(f"SELECT birthdate, anniversary FROM {t('cwmconnect_details')} WHERE id = {portal_member}")[0]
    kept = before == after
    results.append(('portal: dates unchanged', kept))
    print(('  PASS' if kept else '  FAIL') + f' portal: dates unchanged  [{before} -> {after}]')
finally:
    if compat6:
        sql(f"UPDATE {t('extensions')} SET enabled = {compat6[0][0]}, params = '{compat6[0][1]}' WHERE folder = 'behaviour' AND element = 'compat6'")
    sql(f"UPDATE {t('extensions')} SET params = '{component_params}' WHERE element = 'com_cwmconnect' AND type = 'component'")

failed = [label for label, ok in results if not ok]
print(f'{len(results) - len(failed)} passed, {len(failed)} failed')
sys.exit(1 if failed else 0)
