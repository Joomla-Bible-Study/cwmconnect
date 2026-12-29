#!/usr/bin/env python3
"""Live check of ownership and delete permissions in the administrator.

A backend user with "Edit own" but not "Edit" cannot edit another user's household,
directory header, KML or position by posting their own id as the owner, and cannot
change the owner of their own record. Reconcile delete needs "Delete" and merge needs
"Delete" and "Edit". Creating a feed token for another user needs "Configure".
The user's password is made at run time and never printed.
Usage: admin_ownership_e2e.py <site-id>
"""
import json
import os
import secrets
import subprocess
import sys

here = os.path.dirname(os.path.abspath(__file__))
SITE_ARG = sys.argv[1]
sys.argv = ['smart_search_e2e.py', SITE_ARG]
ns = {'__file__': os.path.join(here, 'smart_search_e2e.py'), '__name__': 'harness'}
exec(open(ns['__file__']).read().split('plugins = sql(')[0], ns)
if ns['props'].get(f'builder.{SITE_ARG}.role', '').strip() != 'test':
    sys.exit(f'{SITE_ARG} is not a test site (builder.{SITE_ARG}.role=test); refusing to run.')
globals().update({k: ns[k] for k in ('sql', 't', 'php', 'admin_login', 'form_token', 'messages', 'Client', 'SITE', 'SITE_DIR', 'ADMIN_USER')})

USER = 'ao-limited'
TAG = 'e2e-ao'
GROUP_TITLE = 'e2e-admin-ownership'
results = []

GROUP = r"""
$g = \Joomla\CMS\Table\Table::getInstance('Usergroup');
$g->bind(['title' => $argv[1], 'parent_id' => 1]);
$g->check();
$g->store();
echo json_encode(['id' => (int) $g->id]);
"""

DROP_GROUP = r"""
$g = \Joomla\CMS\Table\Table::getInstance('Usergroup');
echo json_encode(['dropped' => $g->load((int) $argv[1]) && $g->delete((int) $argv[1])]);
"""

MAKE_USER = r"""
$u = new \Joomla\CMS\User\User();
$data = ['name' => 'E2E Ownership', 'username' => $argv[1], 'email' => 'ao-limited@example.com',
         'password' => $argv[2], 'password2' => $argv[2], 'groups' => [(int) $argv[3]], 'block' => 0, 'sendEmail' => 0];
$ok = $u->bind($data) && $u->save();
echo json_encode(['id' => $ok ? (int) $u->id : 0]);
"""

DROP_USER = r"""
$id = (int) \Joomla\CMS\User\UserHelper::getUserId($argv[1]);
echo json_encode(['dropped' => $id ? \Joomla\CMS\User\User::getInstance($id)->delete() : false]);
"""


def check(label, ok, detail=''):
    results.append(ok)
    print(('  PASS ' if ok else '  FAIL ') + label + (f'  [{detail}]' if detail else ''), flush=True)


def q(value):
    return "'" + str(value).replace("\\", "\\\\").replace("'", "\\'") + "'"


def limited_login(username, password):
    # admin_login looks for a Log out link, which this user's bare dashboard doesn't carry.
    c = Client()
    f = c.form(SITE + '/administrator/index.php', lambda f: f.get('option') == 'com_login')
    f.set('username', username)
    f.set('passwd', password)
    _, status, body = c.submit(f)
    if status != 200 or 'name="passwd"' in body:
        raise RuntimeError('limited login failed: ' + '; '.join(messages(body)))
    return c


def rules_of(name):
    return sql(f"SELECT rules FROM {t('assets')} WHERE name = {q(name)}")[0][0]


def grant(asset, action, gid):
    rules = json.loads(rules_of(asset) or '{}')
    rules.setdefault(action, {})[str(gid)] = 1
    sql(f"UPDATE {t('assets')} SET rules = {q(json.dumps(rules))} WHERE name = {q(asset)}")



TABLES = {
    'familyunit': ('cwmconnect_familyunit', 'familyunits'),
    'dirheader': ('cwmconnect_dirheader', 'dirheaders'),
    'kml': ('cwmconnect_kml', 'kmls'),
    'position': ('cwmconnect_position', 'positions'),
}
BASE = SITE + '/administrator/index.php?option=com_cwmconnect'
TEXT_COLS = {
    'familyunit': "description, metakey, metadesc, metadata, params",
    'dirheader': "description, metakey, metadesc, metadata, params",
    'kml': "metakey, metadesc, metadata, params, style",
    'position': "metakey, metadesc, metadata, params",
}


