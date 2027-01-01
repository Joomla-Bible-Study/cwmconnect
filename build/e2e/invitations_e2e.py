#!/usr/bin/env python3
"""Live check of invitations: an administrator emails members whose directory
email no other entry has, and the link lets them make an account, or sign in to
theirs, linked to their entry.

Ann, Bea, Cy, Dee and Eve can be invited; the Twins share an address, Kit is a
child, Hal is linked already and Olly is unpublished. Ann makes an account with
site registration switched off, after a weak password is refused. Bea already
has an account and signs in first. Cy's link expires, is replaced by a resend,
and stops working while his address or his entry's link changes; then he is
erased. Under a stricter member view level, Dee makes an account and Eve links
the account she is signed in to, and both open the directory at once. Also:
opening a link changes nothing, only the token's hash is kept, a task can't
ride a public view past the member wall, accounts and erasures take their
invitations with them, and nothing shows a language key.
Usage: invitations_e2e.py <site-id>
"""
import base64
import hashlib
import html
import json
import os
import re
import subprocess
import sys
import time

here = os.path.dirname(os.path.abspath(__file__))
SITE_ARG = sys.argv[1] if len(sys.argv) > 1 else ''
sys.argv = ['smart_search_e2e.py', SITE_ARG]
ns = {'__file__': os.path.join(here, 'smart_search_e2e.py'), '__name__': 'harness'}
exec(open(ns['__file__']).read().split('plugins = sql(')[0], ns)
globals().update({k: ns[k] for k in ('sql', 't', 'php', 'admin_login', 'site_login', 'admin_save_user', 'user_id',
                                     'messages', 'form_token', 'PW', 'SITE_ID', 'SITE', 'SITE_DIR', 'Client')})

# This site's own Mailpit: the shared helpers were set up for whichever site they last read.
ns['MAILPIT'] = json.loads(subprocess.run(['ddev', 'describe', '-j'], cwd=SITE_DIR, capture_output=True, text=True).stdout)['raw']['mailpit_url']
mail_api, clear_mail = ns['mail_api'], ns['clear_mail']

ACCOUNTS = {'iv-holder': 'iv-holder@example.com', 'iv-bea': 'iv-bea@example.com',
            'iv-eve-acct': 'iv-eve-acct@example.com', 'iv-other': 'iv-other@example.com'}
MADE = ('iv-ann', 'iv-dee')  # accounts the invitation form makes
ALIASES = ('iv-ann', 'iv-bea', 'iv-cy', 'iv-dee', 'iv-eve', 'iv-fay', 'iv-twin-a', 'iv-twin-b', 'iv-kit', 'iv-held', 'iv-off')
COMPONENT = "element = 'com_cwmconnect' AND type = 'component'"
USERS_COMPONENT = "element = 'com_users' AND type = 'component'"
STRICT_GROUP, STRICT_LEVEL = 3, 3  # Author, and the Special view level that includes it
SUBJECT = 'your church directory account'
results = []

ERASE = r"""
use CWM\Component\Cwmconnect\Administrator\Service\Pc\CachedPhotos;
use CWM\Component\Cwmconnect\Administrator\Service\Privacy\DatabasePrivacySuppressions;
use CWM\Component\Cwmconnect\Administrator\Service\Privacy\MemberErasure;
new MemberErasure($db, new DatabasePrivacySuppressions($db), new CachedPhotos(JPATH_ROOT . '/media/com_cwmconnect/photos', \CWM\Component\Cwmconnect\Administrator\Service\Pc\PhotoFileNames::forSite('person')), $index)->erase((int) $argv[1]);
echo json_encode(['erased' => (int) $argv[1]]);
"""


def check(label, ok, detail=''):
    results.append(ok)
    print(('  PASS ' if ok else '  FAIL ') + label + (f'  [{detail}]' if detail else ''), flush=True)


