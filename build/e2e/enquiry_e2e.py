#!/usr/bin/env python3
"""Live check that the enquiry form on a member's profile sends its email: to
the member, from the site's address, with replies going to the enquirer and
only to them, and a copy to the enquirer when they ask for one.

The form is off unless Options turns it on, so this calls the controller's
sending step directly, with what a submitted form passes it.

Then, through the site's pages with a signed-in member: the address typed in
the form is ignored (a copy goes to the member's own account address and
nothing goes to a stranger's), the banned-email list blocks an address at a
banned domain, an account's enquiries are limited to five an hour (signing in again does not reset it), and a
vCard for a member whose address holds a line break gains no property.
Usage: enquiry_e2e.py <site-id>
"""
import concurrent.futures
import json
import os
import subprocess
import sys
import time
import urllib.request

here = os.path.dirname(os.path.abspath(__file__))
SITE_ARG = sys.argv[1]
sys.argv = ['smart_search_e2e.py', SITE_ARG]
ns = {'__file__': os.path.join(here, 'smart_search_e2e.py'), '__name__': 'harness'}
exec(open(ns['__file__']).read().split('plugins = sql(')[0], ns)
if ns['props'].get(f'builder.{SITE_ARG}.role', '').strip() != 'test':
    sys.exit(f'{SITE_ARG} is not a test site (builder.{SITE_ARG}.role=test); refusing to run.')
globals().update({k: ns[k] for k in ('sql', 't', 'admin_login', 'site_login', 'admin_save_user', 'user_id', 'messages', 'form_token', 'PW',
                                     'SITE', 'SITE_DIR')})
php, SITE_ID, mail_api = ns['php'], ns['SITE_ID'], ns['mail_api']
# This site's own Mailpit: the shared helpers were set up for another site's.
MAILPIT = ns['MAILPIT'] = json.loads(subprocess.run(['ddev', 'describe', '-j'], cwd=SITE_DIR, capture_output=True, text=True).stdout)['raw']['mailpit_url']
results = []

SEND = r"""
use CWM\Component\Cwmconnect\Site\Controller\ProfileController;

[$script, $tag, $host] = $argv;

// What a web request would have: the email names the site's address.
$_SERVER['HTTP_HOST']   = $host;
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['SCRIPT_NAME'] = '/index.php';

$app = \Joomla\CMS\Factory::getApplication();
$app->getLanguage()->load('com_cwmconnect', JPATH_SITE);

// The sending step needs only the application, so the controller is made
// without its constructor, and the step called as the form's task calls it.
$controller = new \ReflectionClass(ProfileController::class)->newInstanceWithoutConstructor();
$result     = new \ReflectionMethod(ProfileController::class, 'sendEmail')->invoke(
    $controller,
    [
        'cwmconnect_name'       => 'Enquiry Tester',
        'cwmconnect_email'      => "enquirer-{$tag}@example.com",
        'cwmconnect_subject'    => "Enquiry {$tag}",
        'cwmconnect_message'    => 'Hello from the enquiry check.',
        'cwmconnect_email_copy' => '1',
    ],
    (object) ['email_to' => "member-{$tag}@example.com", 'name' => 'Directory Member'],
    true,
);

echo json_encode([
    'sent'     => $result === true,
    'error'    => $result instanceof \Throwable ? $result::class . ': ' . $result->getMessage() : null,
    'mailfrom' => (string) $app->get('mailfrom'),
    'sitename' => (string) $app->get('sitename'),
]);
"""


def check(label, ok, detail=''):
    results.append(ok)
    print(('  PASS ' if ok else '  FAIL ') + label + (f'  [{detail}]' if detail and not ok else ''), flush=True)


def mail_to(address, timeout=15):
    """The full message sent to an address, or None."""
    end = time.time() + timeout
    while time.time() < end:
        for m in mail_api('/api/v1/messages?limit=200')['messages']:
            if any(r['Address'].lower() == address for r in m['To']):
                return mail_api('/api/v1/message/' + m['ID'])
        time.sleep(1)
    return None


def delete_mail(ids):
    if ids:
        request = urllib.request.Request(MAILPIT + '/api/v1/messages', data=json.dumps({'IDs': ids}).encode(),
                                         headers={'Content-Type': 'application/json'}, method='DELETE')
        urllib.request.urlopen(request, timeout=30).read()


tag = f'{int(time.time())}{os.getpid()}'
member, enquirer = f'member-{tag}@example.com', f'enquirer-{tag}@example.com'
host = ns['SITE'].split('://', 1)[-1].split('/', 1)[0]