def insert_record(kind, name, owner):
    table, _ = TABLES[kind]
    cols = TEXT_COLS[kind]
    blanks = ', '.join(["''"] * len(cols.split(',')))
    sql(f"INSERT INTO {t(table)} (name, alias, created_by, {cols}) VALUES ('{name}', '{name}', {owner}, {blanks})")
    return int(sql(f"SELECT id FROM {t(table)} WHERE alias = '{name}'")[0][0])


def row(kind, rid):
    table, _ = TABLES[kind]
    r = sql(f"SELECT name, created_by FROM {t(table)} WHERE id = {rid}")
    return (r[0][0], int(r[0][1])) if r else None


def token_page(client, view):
    _, _, page = client.get(f'{BASE}&view={view}')
    return form_token(page)


def post(client, view, pairs):
    tok = token_page(client, view)
    _, status, body = client.post(BASE, pairs + [(tok, '1')])
    return status, body


def attack(client, kind, rid, uid):
    # The raw post carries created_by whether or not the form has the field.
    pairs = [('task', f'{kind}.save'), ('id', rid), ('jform[id]', rid), ('jform[name]', 'HACKED'), ('jform[created_by]', uid)]
    return post(client, TABLES[kind][1], pairs)


def reconcile_row(alias):
    sql(f"INSERT INTO {t('cwmconnect_details')} (name, lname, alias, email_to, address, suburb, state, postcode, published, access, display_in_directory, "
        f"params, sortname1, sortname2, sortname3, created_by_alias, metakey, metadesc, metadata, xreference, lat, lng, attribs, created, modified) "
        f"VALUES ('E2E Recon', 'Recon', '{alias}', '{alias}@example.com', '1 Test Road', 'Zanzibar', 'TN', '37212', 1, 1, 1, '{{}}', '', '', '', '', '', '', '{{}}', '', 0, 0, '', "
        f"UTC_TIMESTAMP(), UTC_TIMESTAMP())")
    return int(sql(f"SELECT id FROM {t('cwmconnect_details')} WHERE alias = '{alias}'")[0][0])


def recon_exists(rid):
    return sql(f"SELECT COUNT(*) FROM {t('cwmconnect_details')} WHERE id = {rid}")[0][0] == '1'


def cleanup(gid, root_rules, component_rules, special_rules):
    for table, _ in TABLES.values():
        sql(f"DELETE FROM {t(table)} WHERE alias LIKE '{TAG}%'")
    sql(f"DELETE FROM {t('cwmconnect_details')} WHERE alias LIKE '{TAG}%'; DELETE FROM {t('cwmconnect_feed_tokens')} WHERE label LIKE '{TAG}%'")
    try:
        php(DROP_USER, USER)
    except Exception as e:
        print('  (user drop:', str(e)[:200], ')')
    sql(f"DELETE m FROM {t('user_usergroup_map')} m JOIN {t('users')} u ON u.id = m.user_id WHERE u.username = '{USER}'; "
        f"DELETE FROM {t('users')} WHERE username = '{USER}'")
    sql(f"UPDATE {t('assets')} SET rules = {q(root_rules)} WHERE name = 'root.1'; "
        f"UPDATE {t('assets')} SET rules = {q(component_rules)} WHERE name = 'com_cwmconnect'; "
        f"UPDATE {t('viewlevels')} SET rules = {q(special_rules)} WHERE id = 3")
    if gid:
        try:
            php(DROP_GROUP, gid)
        except Exception as e:
            print('  (group drop:', str(e)[:200], ')')
    sql(f"DELETE FROM {t('usergroups')} WHERE title = '{GROUP_TITLE}'")


print('== Setup')
for leftover in sql(f"SELECT id FROM {t('usergroups')} WHERE title = '{GROUP_TITLE}'"):
    sql(f"DELETE FROM {t('user_usergroup_map')} WHERE group_id = {leftover[0]}; DELETE FROM {t('usergroups')} WHERE id = {leftover[0]}")
for table, _ in TABLES.values():
    sql(f"DELETE FROM {t(table)} WHERE alias LIKE '{TAG}%'")
