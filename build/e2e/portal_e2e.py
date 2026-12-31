#!/usr/bin/env python3
"""Live check that a My Profile save goes through the form's filters and rules.
Usage: portal_e2e.py <site-id>
"""
import hashlib
import os
import re
import sys

here = os.path.dirname(os.path.abspath(__file__))
SITE_ARG = sys.argv[1]
sys.argv = ['smart_search_e2e.py', SITE_ARG]
ns = {'__file__': os.path.join(here, 'smart_search_e2e.py'), '__name__': 'harness'}
exec(open(ns['__file__']).read().split('plugins = sql(')[0], ns)
globals().update({k: ns[k] for k in ('sql', 't', 'admin_login', 'site_login', 'admin_save_user', 'user_id', 'messages', 'PW', 'SITE_ID', 'SITE')})
results = []


def check(label, ok, detail=''):
    results.append(ok)
    print(('  PASS ' if ok else '  FAIL ') + label + (f'  [{detail}]' if detail else ''), flush=True)


def member(alias, name, address, uid, pc='NULL'):
    sql(f"DELETE FROM {t('cwmconnect_details')} WHERE alias = '{alias}'")
    return int(sql(f"INSERT INTO {t('cwmconnect_details')} (name, lname, alias, email_to, address, params, sortname1, sortname2, sortname3, "
                   f"created_by_alias, metakey, metadesc, metadata, xreference, lat, lng, attribs, published, access, display_in_directory, "
                   f"pc_person_id, user_id, created, modified) VALUES ('{name}', 'Zanzibar', '{alias}', '{alias}@example.com', '{address}', '{{}}', "
                   f"'', '', '', '', '', '', '{{}}', '', 0, 0, '', 1, 2, 1, {pc}, {uid}, UTC_TIMESTAMP(), UTC_TIMESTAMP()); "
                   f"SELECT LAST_INSERT_ID();")[0][0])


def column(mid, name):
    return sql(f"SELECT {name} FROM {t('cwmconnect_details')} WHERE id = {mid}")[0][0]


def portal_save(c, **changes):
    f = c.form(SITE + '/index.php?option=com_cwmconnect&view=myprofile', lambda f: 'myprofile.save' in f.action)
    for k, v in changes.items():
        f.set(f'jform[{k}]', v)
    _, status, body = c.submit(f)
    return status, messages(body)


def saved(msgs):
    return any('saved' in m.lower() for m in msgs) and not any(m.startswith(('warning', 'error', 'danger')) for m in msgs)


def translated(msgs):
    return msgs != [] and not any('COM_CWMCONNECT_' in m for m in msgs)


USERS = "('pv-manual', 'pv-synced')"


def feed_rows(uid, where='1=1'):
    return int(sql(f"SELECT COUNT(*) FROM {t('cwmconnect_feed_tokens')} WHERE user_id = {uid} AND {where}")[0][0])


def cleanup():
    sql(f"UPDATE {t('cwmconnect_details')} d JOIN {t('users')} u ON u.id = d.user_id SET d.user_id = NULL WHERE u.username IN {USERS}; "
        f"DELETE m FROM {t('user_usergroup_map')} m JOIN {t('users')} u ON u.id = m.user_id WHERE u.username IN {USERS}; "
        f"DELETE v FROM {t('cwmconnect_verified_emails')} v JOIN {t('users')} u ON u.id = v.user_id WHERE u.username IN {USERS}; "
        f"DELETE ft FROM {t('cwmconnect_feed_tokens')} ft JOIN {t('users')} u ON u.id = ft.user_id WHERE u.username IN {USERS}; "
        f"DELETE FROM {t('users')} WHERE username IN {USERS}; "
        f"DELETE FROM {t('cwmconnect_details')} WHERE alias IN {USERS}")


