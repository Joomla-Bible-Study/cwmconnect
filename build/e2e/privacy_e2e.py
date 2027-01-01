#!/usr/bin/env python3
"""Live check of the privacy-removal fix on a cwm-site-create test site.

Usage: privacy_e2e.py <site-id> [--finder]
  --finder  also check that the member's Smart Search entry goes (Smart Search is switched on for the run)
"""
import json
import os
import subprocess
import sys

src = open(__file__.replace('privacy_e2e.py', 'e2e_pairing.py')).read()
exec(src.split('# ---------------------------------------------------------------- run')[0])
SITE_ID = sys.argv[1]
props = dict(line.split('=', 1) for line in open(PROPS).read().splitlines() if '=' in line and not line.startswith('#'))
SITE = props[f'builder.{SITE_ID}.url'].strip().replace('https://', 'http://')
SITE_DIR = props[f'builder.{SITE_ID}.path'].strip()
ADMIN_USER = props[f'builder.{SITE_ID}.admin_user'].strip()
ADMIN_PASS = props[f'builder.{SITE_ID}.admin_pass'].strip()
PREFIX = sql("SHOW TABLES LIKE '%\\_cwmconnect\\_details'")[0][0].split('cwmconnect_details')[0]
PHOTOS = SITE_DIR + '/media/com_cwmconnect/photos'
PC, NEIGHBOUR, DEPARTED = 990050, 9900501, 990060
results = []


def check(label, ok, detail=''):
    results.append(ok)
    print(('  PASS ' if ok else '  FAIL ') + label + (f'  [{detail}]' if detail else ''), flush=True)


def php(code, *args):
    """Run PHP inside the site's container with Joomla and the component loaded."""
    path = SITE_DIR + '/tmp/privacy-e2e.php'
    with open(path, 'w') as fh:
        fh.write("<?php\ndefine('_JEXEC', 1);\ndefine('JPATH_BASE', getcwd());\n"
                 "require JPATH_BASE . '/includes/defines.php';\nrequire JPATH_BASE . '/includes/framework.php';\n"
                 "\\JLoader::registerNamespace('CWM\\\\Component\\\\Cwmconnect\\\\Administrator', JPATH_ADMINISTRATOR . '/components/com_cwmconnect/src');\n"
                 "$db = \\Joomla\\CMS\\Factory::getContainer()->get(\\Joomla\\Database\\DatabaseInterface::class);\n" + code)
    subprocess.run(['ddev', 'mutagen', 'sync'], cwd=SITE_DIR, capture_output=True)
    out = subprocess.run(['ddev', 'exec', 'php', 'tmp/privacy-e2e.php', *map(str, args)], cwd=SITE_DIR, capture_output=True, text=True)
    os.remove(path)
    if out.returncode != 0:
        raise RuntimeError(out.stdout + out.stderr)
    return out.stdout.strip()


def container_files(*names):
    subprocess.run(['ddev', 'mutagen', 'sync'], cwd=SITE_DIR, capture_output=True)
    out = subprocess.run(['ddev', 'exec', 'sh', '-c', 'cd media/com_cwmconnect/photos && ls ' + ' '.join(names) + ' 2>/dev/null; true'],
                         cwd=SITE_DIR, capture_output=True, text=True).stdout
    return sorted(out.split())


def row(mid):
    cols = [c for c in MEMBER_COLUMNS]
    select = ', '.join("IFNULL(`%s`, '<NULL>')" % c for c in cols)
    vals = sql(f"SELECT {select} FROM {t('cwmconnect_details')} WHERE id = {mid}")
    return None if not vals else {c: (None if v == '<NULL>' else v) for c, v in zip(cols, vals[0])}


def suppression(pc):
    r = sql(f"SELECT IFNULL(released_at, 'NULL') FROM {t('cwmconnect_privacy_suppressions')} WHERE pc_person_id = {pc}")
    return None if not r else r[0][0]


def list_task(task, mid):
    _, _, body = admin.get(SITE + '/administrator/index.php?option=com_cwmconnect&view=members')
    _, _, body = admin.post(SITE + '/administrator/index.php?option=com_cwmconnect&view=members',
                            [('task', task), ('cid[]', str(mid)), ('boxchecked', '1'), (form_token(body), '1')])
    return messages(body)


