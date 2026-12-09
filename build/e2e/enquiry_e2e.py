#!/usr/bin/env python3
"""Live check that the enquiry form on a member's profile sends its email: to
the member, from the site's address, with replies going to the enquirer and
only to them, and a copy to the enquirer when they ask for one.

The form is off unless Options turns it on, so this calls the controller's
sending step directly, with what a submitted form passes it.
Usage: enquiry_e2e.py <site-id>
"""
import json
import os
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
php, SITE_ID, mail_api, MAILPIT = ns['php'], ns['SITE_ID'], ns['mail_api'], ns['MAILPIT']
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

print(f'{sum(results)} passed, {len(results) - sum(results)} failed')
sys.exit(0 if all(results) else 1)
