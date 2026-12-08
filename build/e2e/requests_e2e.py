#!/usr/bin/env python3
"""Live check of directory requests an administrator reviews.

Una's account is linked to no entry; Lin is a linked member; Una, Ola and Pat
have entries no account is linked to. Lin asks for Ola's email and phone to be
hidden, Una asks to be linked to her own entry and for Ola's mobile to be
hidden. The reviewers' group (Options) is emailed each time; the administrator
approves the link and Lin's request, declines Una's with a note, and each
requester is emailed the outcome. Also checks who is offered what, refusals,
the review screen, action logs, a linked member's own change (logged, nobody
emailed), the privacy export and removal, an erased member, a deleted account,
the Options group pickers and the mail templates' listing.
Usage: requests_e2e.py <site-id>
"""
import json
import os
import re
import subprocess
import sys
import time

here = os.path.dirname(os.path.abspath(__file__))
SITE_ARG = sys.argv[1]
sys.argv = ['smart_search_e2e.py', SITE_ARG]
ns = {'__file__': os.path.join(here, 'smart_search_e2e.py'), '__name__': 'harness'}
exec(open(ns['__file__']).read().split('plugins = sql(')[0], ns)
if ns['props'].get(f'builder.{SITE_ARG}.role', '').strip() != 'test':
    sys.exit(f'{SITE_ARG} is not a test site (builder.{SITE_ARG}.role=test); refusing to run.')
globals().update({k: ns[k] for k in ('sql', 't', 'php', 'admin_login', 'site_login', 'admin_save_user', 'user_id',
                                     'messages', 'form_token', 'PW', 'SITE_ID', 'SITE', 'SITE_DIR', 'ADMIN_USER', 'Client')})

# This site's own Mailpit: the shared helpers were set up for another site's.
ns['MAILPIT'] = json.loads(subprocess.run(['ddev', 'describe', '-j'], cwd=SITE_DIR, capture_output=True, text=True).stdout)['raw']['mailpit_url']
mail_api, clear_mail = ns['mail_api'], ns['clear_mail']

USERS = ('rq-una', 'rq-lin', 'rq-gus')
ALIASES = ('rq-una', 'rq-lin', 'rq-ola', 'rq-pat')
COMPONENT = "element = 'com_cwmconnect' AND type = 'component'"
REVIEWERS = 8  # Super Users, which the site's administrator is in
CARD = 'com-cwmconnect-request'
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


def member(alias, name, uid, email):
    return int(sql(f"INSERT INTO {t('cwmconnect_details')} (name, lname, alias, email_to, telephone, mobile, address, suburb, state, postcode, "
                   f"funitid, user_id, hidden_fields, params, sortname1, sortname2, sortname3, created_by_alias, metakey, metadesc, metadata, "
                   f"xreference, lat, lng, attribs, published, access, display_in_directory, created, modified) VALUES ({q(name)}, 'Requester', {q(alias)}, "
                   f"{q(email)}, '555-0101', '555-0102', '1 Request Road', 'Zanzibar', 'TN', '37212', 0, {uid}, '', '{{}}', "
                   f"'', '', '', '', '', '', '{{}}', '', 0, 0, '', 1, 2, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP()); SELECT LAST_INSERT_ID();")[0][0])


def column(mid, name):
    # Wrapped, or an empty value would come back as no row at all.
    rows = sql(f"SELECT CONCAT('[', IFNULL({name}, 'NULL'), ']') FROM {t('cwmconnect_details')} WHERE id = {mid}")
    return rows[0][0][1:-1] if rows else None


def requests(where):
    rows = sql(f"SELECT id, member_id, user_id, type, hide_entry, CONCAT('[', hidden_fields, ']'), status, CONCAT('[', review_note, ']'), reviewed_by "
               f"FROM {t('cwmconnect_requests')} WHERE {where} ORDER BY id")
    return [dict(zip(('id', 'member', 'user', 'type', 'entry', 'hidden', 'status', 'note', 'by'), r[:5] + [r[5][1:-1], r[6], r[7][1:-1], r[8]]))
            for r in rows]


def logs(since):
    return sql(f"SELECT message_language_key, user_id, item_id FROM {t('action_logs')} WHERE id > {since} "
               f"AND extension IN ('com_cwmconnect.request', 'com_cwmconnect.member') ORDER BY id")


def profile(c, mid):
    _, status, body = c.get(SITE + f'/index.php?option=com_cwmconnect&view=profile&id={mid}')
    return status, body