MEMBER_COLUMNS = [r[0] for r in sql(f"SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() "
                                     f"AND TABLE_NAME = '{t('cwmconnect_details')}' ORDER BY ORDINAL_POSITION")]
BLANK = json.loads(php("echo json_encode(\\CWM\\Component\\Cwmconnect\\Administrator\\Service\\Privacy\\MemberErasure::BLANK);"))

print(f'== Setup on {SITE_ID} (prefix {PREFIX})')
admin = admin_login()
sql(f"DELETE m FROM {t('user_usergroup_map')} m JOIN {t('users')} u ON u.id = m.user_id WHERE u.username = 'pp-user'; "
    f"DELETE FROM {t('users')} WHERE username = 'pp-user'; DELETE FROM {t('cwmconnect_details')} WHERE pc_person_id IN ({PC}, {DEPARTED}); "
    f"DELETE FROM {t('cwmconnect_privacy_suppressions')} WHERE pc_person_id IN ({PC}, {DEPARTED}); "
    f"DELETE FROM {t('fields')} WHERE name = 'probe-secret'; DELETE FROM {t('privacy_requests')} WHERE email = 'pp-user@example.com'")
admin_save_user(admin, 0, name='Pat Person', username='pp-user', email='pp-user@example.com', password=PW, password2=PW)
uid = user_id('pp-user')
mid = int(sql(f"INSERT INTO {t('cwmconnect_details')} (pc_person_id, user_id, name, lname, fname, nickname, alias, email_to, telephone, mobile, "
              f"address, suburb, state, postcode, lat, lng, birthdate, anniversary, gender, mstatus, spouse, sortname1, sortname2, sortname3, "
              f"pc_social, skype, webpage, image, image_hash, pc_shared_info, con_position, metakey, metadesc, metadata, created_by_alias, "
              f"xreference, params, attribs, published, access, display_in_directory, created, modified) VALUES ({PC}, {uid}, 'Pat Person', 'Person', "
              f"'Pat', 'Patty', 'pat-person', 'pp-user@example.com', '555-0100', '555-0101', '1 Main St', 'Springfield', 'IL', '62701', 41.878100, "
              f"-87.629800, '1980-02-03 00:00:00', '2005-06-07 00:00:00', 'Female', 1, '12', 'Person', 'Pat', 'Patty', 'https://social.example/pat', "
              f"'pat.skype', 'https://pat.example', 'media/com_cwmconnect/photos/{PC}.jpg', 'abc', '{{\"x\":1}}', '3', 'pat', 'pat', '{{}}', 'Pat', "
              f"'x-pat', '{{\"linka\":\"https://pat.example\"}}', '{{\"bpc_date\":\"2001-01-01\"}}', 1, 2, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP()); "
              f"SELECT LAST_INSERT_ID();")[0][0])
field_cols = sql(f"SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{t('fields')}' "
                 f"AND IS_NULLABLE = 'NO' AND COLUMN_DEFAULT IS NULL AND EXTRA NOT LIKE '%auto_increment%'")
values = {c: ('0' if dt in ('int', 'tinyint', 'smallint', 'bigint') else 'UTC_TIMESTAMP()' if dt == 'datetime' else "''") for c, dt in field_cols}
values.update({'context': "'com_cwmconnect.member'", 'name': "'probe-secret'", 'title': "'Probe secret'", 'type': "'text'", 'state': '1'})
fid = int(sql(f"INSERT INTO {t('fields')} ({', '.join(values)}) VALUES ({', '.join(values.values())}); SELECT LAST_INSERT_ID();")[0][0])
sql(f"INSERT INTO {t('fields_values')} (field_id, item_id, value) VALUES ({fid}, '{mid}', 'pat secret'); "
    f"REPLACE INTO {t('cwmconnect_geoupdate')} (member_id, status) VALUES ({mid}, 'ok')")
# The cache names files by a keyed hash of the id (PhotoFileNames); a cache from
# before that kept them under the id. A removal must take both.
KEYED = dict(zip((PC, NEIGHBOUR, DEPARTED), json.loads(php(
    "echo json_encode(array_map(fn($id) => new \\CWM\\Component\\Cwmconnect\\Administrator\\Service\\Pc\\PhotoFileNames((new \\JConfig())->secret, 'person')->stem((int) $id), array_slice($argv, 1)));",
    PC, NEIGHBOUR, DEPARTED))))