print(f'== {SITE_ID}: the enquiry email from a member profile')
out, _ = php(SEND, tag, host)
check('the enquiry is sent', out['sent'], out['error'] or 'the mailer returned false')

main, copy = mail_to(member), mail_to(enquirer)
check('the member gets the enquiry', main is not None)
if main:
    reply_to = [r['Address'] for r in main['ReplyTo']]
    check("it comes from the site's address", main['From']['Address'] == out['mailfrom'], main['From']['Address'])
    check('replies go to the enquirer, and only to them', reply_to == [enquirer], ', '.join(reply_to))
    check('its subject names the site', main['Subject'] == f"{out['sitename']}: Enquiry {tag}", main['Subject'])
check('the enquirer gets the copy they asked for', copy is not None)
if copy:
    check('the copy says it is one', copy['Subject'] == f'Copy of: Enquiry {tag}', copy['Subject'])

delete_mail([m['ID'] for m in (main, copy) if m])


# ---------------------------------------------------------------- through the site's pages

COMPONENT = "element = 'com_cwmconnect' AND type = 'component'"
SENDER, ALIASES = 'eq-sender', ('eq-target', 'eq-vcard')
SENDER_MAIL = f'{SENDER}@example.com'
TARGET_MAIL = 'eq-target-dir@example.com'
OUTSIDER = 'outsider@example.com'


def q(value):
    return "'" + str(value).replace("\\", "\\\\").replace("'", "\\'") + "'"


def all_mail():
    out = []
    for m in mail_api('/api/v1/messages?limit=200')['messages']:
        out.append((m['ID'], [r['Address'].lower() for r in m['To']], m['Subject']))
    return out


def member_row(alias, email, address):
    return int(sql(f"INSERT INTO {t('cwmconnect_details')} (name, lname, alias, email_to, telephone, mobile, address, suburb, state, postcode, "
                   f"funitid, user_id, hidden_fields, params, sortname1, sortname2, sortname3, created_by_alias, metakey, metadesc, metadata, "
                   f"xreference, lat, lng, attribs, published, access, display_in_directory, created, modified) VALUES ({q(alias)}, 'Enquiry', {q(alias)}, "
                   f"{q(email)}, '555-0101', '', {address}, 'Zanzibar', 'TN', '37212', 0, NULL, '', '{{}}', "
                   f"'', '', '', '', '', '', '{{}}', '', 0, 0, '', 1, 2, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP()); SELECT LAST_INSERT_ID();")[0][0])


def enquire(c, mid, email, copy=True, subject='Hello'):
    page = c.get(SITE + f'/index.php?option=com_cwmconnect&view=profile&id={mid}')[2]
    pairs = [('option', 'com_cwmconnect'), ('task', 'profile.submit'), ('id', mid), (form_token(page), '1'),
             ('jform[cwmconnect_name]', 'Typed Name'), ('jform[cwmconnect_email]', email),
             ('jform[cwmconnect_subject]', f'{subject} {tag}'), ('jform[cwmconnect_message]', 'A message for you.')]
    if copy:
        pairs.append(('jform[cwmconnect_email_copy]', '1'))
    _, status, body = c.post(SITE + '/index.php', pairs)
    return ' | '.join(messages(body)) or f'HTTP {status}'


def cleanup():
    names = f"({q(SENDER)})"
    aliases = '(' + ', '.join(q(a) for a in ALIASES) + ')'
    sql(f"DELETE l FROM {t('cwmconnect_enquiry_log')} l JOIN {t('users')} u ON u.id = l.user_id WHERE u.username IN {names}; "
        f"DELETE m FROM {t('user_usergroup_map')} m JOIN {t('users')} u ON u.id = m.user_id WHERE u.username IN {names}; "
        f"DELETE v FROM {t('cwmconnect_verified_emails')} v JOIN {t('users')} u ON u.id = v.user_id WHERE u.username IN {names}; "
        f"DELETE FROM {t('users')} WHERE username IN {names}; "
        f"DELETE FROM {t('cwmconnect_details')} WHERE alias IN {aliases}")


