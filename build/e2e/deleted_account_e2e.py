#!/usr/bin/env python3
"""Live check that a deleted Joomla account lets go of its member: the one-time
cleanup on update, and deleting an account in the Users admin.
Installs the freshly built package itself. Usage: deleted_account_e2e.py <site-id>
"""
import glob
import hashlib
import os
import subprocess
import sys

here = os.path.dirname(os.path.abspath(__file__))
SITE_ARG = sys.argv[1]
sys.argv = ['smart_search_e2e.py', SITE_ARG]
ns = {'__file__': os.path.join(here, 'smart_search_e2e.py'), '__name__': 'harness'}
exec(open(ns['__file__']).read().split('plugins = sql(')[0], ns)
globals().update({k: ns[k] for k in ('sql', 't', 'php', 'link', 'admin_login', 'admin_save_user', 'user_id', 'messages', 'form_token',
                                     'REMOVE', 'PW', 'SITE_ID', 'SITE', 'SITE_DIR')})
# The package composer build made last (build_install.sh builds it).
ZIPS = glob.glob(os.path.join(here, '..', 'dist', 'pkg_cwmconnect-*.zip'))
if not ZIPS:
    sys.exit('No package in build/dist: run composer build first.')
ZIP = max(ZIPS, key=os.path.getmtime)
GONE = 990999  # an account id nobody has
results = []


def check(label, ok, detail=''):
    results.append(ok)
    print(('  PASS ' if ok else '  FAIL ') + label + (f'  [{detail}]' if detail else ''), flush=True)


def member(alias, uid='NULL', email=None):
    sql(f"DELETE FROM {t('cwmconnect_details')} WHERE alias = '{alias}'")
    return int(sql(f"INSERT INTO {t('cwmconnect_details')} (name, lname, alias, email_to, params, sortname1, sortname2, sortname3, created_by_alias, "
                   f"metakey, metadesc, metadata, xreference, lat, lng, attribs, published, access, display_in_directory, user_id, created, modified) "
                   f"VALUES ('{alias} Zanzibar', 'Zanzibar', '{alias}', '{email or alias + '@example.com'}', '{{}}', '', '', '', '', '', '', '{{}}', "
                   f"'', 0, 0, '', 1, 2, 1, {uid}, UTC_TIMESTAMP(), UTC_TIMESTAMP()); SELECT LAST_INSERT_ID();")[0][0])


def token(uid, label):
    digest = hashlib.sha256(f'{uid}-{label}'.encode()).hexdigest()
    sql(f"INSERT INTO {t('cwmconnect_feed_tokens')} (user_id, token_hash, label, created_at) VALUES ({uid}, '{digest}', '{label}', UTC_TIMESTAMP())")
    return int(sql(f"SELECT id FROM {t('cwmconnect_feed_tokens')} WHERE token_hash = '{digest}'")[0][0])


def paired(mid):
    return sql(f"SELECT IFNULL(user_id, 0) FROM {t('cwmconnect_details')} WHERE id = {mid}")[0][0]


def verified(uid):
    return bool(sql(f"SELECT 1 FROM {t('cwmconnect_verified_emails')} WHERE user_id = {uid}"))


def revoked(tid):
    return sql(f"SELECT revoked_at IS NOT NULL FROM {t('cwmconnect_feed_tokens')} WHERE id = {tid}")[0][0] == '1'


def install():
    subprocess.run(['cp', ZIP, SITE_DIR + '/tmp/'], check=True)
    subprocess.run(['ddev', 'mutagen', 'sync'], cwd=SITE_DIR, capture_output=True)
    out = subprocess.run(['ddev', 'exec', 'php', 'cli/joomla.php', 'extension:install', '--path=tmp/' + os.path.basename(ZIP)],
                         cwd=SITE_DIR, capture_output=True, text=True)
    os.remove(SITE_DIR + '/tmp/' + os.path.basename(ZIP))
    subprocess.run(['ddev', 'mutagen', 'sync'], cwd=SITE_DIR, capture_output=True)
    return 'installed successfully' in out.stdout, (out.stdout + out.stderr).strip().splitlines()[-1][:160]


USERS = "('da-live', 'da-user', 'da-again')"
ALIASES = "('da-orphan', 'da-live', 'da-member')"
FINDER = "type = 'plugin' AND ((folder = 'finder' AND element = 'cwmconnect') OR (folder = 'content' AND element = 'finder'))"