def ask(c, mid, kind, details=(), entry=False, message=''):
    _, page = profile(c, mid)
    pairs = [('option', 'com_cwmconnect'), ('task', 'request.submit'), ('type', kind), ('id', mid), (form_token(page), '1'), ('message', message)]
    pairs += [('details[]', d) for d in details] + ([('hide_entry', '1')] if entry else [])
    _, status, body = c.post(SITE + '/index.php', pairs)
    return ' | '.join(messages(body)) or f'HTTP {status}'


def decide(admin, rid, action, note=''):
    # A decided request's page has no form, so take a session token from the list.
    _, _, page = admin.get(SITE + '/administrator/index.php?option=com_cwmconnect&view=requests')
    _, status, body = admin.post(SITE + '/administrator/index.php?option=com_cwmconnect',
                                 [('task', f'request.{action}'), ('id', rid), ('review_note', note), (form_token(page), '1')])
    return ' | '.join(messages(body)) or f'HTTP {status}'


def mails(to=None):
    found = []
    for m in mail_api('/api/v1/messages?limit=200')['messages']:
        addresses = [r['Address'].lower() for r in m['To']]
        if to is None or to.lower() in addresses:
            found.append({'subject': m['Subject'], 'text': mail_api('/api/v1/message/' + m['ID'])['Text']})
    return found


def wait_mail(to, subject, timeout=20):
    end = time.time() + timeout
    while time.time() < end:
        for m in mails(to):
            if subject in m['subject']:
                return m
        time.sleep(1)
    return None


def cleanup(member_ids=()):
    names = '(' + ', '.join(q(u) for u in USERS) + ')'
    aliases = '(' + ', '.join(q(a) for a in ALIASES) + ')'
    ids = ', '.join(str(i) for i in member_ids) or '0'
    sql(f"DELETE r FROM {t('cwmconnect_requests')} r JOIN {t('users')} u ON u.id = r.user_id WHERE u.username IN {names}; "
        f"DELETE r FROM {t('cwmconnect_requests')} r JOIN {t('cwmconnect_details')} d ON d.id = r.member_id WHERE d.alias IN {aliases} OR d.id IN ({ids}); "
        f"DELETE m FROM {t('user_usergroup_map')} m JOIN {t('users')} u ON u.id = m.user_id WHERE u.username IN {names}; "
        f"DELETE v FROM {t('cwmconnect_verified_emails')} v JOIN {t('users')} u ON u.id = v.user_id WHERE u.username IN {names}; "
        f"DELETE FROM {t('privacy_requests')} WHERE email LIKE 'rq-%@example.com'; "
        f"DELETE FROM {t('users')} WHERE username IN {names}; "
        f"DELETE FROM {t('cwmconnect_details')} WHERE alias IN {aliases} OR id IN ({ids})")


