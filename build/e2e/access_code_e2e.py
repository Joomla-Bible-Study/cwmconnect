#!/usr/bin/env python3
"""Live check of the shared access code's guessing limits: five wrong codes lock
the account whatever session it signs in with, another account is not locked, the
right code works once the window has passed, twenty wrong codes from one address
lock every account on it, the action log records wrong codes and lockouts without
the code, Options refuses a code under eight characters, and a short code already
stored cannot be redeemed.

The site's own settings are put back afterwards.
Usage: access_code_e2e.py <site-id>
"""
import json
import os
import re
import secrets
import sys

here = os.path.dirname(os.path.abspath(__file__))
SITE_ARG = sys.argv[1] if len(sys.argv) > 1 else ''
sys.argv = ['smart_search_e2e.py', SITE_ARG]
ns = {'__file__': os.path.join(here, 'smart_search_e2e.py'), '__name__': 'harness'}
exec(open(ns['__file__']).read().split('plugins = sql(')[0], ns)
globals().update({k: ns[k] for k in ('sql', 't', 'admin_login', 'site_login', 'admin_save_user', 'user_id',
                                     'messages', 'SITE_ID', 'SITE', 'SITE_DIR')})

PW = 'Ac1-' + secrets.token_urlsafe(14)  # made for this run, never printed
USERS = ('ac-ann', 'ac-bea', 'ac-cy', 'ac-dee')
CODE = 'KT7P-2XQM'
GROUP = 3        # Author: in the Special view level, which this run makes the member level
LEVEL = 3
COMPONENT = "element = 'com_cwmconnect' AND type = 'component'"
BACKUP = os.path.join(SITE_DIR, 'tmp', 'access-code-e2e-params.json')
results = []


def check(label, ok, detail=''):
    results.append(ok)
    print(('  PASS ' if ok else '  FAIL ') + label + (f'  [{detail}]' if detail else ''), flush=True)


def q(value):
    return "'" + str(value).replace("\\", "\\\\").replace("'", "\\'") + "'"


def params():
    return json.loads(sql(f"SELECT params FROM {t('extensions')} WHERE {COMPONENT}")[0][0] or '{}')


def set_params(p):
    sql(f"UPDATE {t('extensions')} SET params = {q(json.dumps(p))} WHERE {COMPONENT}")


def attempts(where='1=1'):
    try:
        return int(sql(f"SELECT COUNT(*) FROM {t('cwmconnect_redeem_attempts')} WHERE {where}")[0][0])
    except RuntimeError:
        return -1  # the table is not there: this build keeps the count in the session


def in_group(uid):
    return sql(f"SELECT 1 FROM {t('user_usergroup_map')} WHERE user_id = {uid} AND group_id = {GROUP}") != []


def submit(c, code):
    """Post a code through the real form; the words the page answers with."""
    f = c.form(SITE + '/index.php?option=com_cwmconnect&view=redeem', lambda f: 'redeem.submit' in f.action)
    f.set('access_code', code)
    _, _, body = c.submit(f)
    return ' | '.join(messages(body))


def verdict(text):
    if 'now have access' in text:
        return 'accepted'
    if 'Too many attempts' in text:
        return 'locked'
    if 'not accepted' in text:
        return 'rejected'
    if 'not currently in use' in text:
        return 'unavailable'
    return text or 'nothing'


def cleanup():
    names = '(' + ', '.join(q(u) for u in USERS) + ')'
    sql(f"DELETE l FROM {t('action_logs')} l JOIN {t('users')} u ON u.id = l.user_id WHERE u.username IN {names} AND l.extension = 'com_cwmconnect.redeem'; "
        f"DELETE m FROM {t('user_usergroup_map')} m JOIN {t('users')} u ON u.id = m.user_id WHERE u.username IN {names}; "
        f"DELETE FROM {t('users')} WHERE username IN {names}")
    if attempts() >= 0:
        sql(f"DELETE FROM {t('cwmconnect_redeem_attempts')}")


original = params()
os.makedirs(os.path.dirname(BACKUP), exist_ok=True)
with open(BACKUP, 'w') as fh:
    json.dump(original, fh)