def cleanup():
    sql(f"UPDATE {t('cwmconnect_details')} SET user_id = NULL WHERE alias IN {ALIASES}; "
        f"DELETE m FROM {t('user_usergroup_map')} m JOIN {t('users')} u ON u.id = m.user_id WHERE u.username IN {USERS}; "
        f"DELETE v FROM {t('cwmconnect_verified_emails')} v JOIN {t('users')} u ON u.id = v.user_id WHERE u.username IN {USERS}; "
        f"DELETE f FROM {t('cwmconnect_feed_tokens')} f JOIN {t('users')} u ON u.id = f.user_id WHERE u.username IN {USERS}; "
        f"DELETE FROM {t('users')} WHERE username IN {USERS}; "
        f"DELETE FROM {t('cwmconnect_verified_emails')} WHERE user_id = {GONE}; "
        f"DELETE FROM {t('cwmconnect_feed_tokens')} WHERE user_id = {GONE} OR label LIKE 'da-%'; "
        f"DELETE FROM {t('cwmconnect_details')} WHERE alias IN {ALIASES}")


plugins = sql(f"SELECT extension_id, enabled FROM {t('extensions')} WHERE {FINDER}")
cleanup()
# A test site only: back to the schema before this change, so the update runs.
# The update re-runs every later file too, so the columns those add go first, as on a site that old.
for column in ('geo_source', 'own_hidden_fields', 'hidden_fields'):
    if sql(f"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() "
           f"AND TABLE_NAME = '{t('cwmconnect_details')}' AND COLUMN_NAME = '{column}'")[0][0] == '1':
        sql(f"ALTER TABLE {t('cwmconnect_details')} DROP COLUMN `{column}`")
sql(f"UPDATE {t('schemas')} s JOIN {t('extensions')} e ON e.extension_id = s.extension_id SET s.version_id = '2.0.0-20261113-2' "
    f"WHERE e.element = 'com_cwmconnect' AND e.type = 'component'")
try:
    print(f'== {SITE_ID}: the update lets go of accounts already deleted')
    admin = admin_login()
    admin_save_user(admin, 0, name='da-live', username='da-live', email='da-live-acct@example.com', password=PW, password2=PW)
    live_uid = int(user_id('da-live'))
    orphan, live = member('da-orphan', GONE), member('da-live', live_uid)
    sql(f"INSERT INTO {t('cwmconnect_verified_emails')} (user_id, email, source, verified_at) VALUES ({GONE}, 'gone@example.com', 'admin', UTC_TIMESTAMP())")
    gone_token, live_token = token(GONE, 'da-gone'), token(live_uid, 'da-live')
    ok, detail = install()
    check('(setup) the package installs', ok, detail)
    check("a member paired to a deleted account is unpaired", paired(orphan) == '0', paired(orphan))
    check("... the deleted account's proven email is forgotten", not verified(GONE))
    check("... and its map feed revoked", revoked(gone_token))
    check('a live pairing, its proven email and its feed are untouched', paired(live) == str(live_uid) and verified(live_uid)
          and not revoked(live_token), f'{paired(live)} {verified(live_uid)} {revoked(live_token)}')

    print('== deleting an account in the Users admin')
    admin_save_user(admin, 0, name='Zebulon Quixote', username='da-user', email='da-member@example.com', password=PW, password2=PW)
    uid = int(user_id('da-user'))
    mid = member('da-member', uid, email='da-member@example.com')
    tid = token(uid, 'da-user')
    check('(setup) the member is paired and the account proven', paired(mid) == str(uid) and verified(uid), f'{paired(mid)} {verified(uid)}')
    _, _, body = admin.get(SITE + '/administrator/index.php?option=com_users&view=users')
    _, status, body = admin.post(SITE + '/administrator/index.php?option=com_users&view=users',
                                 [('task', 'users.delete'), ('cid[]', str(uid)), (form_token(body), '1')])
    check('(setup) the account is deleted', not sql(f"SELECT 1 FROM {t('users')} WHERE id = {uid}"), str(messages(body)))
    check('the member is unpaired', paired(mid) == '0', paired(mid))
    check("... the account's proven email is forgotten", not verified(uid))
    check("... and its map feed is revoked", revoked(tid))
    admin_save_user(admin, 0, name='da-again', username='da-again', email='da-member@example.com', password=PW, password2=PW)
    check('another account with their email pairs with the member', paired(mid) == str(user_id('da-again')), paired(mid))
finally:
    ids = [r[0] for r in sql(f"SELECT id FROM {t('cwmconnect_details')} WHERE alias IN {ALIASES}")]
    ids = [i for i in ids if link(int(i)) is not None]
    if ids:
        php(REMOVE, *ids)
    for ext_id, enabled in plugins:
        sql(f"UPDATE {t('extensions')} SET enabled = {enabled} WHERE extension_id = {ext_id}")
    cleanup()

print(f'{sum(results)} passed, {len(results) - sum(results)} failed')
sys.exit(0 if all(results) else 1)
