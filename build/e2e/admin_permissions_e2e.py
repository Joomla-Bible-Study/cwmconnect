#!/usr/bin/env python3
"""Live check that revoking a feed and running the geocoder need their own permissions.

A backend user in a throwaway group may log in to the administrator and manage
the component, and nothing more. That user's revoke and geocode requests are
refused (the geocoder's answer is JSON with HTTP 403) and change nothing. Granting the group "Edit state" lets
it revoke, granting "Edit" lets it geocode. A Super User
does both. The user's password is made at run time and never printed.
Usage: admin_permissions_e2e.py <site-id>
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

USER = 'ap-limited'
ALIAS = 'e2e-ap-geo'
GROUP_TITLE = 'e2e-admin-permissions'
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
$data = ['name' => 'E2E Limited', 'username' => $argv[1], 'email' => 'ap-limited@example.com',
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


def feed_active(fid):
    return sql(f"SELECT revoked_at IS NULL FROM {t('cwmconnect_feed_tokens')} WHERE id = {fid}")[0][0] == '1'


def reset_feed(fid):
    sql(f"UPDATE {t('cwmconnect_feed_tokens')} SET revoked_at = NULL WHERE id = {fid}")


def coordinates(mid):
    return tuple(float(v) for v in sql(f"SELECT lat, lng FROM {t('cwmconnect_details')} WHERE id = {mid}")[0])


def revoke(client, fid):
    _, _, page = client.get(SITE + '/administrator/index.php?option=com_cwmconnect&view=feedtokens')
    _, status, _ = client.post(SITE + '/administrator/index.php?option=com_cwmconnect',
                               [('task', 'feedtokens.revoke'), ('cid[]', fid), ('boxchecked', '1'), (form_token(page), '1')])
    return status


def geocode(client, task, member_id):
    _, _, page = client.get(SITE + '/administrator/index.php?option=com_cwmconnect&view=geostatus')
    _, status, body = client.post(SITE + '/administrator/index.php?option=com_cwmconnect',
                                  [('task', task), ('id', member_id), (form_token(page), '1')])
    try:
        return status, json.loads(body)
    except ValueError:
        return status, None


BUTTON = 'data-geoupdate-open'
PANEL = 'id="geoupdatePanel"'


def geostatus_page(client):
    _, status, page = client.get(SITE + '/administrator/index.php?option=com_cwmconnect&view=geostatus')
    return status, page


def cleanup(gid, root_rules, component_rules, special_rules):
    sql(f"DELETE FROM {t('cwmconnect_feed_tokens')} WHERE label = 'e2e-admin-permissions'; "
        f"DELETE FROM {t('cwmconnect_details')} WHERE alias = '{ALIAS}'")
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
# Anything a stopped earlier run left.
for leftover in sql(f"SELECT id FROM {t('usergroups')} WHERE title = '{GROUP_TITLE}'"):
    sql(f"DELETE FROM {t('user_usergroup_map')} WHERE group_id = {leftover[0]}; DELETE FROM {t('usergroups')} WHERE id = {leftover[0]}")
sql(f"DELETE FROM {t('cwmconnect_feed_tokens')} WHERE label = 'e2e-admin-permissions'; DELETE FROM {t('cwmconnect_details')} WHERE alias = '{ALIAS}'")
root_rules, component_rules = rules_of('root.1'), rules_of('com_cwmconnect')
# The administrator toolbar is a module shown to the Special level (Manager and
# above); the throwaway group joins it, as a real backend group would be.
special_rules = sql(f"SELECT rules FROM {t('viewlevels')} WHERE id = 3")[0][0]
gid = 0
try:
    gid = php(GROUP, GROUP_TITLE)[0]['id']
    password = secrets.token_urlsafe(24)
    uid = php(MAKE_USER, USER, password, gid)[0]['id']
    check('the limited user and group exist', gid > 0 and uid > 0)
    grant('root.1', 'core.login.admin', gid)
    grant('com_cwmconnect', 'core.manage', gid)
    sql(f"UPDATE {t('viewlevels')} SET rules = {q(json.dumps(json.loads(special_rules) + [gid]))} WHERE id = 3")

    sql(f"INSERT INTO {t('cwmconnect_details')} (name, lname, alias, email_to, address, suburb, state, postcode, published, access, display_in_directory, "
        f"params, sortname1, sortname2, sortname3, created_by_alias, metakey, metadesc, metadata, xreference, lat, lng, attribs, created, modified) "
        f"VALUES ('E2E Geo', 'Geo', '{ALIAS}', 'ap-geo@example.com', '1 Test Road', 'Zanzibar', 'TN', '37212', 1, 1, 1, '{{}}', '', '', '', '', '', '', '{{}}', '', 0, 0, '', "
        f"UTC_TIMESTAMP(), UTC_TIMESTAMP())")
    member = int(sql(f"SELECT id FROM {t('cwmconnect_details')} WHERE alias = '{ALIAS}'")[0][0])
    admin_id = int(sql(f"SELECT id FROM {t('users')} WHERE username = {q(ADMIN_USER)}")[0][0])
    sql(f"INSERT INTO {t('cwmconnect_feed_tokens')} (user_id, token_hash, label, created_at) VALUES ({admin_id}, SHA2('e2e-admin-permissions', 256), 'e2e-admin-permissions', UTC_TIMESTAMP())")
    feed = int(sql(f"SELECT id FROM {t('cwmconnect_feed_tokens')} WHERE label = 'e2e-admin-permissions'")[0][0])

    limited = limited_login(USER, password)
    superuser = admin_login()
    NOBODY = 999999999  # no such member: the geocoder has nothing to look up, so no outside request is made

    print('== A user who may only manage the component')
    status = revoke(limited, feed)
    check('revoking a feed is refused with 403', status == 403, f'HTTP {status}')
    check('the feed is still active', feed_active(feed))
    for task in ('geoupdate.start', 'geoupdate.slice'):
        status, answer = geocode(limited, task, member)
        check(f'{task} answers 403 as JSON, success false', status == 403 and answer is not None and answer.get('success') is False and bool(answer.get('message')),
              f'HTTP {status} {answer}')
    check("no member's coordinates changed", coordinates(member) == (0.0, 0.0), str(coordinates(member)))
    status, page = geostatus_page(limited)
    check('the Geostatus page shows no geocode button or panel', status == 200 and BUTTON not in page and PANEL not in page, f'HTTP {status}')

    print('== Edit state alone')
    grant('com_cwmconnect', 'core.edit.state', gid)
    status = revoke(limited, feed)
    check('revoking works', status == 200 and not feed_active(feed), f'HTTP {status}')
    reset_feed(feed)
    status, answer = geocode(limited, 'geoupdate.start', member)
    check('geocoding is still refused', status == 403 and answer is not None and answer.get('success') is False, f'HTTP {status}')

    print('== Edit')
    grant('com_cwmconnect', 'core.edit', gid)
    status, page = geostatus_page(limited)
    check('the Geostatus toolbar shows the geocode button', status == 200 and BUTTON in page and PANEL in page, f'HTTP {status} ' + str(messages(page)))
    for task in ('geoupdate.start', 'geoupdate.slice'):
        status, answer = geocode(limited, task, NOBODY)
        check(f'{task} runs', status == 200 and answer is not None and answer.get('success') is True, f'HTTP {status} {answer}')

    print('== A Super User')
    status, page = geostatus_page(superuser)
    check('sees the geocode button and its panel', status == 200 and BUTTON in page and PANEL in page, f'HTTP {status}')
    reset_feed(feed)
    status = revoke(superuser, feed)
    check('revokes a feed', status == 200 and not feed_active(feed), f'HTTP {status}')
    for task in ('geoupdate.start', 'geoupdate.slice'):
        status, answer = geocode(superuser, task, NOBODY)
        check(f'{task} runs', status == 200 and answer is not None and answer.get('success') is True, f'HTTP {status} {answer}')
finally:
    cleanup(gid, root_rules, component_rules, special_rules)

print(f'{sum(results)} passed, {len(results) - sum(results)} failed')
sys.exit(0 if all(results) else 1)
