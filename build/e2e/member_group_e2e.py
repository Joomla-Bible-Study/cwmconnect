#!/usr/bin/env python3
"""Live check that every pairing route grants the member group and every way of
ending one takes it away. Usage: member_group_e2e.py <site-id>
"""
import os
import sys

src = open(__file__.replace('member_group_e2e.py', 'e2e_pairing.py')).read()
exec(src.split('# ---------------------------------------------------------------- run')[0])
SITE_ID = sys.argv[1]
props = dict(line.split('=', 1) for line in open(PROPS).read().splitlines() if '=' in line and not line.startswith('#'))
SITE = props[f'builder.{SITE_ID}.url'].strip().replace('https://', 'http://')
SITE_DIR = props[f'builder.{SITE_ID}.path'].strip()
ADMIN_USER = props[f'builder.{SITE_ID}.admin_user'].strip()
ADMIN_PASS = props[f'builder.{SITE_ID}.admin_pass'].strip()
PREFIX = sql("SHOW TABLES LIKE '%\\_cwmconnect\\_details'")[0][0].split('cwmconnect_details')[0]
GROUP = 3  # stands in for "Church Members"
results = []


def check(label, ok, detail=''):
    results.append(ok)
    print(('  PASS ' if ok else '  FAIL ') + label + (f'  [{detail}]' if detail else ''), flush=True)


def php(code, *args):
    path = SITE_DIR + '/tmp/member-group-e2e.php'
    with open(path, 'w') as fh:
        fh.write("<?php\ndefine('_JEXEC', 1);\ndefine('JPATH_BASE', getcwd());\n"
                 "require JPATH_BASE . '/includes/defines.php';\nrequire JPATH_BASE . '/includes/framework.php';\n"
                 "\\JLoader::registerNamespace('CWM\\\\Component\\\\Cwmconnect\\\\Administrator', JPATH_ADMINISTRATOR . '/components/com_cwmconnect/src');\n"
                 # An application, as cli/joomla.php starts one: options and user saves need it.
                 "require_once JPATH_LIBRARIES . '/namespacemap.php';\n(new \\JNamespacePsr4Map())->load();\n"
                 "$container = \\Joomla\\CMS\\Factory::getContainer();\n"
                 "$container->alias('session', 'session.cli')->alias('JSession', 'session.cli')->alias(\\Joomla\\CMS\\Session\\Session::class, 'session.cli')"
                 "->alias(\\Joomla\\Session\\Session::class, 'session.cli')->alias(\\Joomla\\Session\\SessionInterface::class, 'session.cli');\n"
                 "\\Joomla\\CMS\\Factory::$application = $container->get(\\Joomla\\Console\\Application::class);\n"
                 "$db = $container->get(\\Joomla\\Database\\DatabaseInterface::class);\n" + code)
    subprocess.run(['ddev', 'mutagen', 'sync'], cwd=SITE_DIR, capture_output=True)
    out = subprocess.run(['ddev', 'exec', 'php', 'tmp/member-group-e2e.php', *map(str, args)], cwd=SITE_DIR, capture_output=True, text=True)
    os.remove(path)
    if out.returncode != 0:
        raise RuntimeError(out.stdout + out.stderr)
    return out.stdout.strip()


def in_group(uid):
    return bool(sql(f"SELECT 1 FROM {t('user_usergroup_map')} WHERE user_id = {uid} AND group_id = {GROUP}"))


def member(alias, email='', pc='NULL', user='NULL', published=1):
    sql(f"DELETE FROM {t('cwmconnect_details')} WHERE alias = '{alias}'")
    return int(sql(f"INSERT INTO {t('cwmconnect_details')} (name, lname, alias, email_to, pc_person_id, user_id, params, sortname1, sortname2, "
                   f"sortname3, created_by_alias, metakey, metadesc, metadata, xreference, lat, lng, attribs, published, access, display_in_directory, "
                   f"created, modified) VALUES ('{alias}', 'Probe', '{alias}', {('NULL' if not email else repr(email))}, {pc}, {user}, '{{}}', '', '', '', "
                   f"'', '', '', '{{}}', '', 0, 0, '', {published}, 2, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP()); SELECT LAST_INSERT_ID();")[0][0])


def account(username):
    admin_save_user(admin, 0, name=username, username=username, email=f'{username}@example.com', password=PW, password2=PW)
    return user_id(username)


def reconcile_now(uid):
    php("\\CWM\\Component\\Cwmconnect\\Administrator\\Service\\Pairing\\MemberGroupSync::configured($db)->reconcile((int) $argv[1]);", uid)


def token():
    _, _, body = admin.get(SITE + '/administrator/index.php?option=com_cwmconnect&view=members')
    return form_token(body)