def q(value):
    return "'" + str(value).replace("\\", "\\\\").replace("'", "\\'") + "'"


def member(alias, name, email, uid='NULL', child=0, published=1):
    return int(sql(f"INSERT INTO {t('cwmconnect_details')} (name, lname, alias, email_to, telephone, mobile, address, suburb, state, postcode, "
                   f"funitid, user_id, hidden_fields, params, sortname1, sortname2, sortname3, created_by_alias, metakey, metadesc, metadata, "
                   f"xreference, lat, lng, attribs, published, access, display_in_directory, is_child, created, modified) VALUES ({q(name)}, 'Invitee', "
                   f"{q(alias)}, {q(email)}, '555-0121', '555-0122', '3 Invite Way', 'Zanzibar', 'TN', '37212', 0, {uid}, '', '{{}}', "
                   f"'', '', '', '', '', '', '{{}}', '', 0, 0, '', {published}, 2, 1, {child}, UTC_TIMESTAMP(), UTC_TIMESTAMP()); "
                   f"SELECT LAST_INSERT_ID();")[0][0])


def column(table, where, name):
    rows = sql(f"SELECT CONCAT('[', IFNULL({name}, 'NULL'), ']') FROM {t(table)} WHERE {where}")
    return rows[0][0][1:-1] if rows else None


def invitations(mid):
    return sql(f"SELECT id, token_hash, CONCAT('[', IFNULL(accepted, 'NULL'), ']'), user_id FROM {t('cwmconnect_invitations')} WHERE member_id = {mid} ORDER BY id")


def mails(to):
    found = []
    for m in mail_api('/api/v1/messages?limit=200')['messages']:
        if to.lower() in [r['Address'].lower() for r in m['To']]:
            found.append({'subject': m['Subject'], 'text': mail_api('/api/v1/message/' + m['ID'])['Text']})
    return found


def wait_token(to, after=(), timeout=20):
    """The token in the newest invitation mailed to this address that isn't one of `after`."""
    end = time.time() + timeout
    while time.time() < end:
        for m in mails(to):
            found = re.search(r'token=([0-9a-f]{64})', m['text'])
            if SUBJECT in m['subject'] and found and found.group(1) not in after:
                return found.group(1), m
        time.sleep(1)
    return None, None


def link(token):
    return SITE + '/index.php?option=com_cwmconnect&view=invitation&token=' + token


def send(admin, *mids):
    _, _, page = admin.get(SITE + '/administrator/index.php?option=com_cwmconnect&view=invitations&list[limit]=0')
    _, status, body = admin.post(SITE + '/administrator/index.php?option=com_cwmconnect',
                                 [('task', 'invitations.send'), (form_token(page), '1')] + [('cid[]', m) for m in mids])
    return messages(body) or [f'HTTP {status}']


def accept_form(c, token):
    return c.form(link(token), lambda f: f.attrs.get('id') == 'invitation-form')


def create_account(c, token, username, password):
    f = accept_form(c, token)
    for name, value in (('jform[username]', username), ('jform[password1]', password), ('jform[password2]', password)):
        if f.get(name) is None:
            raise RuntimeError(f'the form has no {name}')
        f.set(name, value)
    return c.submit(f)


def in_words(texts):
    return texts != [] and not any(re.search(r'\b(COM|JFIELD|JLIB|PLG)_[A-Z_]+\b', x) for x in texts)