original_params = sql(f"SELECT params FROM {t('extensions')} WHERE {COMPONENT}")[0][0]
before_mail = {m[0] for m in all_mail()}
cleanup()
try:
    print(f'== {SITE_ID}: the enquiry form, through the site')
    admin = admin_login()
    sql(f"UPDATE {t('extensions')} SET params = JSON_SET(IF(JSON_VALID(params), params, '{{}}'), '$.show_email_form', 1, '$.show_email_copy', 1, "
        f"'$.custom_reply', 0, '$.allow_vcard', 1, '$.validate_session', 0, '$.member_access', '2', '$.banned_email', 'spam.com') WHERE {COMPONENT}")
    admin_save_user(admin, 0, name='Enquiry Sender', username=SENDER, email=SENDER_MAIL, password=PW, password2=PW)
    target = member_row('eq-target', TARGET_MAIL, q('1 Enquiry Road'))
    vcard = member_row('eq-vcard', 'eq-vcard@example.com', "CONCAT('9 Elm', CHAR(13), CHAR(10), 'URL:http://evil.example')")
    me = site_login(SENDER, PW)

    enquire(me, target, OUTSIDER)
    main = mail_to(TARGET_MAIL)
    check('the member gets it', main is not None)
    if main:
        check("replies go to the signed-in account's address, not the typed one",
              [r['Address'].lower() for r in main['ReplyTo']] == [SENDER_MAIL], str(main['ReplyTo']))
    copy = mail_to(SENDER_MAIL)
    check("the copy goes to the member's own account address", copy is not None)
    time.sleep(2)
    check('nothing is sent to the address typed into the form', not any(OUTSIDER in m[1] for m in all_mail() if m[0] not in before_mail))

    sql(f"UPDATE {t('extensions')} SET params = JSON_SET(params, '$.banned_email', 'eq-sender') WHERE {COMPONENT}")
    mark = {m[0] for m in all_mail()}
    said = enquire(me, target, SENDER_MAIL, subject='Banned')
    time.sleep(2)
    check('an address that holds a banned entry is refused', not any(m[0] not in mark and TARGET_MAIL in m[1] for m in all_mail()), said)
    sql(f"UPDATE {t('extensions')} SET params = JSON_SET(params, '$.banned_email', 'spam.com') WHERE {COMPONENT}")

    last = ''
    for n in range(2, 8):
        last = enquire(me, target, SENDER_MAIL, copy=False, subject=f'Again {n}')
        if 'hour' in last:
            break
    check('the sixth enquiry in an hour is refused', n == 6 and 'hour' in last, f'stopped at {n}: {last}')
    again = site_login(SENDER, PW)
    said = enquire(again, target, SENDER_MAIL, copy=False, subject='New session')
    check('signing in again does not reset the limit', 'hour' in said, said)
    sent = int(sql(f"SELECT COUNT(*) FROM {t('cwmconnect_enquiry_log')} l JOIN {t('users')} u ON u.id = l.user_id WHERE u.username = {q(SENDER)}")[0][0])
    check('the account has five enquiries counted', sent == 5, str(sent))
    sql(f"DELETE l FROM {t('cwmconnect_enquiry_log')} l JOIN {t('users')} u ON u.id = l.user_id WHERE u.username = {q(SENDER)}")
    sessions = [site_login(SENDER, PW) for _ in range(4)]
    with concurrent.futures.ThreadPoolExecutor(max_workers=8) as pool:
        list(pool.map(lambda i: enquire(sessions[i % 4], target, SENDER_MAIL, copy=False, subject=f'Burst {i}'), range(8)))
    sent = int(sql(f"SELECT COUNT(*) FROM {t('cwmconnect_enquiry_log')} l JOIN {t('users')} u ON u.id = l.user_id WHERE u.username = {q(SENDER)}")[0][0])
    check('eight enquiries sent at once count no more than five', 1 <= sent <= 5, str(sent))

    print('== the vCard')
    path = f'/index.php?option=com_cwmconnect&view=profile&format=vcf&id={vcard}'
    resp = me.op.open(SITE + path, timeout=60)
    card = resp.read().decode('utf-8', 'replace')
    lines = card.split('\r\n')
    check('the vCard opens', card.startswith('BEGIN:VCARD'), card[:80])
    check('a line break in an address adds no property', not any(l.startswith('URL:') for l in lines), card)
    check('the break is escaped within the address', 'ADR;TYPE=HOME:' in card and '\\nURL' in card, card)
    check('it is not stored by caches', 'no-store' in (resp.headers.get('Cache-Control') or ''), resp.headers.get('Cache-Control'))
finally:
    sql(f"UPDATE {t('extensions')} SET params = {q(original_params)} WHERE {COMPONENT}")
    cleanup()
    delete_mail([m[0] for m in all_mail() if m[0] not in before_mail])

print(f'{sum(results)} passed, {len(results) - sum(results)} failed')
sys.exit(0 if all(results) else 1)