def files_of(pc):
    k = KEYED[pc]
    return container_files(f'{pc}.*', f'web/{pc}-*', f'thumb/{pc}.*', f'{k}.*', f'web/{k}-*', f'thumb/{k}.*')


def neighbour_files():
    k = KEYED[NEIGHBOUR]
    return [f'{NEIGHBOUR}.jpg', f'web/{NEIGHBOUR}-medium.jpg', f'thumb/{NEIGHBOUR}.jpg', f'{k}.jpg', f'web/{k}-medium.jpg', f'thumb/{k}.jpg']


for rel in (f'{PC}.jpg', f'web/{PC}-medium.jpg', f'web/{PC}-thumb.webp', f'thumb/{PC}.jpg',
            f'{KEYED[PC]}.jpg', f'web/{KEYED[PC]}-medium.jpg', f'thumb/{KEYED[PC]}.jpg',
            *neighbour_files(), f'{DEPARTED}.jpg', f'thumb/{DEPARTED}.jpg', f'{KEYED[DEPARTED]}.jpg', f'thumb/{KEYED[DEPARTED]}.jpg'):
    os.makedirs(os.path.dirname(f'{PHOTOS}/{rel}'), exist_ok=True)
    open(f'{PHOTOS}/{rel}', 'w').write('x')
print(f'  member {mid}, user {uid}, field {fid}, photos', files_of(PC))

# What only an admin save creates: a Smart Search entry, when --finder switches it on
# (Joomla 6's finder query is broken, so that half runs on Joomla 5 only).
use_finder = '--finder' in sys.argv
saved_params = sql(f"SELECT params FROM {t('extensions')} WHERE element = 'com_cwmconnect' AND type = 'component'")[0][0]
saved_plugins = sql(f"SELECT extension_id, enabled FROM {t('extensions')} WHERE type = 'plugin' AND "
                    f"((folder = 'finder' AND element = 'cwmconnect') OR (folder = 'content' AND element = 'finder'))")
if use_finder:
    sql(f"UPDATE {t('extensions')} SET enabled = 1 WHERE type = 'plugin' AND ((folder = 'finder' AND element = 'cwmconnect') OR (folder = 'content' AND element = 'finder'))")
f = admin.form(SITE + f'/administrator/index.php?option=com_cwmconnect&task=member.edit&id={mid}', lambda f: f.attrs.get('name') == 'adminForm')
f.set('task', 'member.save')
msgs = messages(admin.submit(f)[2])
check('the member saves through the admin form', any('saved' in m.lower() for m in msgs), str(msgs))
indexed = lambda: int(sql(f"SELECT COUNT(*) FROM {t('finder_links')} WHERE url LIKE '%view=member&id={mid}'")[0][0])
if use_finder:
    check('the save put them in Smart Search', indexed() > 0, str(indexed()))

print('== Removal')
# A prepared copy of the printed directory that still holds them.
COPY_FILE = 'c0ffee' + '0' * 26 + '.pdf'
os.makedirs(f'{SITE_DIR}/tmp/cwmconnect-pdf', exist_ok=True)
open(f'{SITE_DIR}/tmp/cwmconnect-pdf/{COPY_FILE}', 'w').write('%PDF Pat Person')
sql(f"REPLACE INTO {t('cwmconnect_pdf_copies')} (copy_key, kind, file, fingerprint, pages, built_at) "
    f"VALUES ('members-privacy-probe', 'members', '{COPY_FILE}', '', 1, UTC_TIMESTAMP())")
subprocess.run(['ddev', 'mutagen', 'sync'], cwd=SITE_DIR, capture_output=True)
rid = int(sql(f"INSERT INTO {t('privacy_requests')} (email, requested_at, status, request_type) VALUES ('pp-user@example.com', UTC_TIMESTAMP(), 1, 'remove'); "
              f"SELECT LAST_INSERT_ID();")[0][0])