def cleanup(member_ids=(), user_ids=()):
    names = '(' + ', '.join(q(u) for u in list(ACCOUNTS) + list(MADE)) + ')'
    aliases = '(' + ', '.join(q(a) for a in ALIASES) + ')'
    mids = ', '.join(str(i) for i in member_ids) or '0'
    uids = ', '.join(str(i) for i in user_ids) or '0'
    sql(f"DELETE i FROM {t('cwmconnect_invitations')} i JOIN {t('cwmconnect_details')} d ON d.id = i.member_id WHERE d.alias IN {aliases}; "
        f"DELETE FROM {t('cwmconnect_invitations')} WHERE member_id IN ({mids}) OR email LIKE 'iv-%@example.com'; "
        f"DELETE v FROM {t('cwmconnect_verified_emails')} v JOIN {t('users')} u ON u.id = v.user_id WHERE u.username IN {names}; "
        f"DELETE m FROM {t('user_usergroup_map')} m JOIN {t('users')} u ON u.id = m.user_id WHERE u.username IN {names} OR u.id IN ({uids}); "
        f"DELETE FROM {t('users')} WHERE username IN {names} OR id IN ({uids}); "
        f"DELETE FROM {t('cwmconnect_details')} WHERE alias IN {aliases} OR id IN ({mids})")