sql(f"DELETE FROM {t('cwmconnect_details')} WHERE alias LIKE '{TAG}%'; DELETE FROM {t('cwmconnect_feed_tokens')} WHERE label LIKE '{TAG}%'")
root_rules, component_rules = rules_of('root.1'), rules_of('com_cwmconnect')
special_rules = sql(f"SELECT rules FROM {t('viewlevels')} WHERE id = 3")[0][0]
gid = 0
try:
    gid = php(GROUP, GROUP_TITLE)[0]['id']
    password = secrets.token_urlsafe(24)
    uid = php(MAKE_USER, USER, password, gid)[0]['id']
    check('the limited user and group exist', gid > 0 and uid > 0)
    grant('root.1', 'core.login.admin', gid)
    grant('com_cwmconnect', 'core.manage', gid)
    grant('com_cwmconnect', 'core.edit.own', gid)
    sql(f"UPDATE {t('viewlevels')} SET rules = {q(json.dumps(json.loads(special_rules) + [gid]))} WHERE id = 3")
    admin_id = int(sql(f"SELECT id FROM {t('users')} WHERE username = {q(ADMIN_USER)}")[0][0])
    limited = limited_login(USER, password)

    print("== Edit own: someone else's records")
    others = {k: insert_record(k, f'{TAG}-other-{k}', admin_id) for k in TABLES}
    for kind, rid in others.items():
        attack(limited, kind, rid, uid)
        check(f'{kind}: posting my own id as owner changes nothing', row(kind, rid) == (f'{TAG}-other-{kind}', admin_id), str(row(kind, rid)))

    print('== Edit own: my own records')
    mine = {k: insert_record(k, f'{TAG}-mine-{k}', uid) for k in TABLES}
    for kind in ('familyunit', 'dirheader'):
        pairs = [('task', f'{kind}.save'), ('id', mine[kind]), ('jform[id]', mine[kind]), ('jform[name]', f'{TAG}-mine-{kind}-new'),
                 ('jform[created_by]', admin_id)]
        post(limited, TABLES[kind][1], pairs)
        check(f'{kind}: my own record saves, and I stay its owner', row(kind, mine[kind]) == (f'{TAG}-mine-{kind}-new', uid), str(row(kind, mine[kind])))

    print('== Reconcile')
    grant('com_cwmconnect', 'core.edit', gid)
    r1, r2 = reconcile_row(f'{TAG}-recon-1'), reconcile_row(f'{TAG}-recon-2')
    post(limited, 'reconcile', [('task', 'reconcile.delete'), ('id', r1)])
    check('Edit without Delete: delete is refused, the row remains', recon_exists(r1))
    post(limited, 'reconcile', [('task', 'reconcile.merge'), ('id', r1), ('pc_person_id', 987654321)])
    check('Edit without Delete: merge is refused, the row stays hand-entered',
          sql(f"SELECT COUNT(*) FROM {t('cwmconnect_details')} WHERE id = {r1} AND pc_person_id IS NULL")[0][0] == '1')
    grant('com_cwmconnect', 'core.delete', gid)
    post(limited, 'reconcile', [('task', 'reconcile.delete'), ('id', r1)])
    check('Delete: delete works', not recon_exists(r1))
    post(limited, 'reconcile', [('task', 'reconcile.merge'), ('id', r2), ('pc_person_id', 987654321)])
    check('Delete and Edit: merge works',
          sql(f"SELECT COUNT(*) FROM {t('cwmconnect_details')} WHERE id = {r2} AND pc_person_id = 987654321")[0][0] == '1')

    print('== Feed tokens')
    grant('com_cwmconnect', 'core.create', gid)

    def tokens(label):
        return int(sql(f"SELECT COUNT(*) FROM {t('cwmconnect_feed_tokens')} WHERE label = '{label}'")[0][0])

    post(limited, 'feedtokens', [('task', 'feedtoken.save'), ('id', 0), ('jform[id]', 0), ('jform[label]', f'{TAG}-other'), ('jform[user_id]', admin_id)])
    check('a token for another user is refused', tokens(f'{TAG}-other') == 0)
    post(limited, 'feedtokens', [('task', 'feedtoken.save'), ('id', 0), ('jform[id]', 0), ('jform[label]', f'{TAG}-self'), ('jform[user_id]', uid)])
    check('a token for myself is made', tokens(f'{TAG}-self') == 1)
    grant('com_cwmconnect', 'core.admin', gid)
    post(limited, 'feedtokens', [('task', 'feedtoken.save'), ('id', 0), ('jform[id]', 0), ('jform[label]', f'{TAG}-admin'), ('jform[user_id]', admin_id)])
    check('with Configure, a token for another user is made', tokens(f'{TAG}-admin') == 1)
finally:
    cleanup(gid, root_rules, component_rules, special_rules)

print(f'{sum(results)} passed, {len(results) - sum(results)} failed')
sys.exit(0 if all(results) else 1)