_, _, body = admin.get(SITE + '/administrator/index.php?option=com_users&view=users')
_, _, body = admin.get(SITE + '/administrator/index.php?option=com_privacy&task=request.remove&id=%d&%s=1' % (rid, form_token(body)))
check('the removal ran', any('removed' in m.lower() for m in messages(body)), str(messages(body)))
subprocess.run(['ddev', 'mutagen', 'sync'], cwd=SITE_DIR, capture_output=True)
check('every prepared copy of the printed directory is deleted with them',
      not os.path.exists(f'{SITE_DIR}/tmp/cwmconnect-pdf/{COPY_FILE}') and sql(f"SELECT COUNT(*) FROM {t('cwmconnect_pdf_copies')}")[0][0] == '0')
r = row(mid)
wrong = {c: r[c] for c, v in BLANK.items() if (r[c] if v is None else str(r[c])) != (None if v is None else str(v))
         and not (c in ('lat', 'lng') and r[c] is not None and float(r[c]) == 0.0)}
check('every personal column is blank', wrong == {}, str(wrong))
check('archived, hidden and labelled', (r['published'], r['display_in_directory'], r['hidden_reason'], r['alias']) == ('2', '0', 'privacy', f'removed-pc{PC}'),
      str((r['published'], r['display_in_directory'], r['hidden_reason'], r['alias'])))
check('dates are the null date', (r['birthdate'], r['anniversary']) == ('0000-00-00 00:00:00',) * 2)
check('the Planning Center id is kept', r['pc_person_id'] == str(PC))
check('suppressed, not released', suppression(PC) == 'NULL', str(suppression(PC)))
check('custom-field value gone, field kept', sql(f"SELECT COUNT(*) FROM {t('fields_values')} WHERE item_id = '{mid}'")[0][0] == '0'
      and sql(f"SELECT COUNT(*) FROM {t('fields')} WHERE id = {fid}")[0][0] == '1')
check('geocoding status gone', sql(f"SELECT COUNT(*) FROM {t('cwmconnect_geoupdate')} WHERE member_id = {mid}")[0][0] == '0')
check('their photos are gone, by either name', files_of(PC) == [], str(files_of(PC)))
check("a neighbour's photos stay", files_of(NEIGHBOUR) == sorted(neighbour_files()), str(files_of(NEIGHBOUR)))
if user_id('probe-local') is None:
    admin_save_user(admin, 0, name='probe-local', username='probe-local', email='probe-local@example.com', password=PW, password2=PW)
_, _, body = site_login('probe-local', PW).get(SITE + '/index.php?option=com_cwmconnect&view=members&per_page=0')
check('the directory does not list the row', 'removed-pc' not in body and '>Removed<' not in body)

if use_finder:
    check('the Smart Search entry is gone', indexed() == 0, str(indexed()))
needles = ['pat.skype', '555-0100', 'Patty', 'Springfield', '1 Main St', 'social.example']
found = php("""
$tables = $db->setQuery("SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
    AND DATA_TYPE IN ('char','varchar','tinytext','text','mediumtext','longtext','json')")->loadRowList();
foreach (array_slice($argv, 1) as $needle) {
    foreach ($tables as [$table, $column]) {
        $n = (int) $db->setQuery('SELECT COUNT(*) FROM ' . $db->quoteName($table) . ' WHERE ' . $db->quoteName($column) . ' LIKE ' . $db->quote('%' . $needle . '%'))->loadResult();
        if ($n > 0) { echo $needle, ' -> ', $table, '.', $column, ' (', $n, ')', PHP_EOL; }
    }
}""", *needles)
print('  left anywhere in the database:', found.splitlines() or 'nothing')
check('no personal value is left anywhere in the database', found == '', found.replace('\n', '; '))

print('== Restoring and not restoring')
msgs = list_task('members.publish', mid)
check('publishing releases them', suppression(PC) not in (None, 'NULL') and any('released' in m for m in msgs), f'{suppression(PC)} {msgs}')
list_task('members.archive', mid)
check('archiving again takes the release back', suppression(PC) == 'NULL', str(suppression(PC)))
list_task('members.trash', mid)
check('trashing changes nothing', suppression(PC) == 'NULL' and row(mid)['published'] == '-2')
list_task('members.delete', mid)
check('deleting the row keeps the suppression', row(mid) is None and suppression(PC) == 'NULL')