original_params = sql(f"SELECT params FROM {t('extensions')} WHERE {COMPONENT}")[0][0]
original_users = sql(f"SELECT params FROM {t('extensions')} WHERE {USERS_COMPONENT}")[0][0]
log_start = int(sql(f"SELECT IFNULL(MAX(id), 0) FROM {t('action_logs')}")[0][0])
cleanup()
created, uid = [], {}
try:
    print(f'== {SITE_ID}: setting up Ann, Bea, Cy, Dee, Eve, the Twins, Kit, Hal and Olly')
    admin = admin_login()
    sql(f"UPDATE {t('extensions')} SET params = JSON_SET(IF(JSON_VALID(params), params, '{{}}'), '$.member_access', '2', '$.member_group', '') WHERE {COMPONENT}; "
        f"UPDATE {t('extensions')} SET params = JSON_SET(IF(JSON_VALID(params), params, '{{}}'), '$.allowUserRegistration', '0') WHERE {USERS_COMPONENT}")
    for name, email in ACCOUNTS.items():
        admin_save_user(admin, 0, name=name.replace('iv-', '').title() + ' Invitee', username=name, email=email, password=PW, password2=PW)
    uid = {name: int(user_id(name)) for name in ACCOUNTS}
    ann = member('iv-ann', 'Ann Invitee', 'iv-ann@example.com')
    bea = member('iv-bea', 'Bea Invitee', 'iv-bea@example.com')
    cy = member('iv-cy', 'Cy Invitee', 'iv-cy@example.com')
    dee = member('iv-dee', 'Dee Invitee', 'iv-dee@example.com')
    eve = member('iv-eve', 'Eve Invitee', 'iv-eve@example.com')
    fay = member('iv-fay', 'Fay Invitee', 'iv-fay@example.com')
    twin_a = member('iv-twin-a', 'Tam Twin', 'iv-shared@example.com')
    twin_b = member('iv-twin-b', 'Tia Twin', 'iv-shared@example.com')
    kit = member('iv-kit', 'Kit Invitee', 'iv-kit@example.com', child=1)
    held = member('iv-held', 'Hal Invitee', 'iv-held@example.com', uid=uid['iv-holder'])
    off = member('iv-off', 'Olly Invitee', 'iv-off@example.com', published=0)
    created = [ann, bea, cy, dee, eve, fay, twin_a, twin_b, kit, held, off]
    clear_mail()

    print('== who can be invited')
    _, status, page = admin.get(SITE + '/administrator/index.php?option=com_cwmconnect&view=invitations&list[limit]=0')
    can = ('Ann Invitee', 'Bea Invitee', 'Cy Invitee', 'Dee Invitee', 'Eve Invitee', 'Fay Invitee')
    cannot = ('Tam Twin', 'Tia Twin', 'Kit Invitee', 'Hal Invitee', 'Olly Invitee')
    check('the list has the six who can be invited', all(n in page for n in can), f'HTTP {status} missing {[n for n in can if n not in page]}')
    check('... and not a shared address, a child, a linked entry or an unpublished one', not any(n in page for n in cannot),
          str([n for n in cannot if n in page]))
    check('... it marks Bea, who has an account', 'Has an account' in page)
    check('... in words', 'COM_CWMCONNECT_INVITATION' not in page)

    print('== sending')
    msgs = send(admin, ann, twin_a, kit, held, off, bea, cy, dee, eve)
    check('five are sent, four refused', any('5 invitations sent' in m for m in msgs) and any('4 of those selected' in m for m in msgs), str(msgs))
    stored = {mid: invitations(mid) for mid in (ann, bea, cy, dee, eve, twin_a, kit, held, off)}
    check('one invitation each for the five, none for the others',
          all(len(stored[m]) == 1 for m in (ann, bea, cy, dee, eve)) and not any(stored[m] for m in (twin_a, kit, held, off)), str({k: len(v) for k, v in stored.items()}))
    token, mail = wait_token('iv-ann@example.com')
    check('Ann is emailed, with a link to her invitation, in words',
          token is not None and 'view=invitation' in mail['text'] and '{' not in mail['text'] and 'COM_CWMCONNECT' not in mail['text'],
          (mail or {}).get('subject', 'no mail'))
    kept = stored[ann][0][1] if stored[ann] else ''
    check('only the hash of the link\'s token is kept', token is not None and kept == hashlib.sha256(token.encode()).hexdigest() and token not in kept)
    _, _, page = admin.get(SITE + '/administrator/index.php?option=com_cwmconnect&view=invitations&list[limit]=0')
    check('the list no longer shows them as not invited', 'Ann Invitee' not in page and 'Eve Invitee' not in page)

    print('== Ann makes an account, with registration switched off')
    guest = Client()
    _, s1, p1 = guest.get(link(token))
    _, s2, p2 = guest.get(link(token))
    check('opening the link twice changes nothing', 'invitation-form' in p1 and 'invitation-form' in p2 and invitations(ann)[0][2] == '[NULL]',
          f'HTTP {s1}/{s2}')
    check('... it names her entry and the address', 'Ann Invitee' in p1 and 'iv-ann@example.com' in p1 and 'COM_CWMCONNECT_INVITATION' not in p1)
    _, status, body = create_account(Client(), token, 'iv-ann', 'short')
    msgs = messages(body)
    check('a weak password is refused, in words', in_words(msgs) and not sql(f"SELECT id FROM {t('users')} WHERE username = 'iv-ann'")
          and invitations(ann)[0][2] == '[NULL]', str(msgs))
    _, status, body = create_account(guest, token, 'iv-ann', PW)
    msgs = messages(body)
    ann_uid = int((sql(f"SELECT id FROM {t('users')} WHERE username = 'iv-ann'") or [['0']])[0][0])
    check('her account is made, active, with the invited address', ann_uid > 0
          and column('users', f'id = {ann_uid}', 'block') == '0' and column('users', f'id = {ann_uid}', 'email') == 'iv-ann@example.com', str(msgs))
    check('... linked to her entry', column('cwmconnect_details', f'id = {ann}', 'user_id') == str(ann_uid))
    check('... the invitation is used, by her', invitations(ann)[0][2] != '[NULL]' and invitations(ann)[0][3] == str(ann_uid))
    check('... her address counts as proven', bool(sql(f"SELECT 1 FROM {t('cwmconnect_verified_emails')} WHERE user_id = {ann_uid} AND source = 'invitation'")))
    check('... and she lands on My Profile, signed in, welcomed in words', 'user.logout' in body and 'Ann Invitee' in body
          and any('Welcome' in m for m in msgs) and in_words(msgs), str(msgs))
    _, _, again = Client().get(link(token))
    check('the link can\'t be used again', 'invitation-form' not in again and "can't be used" in again)

    print('== Cy: expired, replaced, changed, linked, then erased')
    cy_token, _ = wait_token('iv-cy@example.com')
    sql(f"UPDATE {t('cwmconnect_invitations')} SET expires = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE member_id = {cy}")
    _, _, page = Client().get(link(cy_token))
    check('an expired link is refused, and shows nothing of the entry', 'invitation-form' not in page and 'Cy Invitee' not in page and "can't be used" in page)
    send(admin, cy)
    cy_new, _ = wait_token('iv-cy@example.com', after=(cy_token,))
    _, _, old = Client().get(link(cy_token))
    _, _, new = Client().get(link(cy_new))
    check('a resend replaces the old link', cy_new is not None and 'invitation-form' not in old and 'invitation-form' in new and len(invitations(cy)) == 1)
    sql(f"UPDATE {t('cwmconnect_details')} SET email_to = 'iv-cy-new@example.com' WHERE id = {cy}")
    _, _, page = Client().get(link(cy_new))
    check('a link stops working when the entry\'s address changes', 'invitation-form' not in page)
    sql(f"UPDATE {t('cwmconnect_details')} SET email_to = 'iv-cy@example.com', user_id = {uid['iv-other']} WHERE id = {cy}")
    _, _, page = Client().get(link(cy_new))
    f_refused = 'invitation-form' not in page
    sql(f"UPDATE {t('cwmconnect_details')} SET user_id = NULL WHERE id = {cy}")
    _, _, page = Client().get(link(cy_new))
    check('... and while an account is linked to the entry', f_refused and 'invitation-form' in page)
    out, _ = php(ERASE, cy)
    check('erasing Cy deletes his invitations', invitations(cy) == [], str(out)[:120])

    print('== Bea already has an account: she signs in first')
    bea_token, _ = wait_token('iv-bea@example.com')
    _, _, page = Client().get(link(bea_token))
    login = re.search(r'href="([^"]*(?:users/login|view=login)[^"]*)"', page)
    back = re.search(r'return=([A-Za-z0-9+/=_-]+)', html.unescape(login.group(1))) if login else None
    back = base64.b64decode(back.group(1) + '==').decode(errors='replace') if back else ''
    check('a visitor whose address has an account is asked to sign in, and brought back after',
          'invitation-form' not in page and 'You already have an account' in page and bea_token is not None and bea_token in back, back[:120])
    bea_client = site_login('iv-bea', PW)
    _, _, page = bea_client.get(link(bea_token))
    check('... signed in, she is shown which account will be linked', 'invitation-form' in page and 'iv-bea' in page)
    _, _, body = bea_client.submit(accept_form(bea_client, bea_token))
    check('... and it links', column('cwmconnect_details', f'id = {bea}', 'user_id') == str(uid['iv-bea']) and 'Bea Invitee' in body)
    check('... proving her address, which is the account\'s', bool(sql(f"SELECT 1 FROM {t('cwmconnect_verified_emails')} WHERE user_id = {uid['iv-bea']} AND source = 'invitation'")))

    print('== a stricter member view level: Dee makes an account, Eve links hers')
    sql(f"UPDATE {t('extensions')} SET params = JSON_SET(params, '$.member_access', '{STRICT_LEVEL}', '$.member_group', '{STRICT_GROUP}') WHERE {COMPONENT}")
    dee_token, _ = wait_token('iv-dee@example.com')
    dee_client = Client()
    _, _, body = create_account(dee_client, dee_token, 'iv-dee', PW)
    dee_uid = int((sql(f"SELECT id FROM {t('users')} WHERE username = 'iv-dee'") or [['0']])[0][0])
    check('Dee\'s new account gets the member group', dee_uid > 0 and bool(sql(f"SELECT 1 FROM {t('user_usergroup_map')} WHERE user_id = {dee_uid} AND group_id = {STRICT_GROUP}")))
    _, status, profile = dee_client.get(SITE + '/index.php?option=com_cwmconnect&view=myprofile')
    check('... and opens the directory at once', status == 200 and 'Dee Invitee' in profile and 'user.logout' in profile, f'HTTP {status}')
    eve_token, _ = wait_token('iv-eve@example.com')
    eve_client = site_login('iv-eve-acct', PW)
    _, status, before = eve_client.get(SITE + '/index.php?option=com_cwmconnect&view=myprofile')
    _, _, page = eve_client.get(link(eve_token))
    check('Eve, signed in to an account the directory turns away, is offered the link', 'invitation-form' in page and 'iv-eve-acct' in page, f'before: HTTP {status}')
    eve_client.submit(accept_form(eve_client, eve_token))
    _, status, profile = eve_client.get(SITE + '/index.php?option=com_cwmconnect&view=myprofile')
    check('... linking opens the directory without signing in again', status == 200 and 'Eve Invitee' in profile, f'HTTP {status}')
    check('... and an address the account doesn\'t use isn\'t recorded as proven for it',
          not sql(f"SELECT 1 FROM {t('cwmconnect_verified_emails')} WHERE user_id = {uid['iv-eve-acct']} AND source = 'invitation'"))
    send(admin, fay)
    fay_token, _ = wait_token('iv-fay@example.com')
    _, _, page = eve_client.get(link(fay_token))
    check('an account linked already isn\'t offered another entry', fay_token is not None and 'invitation-form' not in page
          and 'already linked to a directory entry' in page and invitations(fay)[0][2] == '[NULL]')

    print('== the member wall')
    _, _, page = Client().get(SITE + '/index.php?option=com_cwmconnect&view=invitation&task=request.submit')
    check('a task given with the invitation page still meets the wall', 'Please sign in to view the directory.' in page)
    _, _, page = Client().get(SITE + '/index.php?option=com_cwmconnect&view=redeem&task=request.submit')
    check('... and with the access-code page', 'Please sign in to view the directory.' in page)

    print('== records')
    keys = [r[0] for r in sql(f"SELECT message_language_key FROM {t('action_logs')} WHERE id > {log_start} AND extension = 'com_cwmconnect.invitation'")]
    check('sending and accepting are logged', keys.count('COM_CWMCONNECT_ACTIONLOG_INVITATION_SENT') >= 6
          and keys.count('COM_CWMCONNECT_ACTIONLOG_INVITATION_ACCEPTED') == 4, str({k: keys.count(k) for k in set(keys)}))
    _, _, page = admin.get(SITE + '/administrator/index.php?option=com_actionlogs&view=actionlogs')
    check('... and read as words in Users > User Actions Log', 'invited' in page and 'accepted the invitation' in page and 'COM_CWMCONNECT_ACTIONLOG' not in page)
    _, _, page = admin.get(SITE + '/administrator/index.php?option=com_mails&view=templates&filter[extension]=com_cwmconnect')
    check('the invitation email is listed by name under System > Mail Templates', 'Directory invitation' in page)
    _, _, body = admin.get(SITE + '/administrator/index.php?option=com_users&view=users')
    admin.post(SITE + '/administrator/index.php?option=com_users&view=users', [('task', 'users.delete'), ('cid[]', ann_uid), (form_token(body), '1')])
    check('deleting Ann\'s account deletes the invitation she accepted', not sql(f"SELECT 1 FROM {t('cwmconnect_invitations')} WHERE user_id = {ann_uid}"))
finally:
    sql(f"UPDATE {t('extensions')} SET params = {q(original_params)} WHERE {COMPONENT}; "
        f"UPDATE {t('extensions')} SET params = {q(original_users)} WHERE {USERS_COMPONENT}")
    made = [int(r[0]) for r in sql(f"SELECT id FROM {t('users')} WHERE username IN ('iv-ann', 'iv-dee')")]
    cleanup(created, list(uid.values()) + made)

passed = sum(results)
print(f'{passed} passed, {len(results) - passed} failed')
sys.exit(0 if passed == len(results) else 1)