original_params = sql(f"SELECT params FROM {t('extensions')} WHERE {COMPONENT}")[0][0]
log_start = int(sql(f"SELECT IFNULL(MAX(id), 0) FROM {t('action_logs')}")[0][0])
cleanup()
created = []
try:
    print(f'== {SITE_ID}: setting up Una, Lin, Ola and Pat')
    admin = admin_login()
    admin_id = int(user_id(ADMIN_USER))
    admin_email = sql(f"SELECT email FROM {t('users')} WHERE id = {admin_id}")[0][0]
    sql(f"UPDATE {t('extensions')} SET params = JSON_SET(IF(JSON_VALID(params), params, '{{}}'), '$.request_notify_group', '{REVIEWERS}', "
        f"'$.member_access', '2') WHERE {COMPONENT}")
    # Accounts first: the user plugin pairs a new account to an entry with its email.
    for name in USERS:
        admin_save_user(admin, 0, name=name.replace('rq-', '').title() + ' Requester', username=name, email=f'{name}@example.com', password=PW, password2=PW)
    uid = {name: int(user_id(name)) for name in USERS}
    una = member('rq-una', 'Una Requester', 'NULL', 'rq-una@example.com')
    lin = member('rq-lin', 'Lin Linked', uid['rq-lin'], 'rq-lin-dir@example.com')
    ola = member('rq-ola', 'Ola Other', 'NULL', 'rq-ola-dir@example.com')
    pat = member('rq-pat', 'Pat Partner', 'NULL', 'rq-pat-dir@example.com')
    created = [una, lin, ola, pat]
    who = {name: site_login(name, PW) for name in ('rq-una', 'rq-lin', 'rq-gus')}
    clear_mail()

    print('== who is offered what')
    _, body = profile(who['rq-una'], una)
    check('Una, linked to nothing, may ask to be linked to an entry nobody controls, or for it to be hidden',
          CARD in body and 'value="link"' in body and 'value="hide"' in body)
    _, body = profile(who['rq-una'], lin)
    check('... but may ask nothing about an entry its member controls', CARD not in body)
    _, body = profile(who['rq-lin'], lin)
    check('Lin is offered nothing on his own entry', CARD not in body)
    _, body = profile(who['rq-lin'], ola)
    check('Lin, a linked member, may only ask for an entry to be hidden', CARD in body and 'value="hide"' in body and 'value="link"' not in body)

    print("== Lin asks for Ola's email and phone to be hidden")
    said = ask(who['rq-lin'], ola, 'hide', ['email', 'phone'], message='Ola asked me to')
    check('he is told it was sent for review', 'sent for review' in said, said)
    rows = requests(f"user_id = {uid['rq-lin']}")
    lin_ask = int(rows[0]['id']) if rows else 0
    check('it waits, asking for exactly that', [(r['member'], r['type'], r['hidden'], r['entry'], r['status']) for r in rows]
          == [(str(ola), 'hide', 'email,phone', '0', 'pending')], str(rows))
    check("nothing about Ola changes yet", column(ola, 'hidden_fields') == '')
    notice = wait_mail(admin_email, 'a directory request to review')
    check('the reviewers are emailed about it', notice is not None and 'Ola Other' in notice['text'] and 'Lin Requester' in notice['text']
          and 'Hide Email, Home phone' in notice['text'] and f'view=request&id={lin_ask}' in notice['text'], (notice or {}).get('text', 'no mail')[:300])
    check('... in words, with no template key left in it', notice is not None and 'COM_CWMCONNECT' not in notice['subject'] + notice['text'])
    _, body = profile(who['rq-lin'], ola)
    check('his view of Ola says it is waiting', 'waiting for review' in body and 'value="hide"' not in body)
    said = ask(who['rq-lin'], ola, 'hide', ['mobile'])
    check('asking again while it waits is refused', 'already have that request waiting' in said, said)

    print('== what may not be asked is refused')
    said = ask(who['rq-lin'], ola, 'link')
    check('a linked member asking to be linked to another entry', "can't be made" in said, said)
    said = ask(who['rq-una'], lin, 'hide', ['email'])
    check('anyone asking about an entry its member controls', "can't be made" in said, said)
    said = ask(who['rq-una'], ola, 'hide', ['nonsense'])
    check('a hide request that hides nothing', 'Choose what to hide' in said, said)
    guest = Client()
    guest.post(SITE + '/index.php', [('option', 'com_cwmconnect'), ('task', 'request.submit'), ('type', 'hide'), ('id', ola), ('details[]', 'email')])
    check('only the requests above were recorded', len(requests(f"member_id IN ({una}, {lin}, {ola}, {pat})")) == 1)

    print('== Una asks to be linked to her entry, and for Ola\'s mobile to be hidden')
    said = ask(who['rq-una'], una, 'link', message='This is me, Una')
    check('she is told it was sent for review', 'sent for review' in said, said)
    said = ask(who['rq-una'], ola, 'hide', ['mobile'])
    check('... both times', 'sent for review' in said, said)
    rows = requests(f"user_id = {uid['rq-una']}")
    una_link, una_hide = (int(rows[0]['id']), int(rows[1]['id'])) if len(rows) == 2 else (0, 0)
    check('both wait', [(r['type'], r['status']) for r in rows] == [('link', 'pending'), ('hide', 'pending')], str(rows))
    check('the reviewers are emailed about each', wait_mail(admin_email, 'a directory request to review') is not None
          and len([m for m in mails(admin_email) if 'review' in m['subject']]) == 3)
    _, body = profile(who['rq-una'], una)
    check('her view of her entry says the link is waiting', 'link your account to this entry is waiting' in body)

    print('== the office reviews')
    _, _, body = admin.get(SITE + '/administrator/index.php?option=com_cwmconnect&view=requests')
    check('the list shows what is waiting', body.count('view=request&amp;id=') >= 3 and 'Una Requester' in body and 'Ola Other' in body)
    _, _, body = admin.get(SITE + f'/administrator/index.php?option=com_cwmconnect&view=request&id={una_link}')
    flat = ' '.join(re.sub(r'<[^>]+>', ' ', body).split())
    check('the review screen shows the checks for a link', "The account's email is the one on the entry Yes" in flat
          and 'Other entries with the entry\'s email 0' in flat and 'This is me, Una' in flat, flat[flat.find('Before linking'):][:300])
    check('... and nothing stands in its way', 'value="request.approve" class="btn btn-success">' in body)

    clear_mail()
    said = decide(admin, lin_ask, 'approve')
    check("approving Lin's request", 'Request approved.' in said and 'emailed' not in said, said)
    check("hides Ola's email and phone", column(ola, 'hidden_fields') == 'email,phone', column(ola, 'hidden_fields'))
    row = requests(f'id = {lin_ask}')[0]
    check('... and records who decided', (row['status'], row['by']) == ('approved', str(admin_id)), str(row))
    told = wait_mail('rq-lin@example.com', 'was approved')
    check('Lin is emailed that it was approved', told is not None and 'Ola Other' in told['text'] and 'view=members' in told['text'],
          (told or {}).get('text', 'no mail')[:300])
    _, body = profile(who['rq-una'], ola)
    check("everyone else now sees Ola without them", 'Ola Other' in body and 'rq-ola-dir@example.com' not in body and '555-0101' not in body
          and '555-0102' in body)

    said = decide(admin, una_hide, 'decline', 'Please ask Ola to contact the office.')
    check("declining Una's mobile request", 'Request declined.' in said, said)
    check("leaves Ola's choices alone", column(ola, 'hidden_fields') == 'email,phone')
    row = requests(f'id = {una_hide}')[0]
    check('... and keeps the note', (row['status'], row['note']) == ('declined', 'Please ask Ola to contact the office.'), str(row))
    told = wait_mail('rq-una@example.com', 'your directory request')
    check('Una is emailed, with the note', told is not None and "wasn't approved" in told['text'] and 'Please ask Ola to contact the office.' in told['text'],
          (told or {}).get('text', 'no mail')[:300])

    clear_mail()
    said = decide(admin, una_link, 'approve')
    check("approving Una's link", 'Request approved.' in said, said)
    check('links her account to her entry', column(una, 'user_id') == str(uid['rq-una']), column(una, 'user_id'))
    told = wait_mail('rq-una@example.com', 'was approved')
    check('she is emailed, with My Profile to go to', told is not None and 'view=myprofile' in told['text'], (told or {}).get('text', 'no mail')[:300])
    _, _, body = who['rq-una'].get(SITE + '/index.php?option=com_cwmconnect&view=myprofile')
    check('My Profile now shows her entry', 'jform[hidden_fields][]' in body and 'Una Requester' in body)
    _, body = profile(who['rq-una'], una)
    check('... and her entry offers no requests any more', CARD not in body)
    said = decide(admin, una_link, 'approve')
    check('a decided request cannot be decided again', 'already been decided' in said, said)
    _, _, body = admin.get(SITE + '/administrator/index.php?option=com_cwmconnect&view=requests&filter[status]=')
    check('the list shows them all once the filter is cleared', body.count('view=request&amp;id=') >= 3 and 'Declined' in body and 'Approved' in body)

    print("== a linked member's own change is logged, and nobody is emailed")
    clear_mail()
    f = who['rq-lin'].form(SITE + '/index.php?option=com_cwmconnect&view=myprofile', lambda f: 'myprofile.save' in f.action or f.get('task') == 'myprofile.save')
    f.fields.append(['jform[hidden_fields][]', 'mobile'])
    _, status, body = who['rq-lin'].submit(f)
    check('his choice is saved', 'mobile' in column(lin, 'hidden_fields'), f'{column(lin, "hidden_fields")} {messages(body)}')
    time.sleep(3)
    check('nobody is emailed', mails() == [], str([m['subject'] for m in mails()]))

    print('== the action log')
    keys = [(k, int(u), int(i)) for k, u, i in logs(log_start)]
    check('every request, decision and own change is logged, by whoever did it', keys == [
        ('COM_CWMCONNECT_ACTIONLOG_REQUEST_HIDE', uid['rq-lin'], lin_ask),
        ('COM_CWMCONNECT_ACTIONLOG_REQUEST_LINK', uid['rq-una'], una_link),
        ('COM_CWMCONNECT_ACTIONLOG_REQUEST_HIDE', uid['rq-una'], una_hide),
        ('COM_CWMCONNECT_ACTIONLOG_REQUEST_APPROVED', admin_id, lin_ask),
        ('COM_CWMCONNECT_ACTIONLOG_REQUEST_DECLINED', admin_id, una_hide),
        ('COM_CWMCONNECT_ACTIONLOG_REQUEST_APPROVED', admin_id, una_link),
        ('COM_CWMCONNECT_ACTIONLOG_CHOICES_CHANGED', uid['rq-lin'], lin),
    ], str(keys))
    _, _, body = admin.get(SITE + '/administrator/index.php?option=com_actionlogs&view=actionlogs&filter[search]=Ola')
    flat = ' '.join(re.sub(r'<[^>]+>', ' ', body).split())
    check('... and reads as words in Users > User Actions Log', 'asked to hide details of Ola Other' in flat and 'COM_CWMCONNECT' not in flat,
          flat[flat.find('asked'):][:200] if 'asked' in flat else flat[:200])

    print('== privacy: export and removal')
    rid = int(sql(f"INSERT INTO {t('privacy_requests')} (email, requested_at, status, request_type) VALUES ('rq-lin@example.com', UTC_TIMESTAMP(), 1, 'export'); "
                  f"SELECT LAST_INSERT_ID();")[0][0])
    _, status, xml = admin.get(SITE + f'/administrator/index.php?option=com_privacy&task=request.export&format=xml&id={rid}')
    check("Lin's export has the requests he made", 'cwmconnect_requests' in xml and 'Ola asked me to' in xml, f'HTTP {status} {xml[:200]}')
    rid = int(sql(f"INSERT INTO {t('privacy_requests')} (email, requested_at, status, request_type) VALUES ('rq-lin@example.com', UTC_TIMESTAMP(), 1, 'remove'); "
                  f"SELECT LAST_INSERT_ID();")[0][0])
    _, _, body = admin.get(SITE + '/administrator/index.php?option=com_users&view=users')
    _, _, body = admin.get(SITE + f'/administrator/index.php?option=com_privacy&task=request.remove&id={rid}&{form_token(body)}=1')
    check('a removal for Lin ran', any('removed' in m.lower() for m in messages(body)), str(messages(body)))
    check('... and deleted the requests he made', requests(f"user_id = {uid['rq-lin']}") == [])

    print('== an erased member, and a deleted account')
    ask(who['rq-una'], pat, 'hide', ['photo'], message='Pat would rather not')
    ask(who['rq-gus'], ola, 'hide', ['address'])
    check('two more requests wait', len(requests(f"member_id = {pat} OR user_id = {uid['rq-gus']}")) == 2)
    out, _ = php(ERASE, pat)
    check("erasing Pat deletes the requests about Pat", requests(f'member_id = {pat}') == [])
    _, _, body = admin.get(SITE + '/administrator/index.php?option=com_users&view=users')
    admin.post(SITE + '/administrator/index.php?option=com_users&view=users',
               [('task', 'users.delete'), ('cid[]', uid['rq-gus']), (form_token(body), '1')])
    check('deleting Gus\'s account deletes the requests he made',
          sql(f"SELECT COUNT(*) FROM {t('users')} WHERE id = {uid['rq-gus']}")[0][0] == '0' and requests(f"user_id = {uid['rq-gus']}") == [])

    print('== Options and System > Mail Templates')
    _, _, body = admin.get(SITE + '/administrator/index.php?option=com_config&view=component&component=com_cwmconnect')
    pickers = {name: (re.search(r'<(\w[\w-]*)[^>]*?id="jform_' + name + '"', body) or [None, 'absent'])[1]
               for name in ('member_group', 'access_code_group', 'protectedaccess', 'request_notify_group')}
    check('the group settings are lists of groups, not text boxes', set(pickers.values()) == {'select'}, str(pickers))
    _, _, body = admin.get(SITE + '/administrator/index.php?option=com_mails&view=templates&filter[extension]=com_cwmconnect')
    check('the three templates are listed by name', all(x in body for x in ('Directory request to review', 'Directory request approved',
                                                                           'Directory request declined')) and 'COM_CWMCONNECT_MAIL' not in body)
finally:
    sql(f"UPDATE {t('extensions')} SET params = {q(original_params)} WHERE {COMPONENT}")
    cleanup(created)
    sql(f"DELETE FROM {t('action_logs')} WHERE id > {log_start} AND extension IN ('com_cwmconnect.request', 'com_cwmconnect.member')")
    left = sql(f"SELECT (SELECT COUNT(*) FROM {t('cwmconnect_requests')}), (SELECT COUNT(*) FROM {t('users')} WHERE username LIKE 'rq-%')")[0]
    print(f'cleanup: {left[0]} requests and {left[1]} test accounts left')

print(f'{sum(results)} passed, {len(results) - sum(results)} failed')
sys.exit(0 if all(results) else 1)