original_rules = sql(f"SELECT rules FROM {t('assets')} WHERE name = 'com_cwmconnect'")[0][0]
cleanup()
try:
    sql(f"UPDATE {t('assets')} SET rules = JSON_SET(rules, '$.\"cwmconnect.directory.map\"', JSON_OBJECT('2', 1)) WHERE name = 'com_cwmconnect'")
    admin = admin_login()
    for name in ('pv-manual', 'pv-synced'):
        admin_save_user(admin, 0, name=name, username=name, email=f'{name}-acct@example.com', password=PW, password2=PW)

    print(f'== {SITE_ID}: a member entered by hand')
    manual = member('pv-manual', 'Manual Zanzibar', '9 Elm St', user_id('pv-manual'))
    me = site_login('pv-manual', PW)
    _, _, page = me.get(SITE + '/index.php?option=com_cwmconnect&view=myprofile')
    check('the name fields say what they hold: full name, last name, family name',
          all(re.search(r'<label[^>]*>\s*' + label + r'\s*<', page) for label in ('Full name', 'Last name', 'Family name'))
          and 'First name' not in page and 'Display name' not in page)
    status, msgs = portal_save(me, sortname1='Sort A')
    check('an ordinary save works', saved(msgs) and column(manual, 'sortname1') == 'Sort A', f'HTTP {status} {msgs}')
    status, msgs = portal_save(me, address='<b>12</b> Elm <i>Street</i>')
    check('markup in a text field is stripped, as its filter says', saved(msgs) and column(manual, 'address') == '12 Elm Street',
          f"{msgs} {column(manual, 'address')!r}")
    status, msgs = portal_save(me, name='', sortname1='Sort B')
    check('an empty name is refused, as it is required', not saved(msgs) and translated(msgs) and column(manual, 'name') == 'Manual Zanzibar'
          and column(manual, 'sortname1') == 'Sort A', f"{msgs} {column(manual, 'name')!r}")
    status, msgs = portal_save(me, name='   ')
    check('a name of only spaces is refused, in words', not saved(msgs) and translated(msgs) and column(manual, 'name') == 'Manual Zanzibar',
          f"{msgs} {column(manual, 'name')!r}")
    # A refused save keeps what was typed in the form, so put the name back.
    status, msgs = portal_save(me, name='Manual Zanzibar', email_to='not-an-email')
    check('an email address that isn\'t one is refused', not saved(msgs) and translated(msgs)
          and column(manual, 'email_to') == 'pv-manual@example.com', f"{msgs} {column(manual, 'email_to')!r}")
    status, msgs = portal_save(me, name='Manual Zanzibar', email_to='pv-manual@example.com', display_in_directory='5')
    check('a directory setting that isn\'t yes or no is refused', not saved(msgs) and translated(msgs)
          and column(manual, 'display_in_directory') == '1', f"{msgs} {column(manual, 'display_in_directory')!r}")
    status, msgs = portal_save(me, name='Manual Zanzibar', email_to='pv-manual@example.com', display_in_directory='0')
    check('... and hiding from the directory still works', saved(msgs) and column(manual, 'display_in_directory') == '0', str(msgs))

    print('== a synced member')
    synced = member('pv-synced', 'Smith &amp; Jones', 'Unit <5> & Co', user_id('pv-synced'), pc=990601)
    sql(f"UPDATE {t('cwmconnect_details')} SET name = 'Smith & Jones' WHERE id = {synced}")
    me = site_login('pv-synced', PW)
    status, msgs = portal_save(me, sortname1='Sort S')
    check('a save as shown works, though its locked values hold what a filter would change', saved(msgs)
          and column(synced, 'sortname1') == 'Sort S' and column(synced, 'address') == 'Unit <5> & Co', f"HTTP {status} {msgs}")
    status, msgs = portal_save(me, name='Hacked Name')
    check('a changed locked field is still refused', not saved(msgs) and column(synced, 'name') == 'Smith & Jones', str(msgs))

    print('== a post without the CSRF token does nothing')
    uid = int(user_id('pv-manual'))
    me = site_login('pv-manual', PW)
    sql(f"UPDATE {t('cwmconnect_details')} SET sortname1 = 'Sort A', display_in_directory = 1 WHERE id = {manual}")
    # The form itself, posted with a changed value and no token.
    f = me.form(SITE + '/index.php?option=com_cwmconnect&view=myprofile', lambda f: 'myprofile.save' in f.action)
    f.fields = [x for x in f.fields if not re.fullmatch(r'[0-9a-f]{32}', x[0])]
    f.set('jform[sortname1]', 'Forged')
    f.set('jform[display_in_directory]', '0')
    _, status, body = me.submit(f)
    check('My Profile save without the token changes nothing', column(manual, 'sortname1') == 'Sort A'
          and column(manual, 'display_in_directory') == '1', f"{column(manual, 'sortname1')!r} {messages(body)}")
    check('... and the page says the token was invalid', any('token' in m.lower() for m in messages(body)), str(messages(body)))
    status, msgs = portal_save(me, sortname1='Sort Real')
    check('... while the real form, with its token, still saves', saved(msgs) and column(manual, 'sortname1') == 'Sort Real', str(msgs))

    digest = hashlib.sha256(b'pv-manual-pv-feed').hexdigest()
    sql(f"INSERT INTO {t('cwmconnect_feed_tokens')} (user_id, token_hash, label, created_at) VALUES ({uid}, '{digest}', 'pv-feed', UTC_TIMESTAMP())")
    fid = int(sql(f"SELECT id FROM {t('cwmconnect_feed_tokens')} WHERE token_hash = '{digest}'")[0][0])
    for task, extra in (('revokeKml', []), ('revokeKmlFeed', [['feed_id', str(fid)]]), ('regenerateKmlFeed', [['feed_id', str(fid)]])):
        _, status, body = me.post(SITE + f'/index.php?option=com_cwmconnect&task=myprofile.{task}', extra)
        check(f'myprofile.{task} without the token leaves the feed alone',
              feed_rows(uid, f'id = {fid} AND revoked_at IS NULL AND token_hash = \'{digest}\'') == 1 and feed_rows(uid) == 1,
              f'HTTP {status} {messages(body)}')
    before = feed_rows(uid)
    _, status, body = me.post(SITE + '/index.php?option=com_cwmconnect&task=myprofile.createKmlFeed', [['feed_label', 'forged']])
    check('myprofile.createKmlFeed without the token makes no feed', feed_rows(uid) == before, f'HTTP {status}')
    _, status, body = me.post(SITE + '/index.php?option=com_cwmconnect&task=members.kmlFeed', [['feed_label', 'forged']])
    check('members.kmlFeed without the token makes no feed and sends no KML',
          feed_rows(uid) == before and '<kml' not in body, f'HTTP {status}')
    f = me.form(SITE + '/index.php?option=com_cwmconnect&view=myprofile', lambda f: 'myprofile.revokeKml' in f.action)
    me.submit(f)
    check('... while the real revoke form, with its token, still revokes', feed_rows(uid, 'revoked_at IS NOT NULL') == 1, '')
finally:
    sql(f"UPDATE {t('assets')} SET rules = '" + original_rules.replace("\\", "\\\\").replace("'", "\\'") + "' WHERE name = 'com_cwmconnect'")
    cleanup()

print(f'{sum(results)} passed, {len(results) - sum(results)} failed')
sys.exit(0 if all(results) else 1)