print('== What the sync calls')
php("new \\CWM\\Component\\Cwmconnect\\Administrator\\Service\\Privacy\\DatabasePrivacySuppressions($db)->ensureRemoved((int) $argv[1]);", PC)
again = sql(f"SELECT id, published, display_in_directory, hidden_reason, alias, name FROM {t('cwmconnect_details')} WHERE pc_person_id = {PC}")
check('the placeholder comes back for a suppressed person', len(again) == 1 and again[0][1:] == ['2', '0', 'privacy', f'removed-pc{PC}', 'Removed'], str(again))
pid = int(again[0][0])
f = admin.form(SITE + f'/administrator/index.php?option=com_cwmconnect&task=member.edit&id={pid}', lambda f: f.attrs.get('name') == 'adminForm')
f.set('jform[published]', '1')
f.set('task', 'member.save')
msgs = messages(admin.submit(f)[2])
check('the edit form releases them too', suppression(PC) not in (None, 'NULL') and any('released' in m for m in msgs), f'{suppression(PC)} {msgs}')
php("new \\CWM\\Component\\Cwmconnect\\Administrator\\Service\\Privacy\\DatabasePrivacySuppressions($db)->completeRestore((int) $argv[1]);", PC)
check('completing the restore lists them and forgets the suppression',
      suppression(PC) is None and sql(f"SELECT display_in_directory FROM {t('cwmconnect_details')} WHERE pc_person_id = {PC}")[0][0] == '1')

print('== The sweep deletes a departed member with their photos')
sql(f"INSERT INTO {t('cwmconnect_details')} (pc_person_id, name, lname, alias, params, sortname1, sortname2, sortname3, created_by_alias, metakey, "
    f"metadesc, metadata, xreference, lat, lng, attribs, published, access, display_in_directory, created, modified) VALUES ({DEPARTED}, 'Gone', "
    f"'Away', 'gone-away', '', '', '', '', '', '', '', '', '', 0, 0, '', 1, 2, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())")
others = [int(r[0]) for r in sql(f"SELECT pc_person_id FROM {t('cwmconnect_details')} WHERE pc_person_id IS NOT NULL AND pc_person_id <> {DEPARTED}")]
deleted = php("echo new \\CWM\\Component\\Cwmconnect\\Administrator\\Service\\Pc\\DatabaseMemberRepository($db, "
              "new \\CWM\\Component\\Cwmconnect\\Administrator\\Service\\Pairing\\MemberGroupSync($db, 0), "
              "new \\CWM\\Component\\Cwmconnect\\Administrator\\Service\\Pc\\CachedPhotos(JPATH_ROOT . '/media/com_cwmconnect/photos', "
              "new \\CWM\\Component\\Cwmconnect\\Administrator\\Service\\Pc\\PhotoFileNames((new \\JConfig())->secret, 'person')))"
              "->deleteMissingPcPersonIds(array_map('intval', array_slice($argv, 1)));", *others)
check('only the departed row went', deleted == '1' and sql(f"SELECT COUNT(*) FROM {t('cwmconnect_details')} WHERE pc_person_id = {DEPARTED}")[0][0] == '0',
      f'deleted {deleted}')
check('and their photos with it, by either name', files_of(DEPARTED) == [], str(files_of(DEPARTED)))
check("a neighbour's photos still stay", files_of(NEIGHBOUR) == sorted(neighbour_files()), str(files_of(NEIGHBOUR)))

sql(f"DELETE FROM {t('fields')} WHERE id = {fid}")
sql(f"UPDATE {t('extensions')} SET params = '{saved_params}' WHERE element = 'com_cwmconnect' AND type = 'component'")
for ext_id, enabled in saved_plugins:
    sql(f"UPDATE {t('extensions')} SET enabled = {enabled} WHERE extension_id = {ext_id}")
for rel in neighbour_files():
    if os.path.exists(f'{PHOTOS}/{rel}'):
        os.remove(f'{PHOTOS}/{rel}')
print(f'{sum(results)} passed, {len(results) - sum(results)} failed')
sys.exit(0 if all(results) else 1)