cleanup()
try:
    admin = admin_login()
    for name in USERS:
        admin_save_user(admin, 0, name=name, username=name, email=f'{name}@example.com', password=PW, password2=PW)
    uid = {name: int(user_id(name)) for name in USERS}
    set_params({**original, 'access_code_enabled': 1, 'access_code': CODE, 'access_code_group': GROUP,
                'access_code_expires': '', 'member_access': LEVEL})

    print(f'== {SITE_ID}: five wrong codes lock the account, in any session')
    ann = site_login('ac-ann', PW)
    first = [verdict(submit(ann, f'WRNG-{n}ABC')) for n in range(5)]
    check('five wrong codes are each turned away', first == ['rejected'] * 5, str(first))
    check('the sixth try, even with the right code, is locked', verdict(submit(ann, CODE)) == 'locked')
    check('... and the account did not get the group', not in_group(uid['ac-ann']))
    ann2 = site_login('ac-ann', PW)
    check('signing out and in again does not reset the count', verdict(submit(ann2, CODE)) == 'locked')
    parallel = site_login('ac-ann', PW)
    check('a parallel session is locked too', verdict(submit(parallel, CODE)) == 'locked')
    check('five failures are on record, in the database', attempts(f"user_id = {uid['ac-ann']}") == 5, str(attempts(f"user_id = {uid['ac-ann']}")))

    print('== another account is not locked')
    bea = site_login('ac-bea', PW)
    check('another account\'s wrong code is just rejected', verdict(submit(bea, 'WRNG-0000')) == 'rejected')
    check('its right code works', verdict(submit(bea, CODE)) == 'accepted')
    check('... and puts it in the group', in_group(uid['ac-bea']))
    check('... and its failures are forgotten', attempts(f"user_id = {uid['ac-bea']}") == 0, str(attempts(f"user_id = {uid['ac-bea']}")))

    print('== the window passes')
    if attempts() >= 0:
        sql(f"UPDATE {t('cwmconnect_redeem_attempts')} SET attempted_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 20 MINUTE) WHERE user_id = {uid['ac-ann']}")
    else:
        sql(f"DELETE FROM {t('user_usergroup_map')} WHERE user_id = {uid['ac-ann']} AND group_id = {GROUP}")
    ann3 = site_login('ac-ann', PW)
    check('after 15 minutes the right code is accepted', verdict(submit(ann3, CODE)) == 'accepted')
    check('... and the account is in the group', in_group(uid['ac-ann']))

    print('== one address is limited across accounts')
    cy = site_login('ac-cy', PW)
    submit(cy, 'WRNG-0000')  # one wrong code shows which address the site sees
    ips = [r[0] for r in sql(f"SELECT DISTINCT ip FROM {t('cwmconnect_redeem_attempts')} WHERE user_id = {uid['ac-cy']}")] if attempts() >= 0 else []
    ip = ips[0] if ips else ''
    sql(f"DELETE FROM {t('cwmconnect_redeem_attempts')} WHERE user_id = {uid['ac-cy']}") if ip else None
    if ip:
        sql(f"INSERT INTO {t('cwmconnect_redeem_attempts')} (user_id, ip, attempted_at) VALUES "
            + ', '.join(f"(0, {q(ip)}, UTC_TIMESTAMP())" for _ in range(20)))
        check('twenty wrong codes from this address lock an account that has not failed once', verdict(submit(cy, CODE)) == 'locked')
        check('... without granting the group', not in_group(uid['ac-cy']))
        sql(f"DELETE FROM {t('cwmconnect_redeem_attempts')} WHERE user_id = 0")
        check('once they age out, it is accepted', verdict(submit(cy, CODE)) == 'accepted')
    else:
        check('(the address limit needs the new table)', False, 'no attempts table')

    print('== the action log')
    rows = sql(f"SELECT message_language_key, message FROM {t('action_logs')} WHERE extension = 'com_cwmconnect.redeem' AND user_id = {uid['ac-ann']}")
    keys = [r[0] for r in rows]
    check('wrong codes are logged', keys.count('COM_CWMCONNECT_ACTIONLOG_REDEEM_FAILED') == 5, str(keys))
    check('lockouts are logged', 'COM_CWMCONNECT_ACTIONLOG_REDEEM_LOCKED' in keys)
    check('no log row holds a code', not any('WRNG' in r[1] or CODE in r[1] or CODE.replace('-', '') in r[1] for r in rows))

    print('== Options refuses a short code')
    def options(code, enabled='1'):
        f = admin.form(SITE + '/administrator/index.php?option=com_config&view=component&component=com_cwmconnect',
                       lambda f: f.attrs.get('id') == 'component-form')
        f.set('jform[access_code_enabled]', enabled)
        f.set('jform[access_code]', code)
        f.set('task', 'component.apply')
        _, status, body = admin.submit(f)
        return status, messages(body)

    status, msgs = options('AB-12')
    check('a 4-character code is refused, with a reason', any('at least 8' in m for m in msgs), str(msgs))
    check('... and not saved', params().get('access_code') == CODE, str(params().get('access_code')))
    status, msgs = options('ab12 cd3')
    check('seven characters are refused too', any('at least 8' in m for m in msgs) and params().get('access_code') == CODE, str(msgs))
    status, msgs = options('NEW9-4RTZ')
    check('an 8-character code saves', params().get('access_code') == 'NEW9-4RTZ', str(msgs))
    status, msgs = options('', '0')
    check('with the feature off, no code is fine', params().get('access_code_enabled') in ('0', 0) and params().get('access_code') in ('', None), str(msgs))

    print('== a short code already stored cannot be redeemed')
    set_params({**params(), 'access_code_enabled': 1, 'access_code': 'AB12', 'access_code_group': GROUP, 'member_access': LEVEL})
    dee = site_login('ac-dee', PW)
    got = verdict(submit(dee, 'AB12')) if 'redeem.submit' in dee.get(SITE + '/index.php?option=com_cwmconnect&view=redeem')[2] else 'unavailable'
    check('the old short code is not accepted', got in ('unavailable', 'rejected') and not in_group(uid['ac-dee']), got)
    _, _, page = dee.get(SITE + '/index.php?option=com_cwmconnect&view=redeem')
    check('the form is not offered', 'redeem.submit' not in page)
    page = admin.get(SITE + '/administrator/index.php?option=com_config&view=component&component=com_cwmconnect')[2]
    check('Options says why', 'Too short' in page)
finally:
    set_params(original)
    cleanup()
    if os.path.exists(BACKUP):
        os.remove(BACKUP)

print(f'\n{sum(results)} passed, {results.count(False)} failed')
sys.exit(0 if all(results) else 1)