USERS = "('mg-a', 'mg-b', 'mg-c1', 'mg-c2', 'mg-d', 'mg-e', 'mg-f', 'mg-g')"
params = sql(f"SELECT params FROM {t('extensions')} WHERE element = 'com_cwmconnect' AND type = 'component'")[0][0]
sql(f"DELETE m FROM {t('user_usergroup_map')} m JOIN {t('users')} u ON u.id = m.user_id WHERE u.username IN {USERS}; "
    f"DELETE v FROM {t('cwmconnect_verified_emails')} v JOIN {t('users')} u ON u.id = v.user_id WHERE u.username IN {USERS}; "
    f"DELETE FROM {t('users')} WHERE username IN {USERS}; DELETE FROM {t('cwmconnect_details')} WHERE alias LIKE 'mg-%'; "
    f"UPDATE {t('extensions')} SET params = JSON_SET(IF(params = '', '{{}}', params), '$.member_group', '{GROUP}') "
    f"WHERE element = 'com_cwmconnect' AND type = 'component'")
admin = admin_login()
try:
    print(f'== {SITE_ID}: member group {GROUP}')

    print('== Pairing grants the group')
    a = member('mg-a', 'mg-a@example.com')
    ua = account('mg-a')
    check('the user plugin pairs an admin-created account', sql(f"SELECT IFNULL(user_id, 0) FROM {t('cwmconnect_details')} WHERE id = {a}")[0][0] == str(ua))
    check('... and grants the group', in_group(ua))

    ub = account('mg-b')
    b = member('mg-b', 'mg-b@example.com')
    f = admin.form(SITE + f'/administrator/index.php?option=com_cwmconnect&task=member.edit&id={b}', lambda f: f.attrs.get('name') == 'adminForm')
    f.set('task', 'member.save')
    msgs = messages(admin.submit(f)[2])
    check('the content plugin pairs on a member save', sql(f"SELECT IFNULL(user_id, 0) FROM {t('cwmconnect_details')} WHERE id = {b}")[0][0] == str(ub), str(msgs))
    check('... and grants the group', in_group(ub))

    print('== Batch Set Linked User')
    uc1, uc2 = account('mg-c1'), account('mg-c2')
    c = member('mg-c')
    admin.post(SITE + '/administrator/index.php?option=com_cwmconnect&view=members',
               [('task', 'member.batch'), ('batch[user_id]', str(uc1)), ('cid[]', str(c)), (token(), '1')])
    check('linking grants the group', in_group(uc1) and sql(f"SELECT user_id FROM {t('cwmconnect_details')} WHERE id = {c}")[0][0] == str(uc1))
    admin.post(SITE + '/administrator/index.php?option=com_cwmconnect&view=members',
               [('task', 'member.batch'), ('batch[user_id]', str(uc2)), ('cid[]', str(c)), (token(), '1')])
    check('relinking moves it to the new account', in_group(uc2) and not in_group(uc1))

    print('== Ending a pairing takes it away')
    ud = account('mg-d')
    member('mg-d', pc=991004, user=ud)
    reconcile_now(ud)
    others = [int(r[0]) for r in sql(f"SELECT pc_person_id FROM {t('cwmconnect_details')} WHERE pc_person_id IS NOT NULL AND pc_person_id <> 991004")]
    check('(setup) the paired member is in the group', in_group(ud))
    php("echo new \\CWM\\Component\\Cwmconnect\\Administrator\\Service\\Pc\\DatabaseMemberRepository($db, "
        "\\CWM\\Component\\Cwmconnect\\Administrator\\Service\\Pairing\\MemberGroupSync::configured($db))"
        "->deleteMissingPcPersonIds(array_map('intval', array_slice($argv, 1)));", *(others or [1]))
    check('the sweep deleting a departed member takes it away', not in_group(ud))

    ue = account('mg-e')
    e = member('mg-e', user=ue)
    reconcile_now(ue)
    admin.post(SITE + '/administrator/index.php?option=com_cwmconnect', [('task', 'reconcile.delete'), ('id', str(e)), (token(), '1')])
    check('Reconcile deleting a paired hand-entered row takes it away', not in_group(ue) and not sql(f"SELECT 1 FROM {t('cwmconnect_details')} WHERE id = {e}"))

    uf = account('mg-f')
    fm = member('mg-f', user=uf)
    g = member('mg-g', pc=991006)
    reconcile_now(uf)
    admin.post(SITE + '/administrator/index.php?option=com_cwmconnect',
               [('task', 'reconcile.merge'), ('id', str(fm)), ('pc_person_id', '991006'), (token(), '1')])
    check('Reconcile merging carries the link to the synced row', sql(f"SELECT IFNULL(user_id, 0) FROM {t('cwmconnect_details')} WHERE id = {g}")[0][0] == str(uf))
    check('... and the account keeps the group', in_group(uf))

    print('== Unchanged: state changes')
    _, _, body = admin.get(SITE + '/administrator/index.php?option=com_cwmconnect&view=members')
    admin.post(SITE + '/administrator/index.php?option=com_cwmconnect&view=members',
               [('task', 'members.unpublish'), ('cid[]', str(a)), (form_token(body), '1')])
    check('unpublishing takes it away', not in_group(ua))
    admin.post(SITE + '/administrator/index.php?option=com_cwmconnect&view=members',
               [('task', 'members.publish'), ('cid[]', str(a)), (token(), '1')])
    check('publishing gives it back', in_group(ua))
finally:
    sql(f"UPDATE {t('extensions')} SET params = '{params}' WHERE element = 'com_cwmconnect' AND type = 'component'")

print(f'{sum(results)} passed, {len(results) - sum(results)} failed')
sys.exit(0 if all(results) else 1)
