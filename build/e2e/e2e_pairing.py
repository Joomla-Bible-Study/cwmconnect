#!/usr/bin/env python3
"""End-to-end check of the pairing fix on a test site.

Drives the real Joomla flows over HTTP (registration, the activation links
from Mailpit, profile edit, password reset, admin saves, the Users list
Activate button, privacy requests) and asserts on the database after each.
Usage: e2e_pairing.py <site-id>
"""
import http.cookiejar
import json
import os
import re
import subprocess
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
from html.parser import HTMLParser

# The site is named on the command line and described in build.properties. Every live
# script loads this part, and they add and delete users, members, settings and schema rows,
# so anything but a cwm-site-create test site is refused here, before any of that.
PROPS = os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', '..', 'build.properties')
props = dict(line.split('=', 1) for line in open(PROPS).read().splitlines() if '=' in line and not line.startswith('#'))
SITE_ID = sys.argv[1] if len(sys.argv) > 1 else ''
if not SITE_ID:
    sys.exit('Usage: <script> <site-id>, where the site is a test site in build.properties.')
if props.get(f'builder.{SITE_ID}.role', '').strip() != 'test':
    sys.exit(f'{SITE_ID} is not a test site (builder.{SITE_ID}.role = test); refusing to run.')
SITE = props[f'builder.{SITE_ID}.url'].strip().replace('https://', 'http://')
SITE_DIR = props[f'builder.{SITE_ID}.path'].strip()
MAILPIT = json.loads(subprocess.run(['ddev', 'describe', '-j'], cwd=SITE_DIR, capture_output=True, text=True).stdout)['raw']['mailpit_url']
PW = 'CorrectHorse-12345'
NEWPW = 'BatteryStaple-67890'

results = []


def check(label, ok, detail=''):
    results.append((label, ok))
    print(('  PASS ' if ok else '  FAIL ') + label + (f'  [{detail}]' if detail else ''), flush=True)


# ---------------------------------------------------------------- database

def sql(q):
    out = subprocess.run(['ddev', 'mysql', '-N', '-B', '-e', q], cwd=SITE_DIR, capture_output=True, text=True)
    if out.returncode != 0:
        raise RuntimeError(out.stderr)
    return [line.split('\t') for line in out.stdout.splitlines() if line != '']


PREFIX = sql("SHOW TABLES LIKE '%\\_cwmconnect\\_details'")[0][0].split('cwmconnect_details')[0]


def t(name):
    return PREFIX + name


def user_id(username):
    rows = sql(f"SELECT id FROM {t('users')} WHERE username = '{username}'")
    return int(rows[0][0]) if rows else None


def user_row(uid):
    return sql(f"SELECT email, block, activation FROM {t('users')} WHERE id = {uid}")[0]


def verified(uid):
    rows = sql(f"SELECT email, source, verified_at FROM {t('cwmconnect_verified_emails')} WHERE user_id = {uid}")
    return rows[0] if rows else None


def member_user(member_id):
    v = sql(f"SELECT IFNULL(user_id, 'NULL') FROM {t('cwmconnect_details')} WHERE id = {member_id}")[0][0]
    return None if v == 'NULL' else int(v)


def in_group(uid, gid):
    return bool(sql(f"SELECT 1 FROM {t('user_usergroup_map')} WHERE user_id = {uid} AND group_id = {gid}"))


def users_params(**kv):
    sets = ', '.join(f"'$.{k}', '{v}'" for k, v in kv.items())
    sql(f"UPDATE {t('extensions')} SET params = JSON_SET(params, {sets}) WHERE element = 'com_users' AND type = 'component'")


# ---------------------------------------------------------------- http

class Forms(HTMLParser):
    def __init__(self):
        super().__init__(convert_charrefs=True)
        self.forms, self.cur, self.select, self.textarea = [], None, None, None

    def handle_starttag(self, tag, attrs):
        a = dict(attrs)
        if tag == 'form':
            self.cur = {'attrs': a, 'fields': []}
            self.forms.append(self.cur)
            return
        if self.cur is None:
            return
        if tag == 'input':
            kind = (a.get('type') or 'text').lower()
            if not a.get('name') or 'disabled' in a or kind in ('submit', 'button', 'image', 'reset', 'file'):
                return
            if kind in ('checkbox', 'radio') and 'checked' not in a:
                return
            value = a.get('value') or ('on' if kind in ('checkbox', 'radio') else '')
            if 'data-alt-value' in a:
                # Joomla's calendar.js setAltValue() on submit: the alt value, unless empty or the null date.
                alt = a.get('data-alt-value') or ''
                value = alt if alt and alt != '0000-00-00 00:00:00' else ''
            self.cur['fields'].append([a['name'], value])
        elif tag == 'select':
            self.select = {'name': a.get('name'), 'multiple': 'multiple' in a, 'disabled': 'disabled' in a, 'opts': [], 'sel': []}
        elif tag == 'option' and self.select is not None:
            self.select['opts'].append(a.get('value') or '')
            if 'selected' in a:
                self.select['sel'].append(a.get('value') or '')
        elif tag == 'textarea':
            self.textarea = [a.get('name'), '', 'disabled' in a]

    def handle_data(self, data):
        if self.textarea is not None:
            self.textarea[1] += data

    def handle_endtag(self, tag):
        if tag == 'select' and self.select is not None:
            s = self.select
            if s['name'] and not s['disabled'] and self.cur is not None:
                for v in (s['sel'] or ([] if s['multiple'] else s['opts'][:1])):
                    self.cur['fields'].append([s['name'], v])
            self.select = None
        elif tag == 'textarea' and self.textarea is not None:
            if self.textarea[0] and not self.textarea[2] and self.cur is not None:
                self.cur['fields'].append(self.textarea[:2])
            self.textarea = None
        elif tag == 'form':
            self.cur = None


class Form:
    def __init__(self, raw, page_url):
        self.attrs, self.fields = raw['attrs'], raw['fields']
        self.action = urllib.parse.urljoin(page_url, self.attrs.get('action') or page_url)

    def get(self, name):
        return next((v for n, v in self.fields if n == name), None)

    def set(self, name, value):
        self.fields = [f for f in self.fields if f[0] != name] + [[name, value]]


class Client:
    def __init__(self):
        self.op = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        self.op.addheaders = [('User-Agent', 'cwmconnect-e2e')]

    def _open(self, req):
        try:
            r = self.op.open(req, timeout=60)
            return r.geturl(), r.status, r.read().decode('utf-8', 'replace')
        except urllib.error.HTTPError as e:
            return e.geturl(), e.code, e.read().decode('utf-8', 'replace')

    def get(self, url):
        return self._open(urllib.request.Request(url))

    def post(self, url, pairs):
        return self._open(urllib.request.Request(url, data=urllib.parse.urlencode([tuple(p) for p in pairs]).encode()))

    def form(self, url, pick):
        page_url, status, body = self.get(url)
        p = Forms()
        p.feed(body)
        for raw in p.forms:
            f = Form(raw, page_url)
            if pick(f):
                return f
        raise RuntimeError(f'no matching form on {url} (HTTP {status}); messages: {messages(body)}')

    def submit(self, f):
        return self.post(f.action, f.fields)


def messages(body):
    out = []
    for m in re.finditer(r'<script[^>]*class="joomla-script-options[^"]*"[^>]*>(.*?)</script>', body, re.S):
        try:
            for group in json.loads(m.group(1)).get('joomla.messages', []) or []:
                for kind, texts in group.items():
                    out += [f'{kind}: {re.sub("<[^>]+>", "", x)}' for x in texts]
        except ValueError:
            pass
    for m in re.finditer(r'<div class="alert-message">(.*?)</div>', body, re.S):
        out.append(re.sub(r'<[^>]+>', '', m.group(1)).strip())
    return out


def has_task(value):
    return lambda f: f.get('task') == value or ('task=' + value) in f.action


def form_token(body):
    m = re.search(r'name="([0-9a-f]{32})" value="1"', body)
    return m.group(1) if m else None


# ---------------------------------------------------------------- mail

def mail_api(path, method='GET'):
    req = urllib.request.Request(MAILPIT + path, method=method)
    with urllib.request.urlopen(req, timeout=30) as r:
        data = r.read()
    try:
        return json.loads(data) if data else None
    except ValueError:
        return data.decode()


def clear_mail():
    mail_api('/api/v1/messages', 'DELETE')


def wait_for_mail(to, contains=None, timeout=20):
    end = time.time() + timeout
    while time.time() < end:
        for m in mail_api('/api/v1/messages?limit=200')['messages']:
            if any(r['Address'].lower() == to.lower() for r in m['To']):
                text = mail_api('/api/v1/message/' + m['ID'])['Text']
                if contains is None or contains in text:
                    return text
        time.sleep(1)
    raise RuntimeError(f'no mail to {to}' + (f' containing {contains!r}' if contains else ''))


def token_in(text, pattern):
    m = re.search(pattern + r'([0-9A-Za-z]{32})', text.replace('&amp;', '&'))
    if not m:
        raise RuntimeError('no token in mail:\n' + text)
    return m.group(1)


# ---------------------------------------------------------------- flows

def admin_login(username=None, password=None):
    c = Client()
    f = c.form(SITE + '/administrator/index.php', lambda f: f.get('option') == 'com_login')
    f.set('username', username or ADMIN_USER)
    f.set('passwd', password or ADMIN_PASS)
    _, _, body = c.submit(f)
    if 'task=logout' not in body and 'user.logout' not in body:
        raise RuntimeError('admin login failed: ' + '; '.join(messages(body)))
    return c


def site_login(username, password):
    c = Client()
    f = c.form(SITE + '/index.php?option=com_users&view=login', has_task('user.login'))
    f.set('username', username)
    f.set('password', password)
    _, _, body = c.submit(f)
    if 'user.logout' not in body:
        _, _, body = c.get(SITE + '/index.php?option=com_users&view=login')
        if 'user.logout' not in body:
            raise RuntimeError(f'site login failed for {username}: ' + '; '.join(messages(body)))
    return c


def register(name, username, email):
    c = Client()
    f = c.form(SITE + '/index.php?option=com_users&view=registration', has_task('registration.register'))
    f.set('jform[name]', name)
    f.set('jform[username]', username)
    f.set('jform[password1]', PW)
    f.set('jform[password2]', PW)
    f.set('jform[email1]', email)
    _, _, body = c.submit(f)
    uid = user_id(username)
    if uid is None:
        raise RuntimeError(f'registration of {username} failed: ' + '; '.join(messages(body)))
    return uid


def follow(c, url):
    _, status, body = c.get(url)
    return status, messages(body)


def activation_url(token):
    return SITE + '/index.php?option=com_users&task=registration.activate&token=' + token


def admin_save_user(admin, uid, **changes):
    url = SITE + '/administrator/index.php?option=com_users&task=user.' + ('edit&id=%d' % uid if uid else 'add')
    f = admin.form(url, lambda f: f.attrs.get('id') == 'user-form')
    for k, v in changes.items():
        f.set(f'jform[{k}]', v)
    f.set('task', 'user.save')
    _, _, body = admin.submit(f)
    return messages(body)


def admin_save_member(admin, mid):
    f = admin.form(SITE + '/administrator/index.php?option=com_cwmconnect&task=member.edit&id=%d' % mid,
                   lambda f: f.attrs.get('name') == 'adminForm')
    f.set('task', 'member.save')
    # The form offers -1 for "no family unit", which the UNSIGNED column refuses
    # under strict mode (a separate bug); 0 is what the column means by none.
    f.set('jform[funitid]', '0')
    # Likewise an empty date, which the NOT NULL DATETIME columns refuse.
    f.set('jform[birthdate]', '2000-01-01 00:00:00')
    f.set('jform[anniversary]', '2000-01-01 00:00:00')
    _, _, body = admin.submit(f)
    return messages(body)


def admin_activate(admin, uid):
    _, _, body = admin.get(SITE + '/administrator/index.php?option=com_users&view=users')
    _, _, body = admin.post(SITE + '/administrator/index.php?option=com_users&view=users',
                            [('task', 'users.activate'), ('cid[]', str(uid)), ('boxchecked', '1'), (form_token(body), '1')])
    return messages(body)


def lookup(*emails):
    script = SITE_DIR + '/tmp/e2e-lookup.php'
    with open(script, 'w') as fh:
        fh.write("""<?php
define('_JEXEC', 1);
define('JPATH_BASE', getcwd());
require JPATH_BASE . '/includes/defines.php';
require JPATH_BASE . '/includes/framework.php';
\JLoader::registerNamespace('CWM\\Component\\Cwmconnect\\Administrator', JPATH_ADMINISTRATOR . '/components/com_cwmconnect/src');
$db = \\Joomla\\CMS\\Factory::getContainer()->get(\\Joomla\\Database\\DatabaseInterface::class);
$pairing = new \\CWM\\Component\\Cwmconnect\\Administrator\\Service\\Pairing\\DatabaseMemberPairing($db, new \\CWM\\Component\\Cwmconnect\\Administrator\\Service\\Pairing\\MemberGroupSync($db, 0));
foreach (array_slice($argv, 1) as $email) {
    $id = $pairing->findJoomlaUserIdByEmail($email);
    echo $email, '=', $id === null ? 'null' : $id, PHP_EOL;
}
""")
    subprocess.run(['ddev', 'mutagen', 'sync'], cwd=SITE_DIR, capture_output=True)
    out = subprocess.run(['ddev', 'exec', 'php', 'tmp/e2e-lookup.php', *emails], cwd=SITE_DIR, capture_output=True, text=True)
    subprocess.run(['rm', '-f', script])
    found = dict(line.split('=', 1) for line in out.stdout.splitlines() if '=' in line)
    if len(found) != len(emails):
        raise RuntimeError('lookup failed: ' + out.stdout + out.stderr)
    return {k: (None if v == 'null' else int(v)) for k, v in found.items()}


# ---------------------------------------------------------------- run

ADMIN_USER = props[f'builder.{SITE_ID}.admin_user'].strip()
ADMIN_PASS = props[f'builder.{SITE_ID}.admin_pass'].strip()

print(f'== Setup (prefix {PREFIX})')
E2E_USERS = "('mallory', 'sam', 'ann', 'bea', 'cara', 'max', 'olive', 'ivy', 'jack')"
sql(f"DELETE v FROM {t('cwmconnect_verified_emails')} v JOIN {t('users')} u ON u.id = v.user_id WHERE u.username IN {E2E_USERS}; "
    f"DELETE m FROM {t('user_usergroup_map')} m JOIN {t('users')} u ON u.id = m.user_id WHERE u.username IN {E2E_USERS}; "
    f"DELETE FROM {t('users')} WHERE username IN {E2E_USERS} OR email LIKE 'UserID%removed@email.invalid'; "
    f"DELETE FROM {t('cwmconnect_details')} WHERE alias LIKE 'e2e-%'; "
    f"DELETE FROM {t('privacy_requests')} WHERE email LIKE '%@example.com'")
users_params(allowUserRegistration=1, useractivation=1)
sql(f"UPDATE {t('users')} SET sendEmail = 1 WHERE username = '{ADMIN_USER}'")
MEMBER_GROUP = 3  # Author: stands in for a "Church Members" group
sql(f"UPDATE {t('extensions')} SET params = JSON_SET(IF(params = '' OR params IS NULL, '{{}}', params), '$.member_group', '{MEMBER_GROUP}') "
    f"WHERE element = 'com_cwmconnect' AND type = 'component'")
seed = {
    'M1': ('Target', 'victim@example.com'),
    'M2': ('Selfreg', 'selfreg@example.com'),
    'M3': ('Adminset', 'adminset@example.com'),
    'M4': ('Approveone', 'approve1@example.com'),
    'M5': ('Approvetwo', 'approve2@example.com'),
    'M6': ('Unclicked', 'unclicked@example.com'),
    'M7': ('Created', 'createdset@example.com'),
    'M9': ('Second', 'second@example.com'),
    'M10': ('Managed', 'managed@example.com'),
}
M = {}
for key, (lname, email) in seed.items():
    rows = sql(f"INSERT INTO {t('cwmconnect_details')} (name, lname, alias, email_to, published, access, display_in_directory, "
               f"params, sortname1, sortname2, sortname3, created_by_alias, metakey, metadesc, metadata, xreference, lat, lng, attribs, created, modified) "
               f"VALUES ('E2E {lname}', '{lname}', 'e2e-{lname.lower()}', '{email}', 1, 1, 1, '{{}}', '', '', '', '', '', '', '{{}}', '', 0, 0, '', "
               f"UTC_TIMESTAMP(), UTC_TIMESTAMP()); SELECT LAST_INSERT_ID();")
    M[key] = int(rows[0][0])
print('  members', M)
clear_mail()
admin = admin_login()

print('== (a) self-service email change')
mallory = register('Mallory', 'mallory', 'mallory@example.com')
st, msgs = follow(Client(), activation_url(token_in(wait_for_mail('mallory@example.com'), 'token=')))
check('mallory activated by her own link', user_row(mallory)[1] == '0', str(msgs))
check('her own address is proven', (verified(mallory) or [None])[0] == 'mallory@example.com', str(verified(mallory)))
c = site_login('mallory', PW)
f = c.form(SITE + '/index.php?option=com_users&view=profile&layout=edit', lambda f: f.attrs.get('id') == 'member-profile')
f.set('option', 'com_users')
f.set('task', 'profile.save')
f.set('jform[email1]', 'victim@example.com')
_, _, body = c.submit(f)
check('the profile now holds the member address', user_row(mallory)[0] == 'victim@example.com', '; '.join(messages(body)))
check('proof still names her own address', verified(mallory)[0] == 'mallory@example.com')
check('M1 not paired', member_user(M['M1']) is None)

print('== (b) admin edit that leaves the email alone')
msgs = admin_save_user(admin, mallory, name='Mallory B')
check('admin save went through', sql(f"SELECT name FROM {t('users')} WHERE id = {mallory}")[0][0] == 'Mallory B', str(msgs))
check('proof unchanged', verified(mallory)[0] == 'mallory@example.com')
check('M1 not paired', member_user(M['M1']) is None)

print('== (c) admin saves the member')
# The member form's `misc` filter still names JComponentHelper, which J6 refuses
# without the compat6 plugin (a separate bug), so switch it on for this save only.
compat6 = sql(f"SELECT params FROM {t('extensions')} WHERE folder = 'behaviour' AND element = 'compat6'")[0][0]
sql(f"UPDATE {t('extensions')} SET enabled = 1, params = JSON_SET(params, '$.classes_aliases', '1') WHERE folder = 'behaviour' AND element = 'compat6'")
msgs = admin_save_member(admin, M['M1'])
sql(f"UPDATE {t('extensions')} SET enabled = 0, params = '{compat6}' WHERE folder = 'behaviour' AND element = 'compat6'")
check('member save went through', any('saved' in m.lower() for m in msgs), str(msgs))
check('M1 not paired', member_user(M['M1']) is None)
check('sync lookup refuses the unproven holder', lookup('victim@example.com')['victim@example.com'] is None)

print('== (d) password reset on the account holding the member address')
c = Client()
f = c.form(SITE + '/index.php?option=com_users&view=reset', has_task('reset.request'))
f.set('jform[email]', 'victim@example.com')
c.submit(f)
token = token_in(wait_for_mail('victim@example.com', 'reset'), 'token=')
f = c.form(SITE + '/index.php?option=com_users&view=reset&layout=confirm&token=' + token, has_task('reset.confirm'))
f.set('jform[username]', 'mallory')
f.set('jform[token]', token)
c.submit(f)
f = c.form(SITE + '/index.php?option=com_users&view=reset&layout=complete', has_task('reset.complete'))
f.set('jform[password1]', NEWPW)
f.set('jform[password2]', NEWPW)
_, _, body = c.submit(f)
check('the reset completed (token spent)', user_row(mallory)[2] == '', '; '.join(messages(body)))
check('proof still names her own address', verified(mallory)[0] == 'mallory@example.com')
check('M1 not paired', member_user(M['M1']) is None)

print('== (e) registration + activation link (Self)')
sam = register('Sam Selfreg', 'sam', 'selfreg@example.com')
check('no proof before the click', verified(sam) is None)
follow(Client(), activation_url(token_in(wait_for_mail('selfreg@example.com'), 'token=')))
check('proof recorded from the link', verified(sam) is not None and verified(sam)[:2] == ['selfreg@example.com', 'activation'], str(verified(sam)))
check('M2 paired to sam', member_user(M['M2']) == sam, str(member_user(M['M2'])))
check('sync lookup finds the proven account', lookup('selfreg@example.com')['selfreg@example.com'] == sam)
check('OBSERVATION member group granted on a user-plugin pair', in_group(sam, MEMBER_GROUP))

print('== (f) admin creates an account / changes an email')
admin_save_user(admin, 0, name='Ann Created', username='ann', email='createdset@example.com', password=PW, password2=PW)
ann = user_id('ann')
check('admin-created account proven', ann is not None and verified(ann)[:2] == ['createdset@example.com', 'admin'], str(ann and verified(ann)))
check('M7 paired to ann', member_user(M['M7']) == ann)
admin_save_user(admin, 0, name='Bea', username='bea', email='bea@example.com', password=PW, password2=PW)
bea = user_id('bea')
check('bea proven at creation', verified(bea)[:2] == ['bea@example.com', 'admin'])
admin_save_user(admin, bea, email='adminset@example.com')
check('admin email change proven', verified(bea)[:2] == ['adminset@example.com', 'admin'], str(verified(bea)))
check('M3 paired to bea', member_user(M['M3']) == bea)

print('== (k) a backend user changes their own email in the backend')
admin_save_user(admin, 0, name='Max Manager', username='max', email='max@example.com', password=PW, password2=PW, **{'groups][': '6'})
maxid = user_id('max')
check('max is a Manager only', sql(f"SELECT GROUP_CONCAT(group_id) FROM {t('user_usergroup_map')} WHERE user_id = {maxid}")[0][0] == '6')
msgs = admin_save_user(admin_login('max', PW), maxid, email='managed@example.com')
check('max changed his own email in the backend', user_row(maxid)[0] == 'managed@example.com', str(msgs))
check('no proof for the address he set himself', (verified(maxid) or [None])[0] != 'managed@example.com', str(verified(maxid)))
check('M10 not paired', member_user(M['M10']) is None, str(member_user(M['M10'])))

print('== (c+) admin saves a member matching a proven, unpaired account')
admin_save_user(admin, 0, name='Cara', username='cara', email='cara@example.com', password=PW, password2=PW)
cara = user_id('cara')
check('cara proven, nothing to pair yet', verified(cara)[:2] == ['cara@example.com', 'admin'])
M['M8'] = int(sql(f"INSERT INTO {t('cwmconnect_details')} (name, lname, alias, email_to, published, access, display_in_directory, "
                  f"params, sortname1, sortname2, sortname3, created_by_alias, metakey, metadesc, metadata, xreference, lat, lng, attribs, created, modified) "
                  f"VALUES ('E2E Cara', 'Cara', 'e2e-cara', 'cara@example.com', 1, 1, 1, '{{}}', '', '', '', '', '', '', '{{}}', '', 0, 0, '', "
                  f"UTC_TIMESTAMP(), UTC_TIMESTAMP()); SELECT LAST_INSERT_ID();")[0][0])
compat6 = sql(f"SELECT params FROM {t('extensions')} WHERE folder = 'behaviour' AND element = 'compat6'")[0][0]
sql(f"UPDATE {t('extensions')} SET enabled = 1, params = JSON_SET(params, '$.classes_aliases', '1') WHERE folder = 'behaviour' AND element = 'compat6'")
msgs = admin_save_member(admin, M['M8'])
sql(f"UPDATE {t('extensions')} SET enabled = 0, params = '{compat6}' WHERE folder = 'behaviour' AND element = 'compat6'")
check('member save went through', any('saved' in m.lower() for m in msgs), str(msgs))
check('M8 paired to cara by the content plugin', member_user(M['M8']) == cara, str(member_user(M['M8'])))

print('== OBSERVATION admin moves a paired account onto a second member address')
msgs = admin_save_user(admin, ann, email='second@example.com')
print('  admin sees:', msgs, '| ann email', user_row(ann)[0], '| M7', member_user(M['M7']), '| M9', member_user(M['M9']))

print('== (g)-(i) administrator approval mode')
users_params(useractivation=2)
clear_mail()
olive = register('Olive Owner', 'olive', 'approve1@example.com')
follow(Client(), activation_url(token_in(wait_for_mail('approve1@example.com'), 'token=')))
check('(g) still blocked after the owner click', user_row(olive)[1] == '1')
check('(g) proof recorded from the owner click', verified(olive) is not None and verified(olive)[:2] == ['approve1@example.com', 'activation'], str(verified(olive)))
check('(g) M4 not paired yet', member_user(M['M4']) is None)
msgs = admin_activate(admin, olive)
check('(h) Users list Activate unblocked olive', user_row(olive)[1] == '0', str(msgs))
check('(h) M4 paired to olive', member_user(M['M4']) == olive, str(member_user(M['M4'])))

ivy = register('Ivy Link', 'ivy', 'approve2@example.com')
follow(Client(), activation_url(token_in(wait_for_mail('approve2@example.com'), 'token=')))
admin_mail = wait_for_mail('admin@example.com', 'ivy')
site_admin = site_login(ADMIN_USER, ADMIN_PASS)
st, msgs = follow(site_admin, activation_url(token_in(admin_mail, 'token=')))
check('(i) the administrators link unblocked ivy', user_row(ivy)[1] == '0', str(msgs))
check('(i) M5 paired to ivy', member_user(M['M5']) == ivy, str(member_user(M['M5'])))

print('== (j) Self mode, approved from the Users list before the owner clicks')
users_params(useractivation=1)
jack = register('Jack Unclicked', 'jack', 'unclicked@example.com')
msgs = admin_activate(admin, jack)
check('jack unblocked by the admin', user_row(jack)[1] == '0', str(msgs))
check('no proof for jack', verified(jack) is None, str(verified(jack)))
check('M6 not paired', member_user(M['M6']) is None)

print('== Privacy')
rid = int(sql(f"INSERT INTO {t('privacy_requests')} (email, requested_at, status, request_type) "
              f"VALUES ('selfreg@example.com', UTC_TIMESTAMP(), 1, 'export'); SELECT LAST_INSERT_ID();")[0][0])
_, status, xml = admin.get(SITE + '/administrator/index.php?option=com_privacy&task=request.export&format=xml&id=%d' % rid)
check('export carries the proven email', 'cwmconnect_verified_email' in xml and 'selfreg@example.com' in xml, f'HTTP {status}, {len(xml)} bytes')
rid = int(sql(f"INSERT INTO {t('privacy_requests')} (email, requested_at, status, request_type) "
              f"VALUES ('selfreg@example.com', UTC_TIMESTAMP(), 1, 'remove'); SELECT LAST_INSERT_ID();")[0][0])
# The privacy plugin clears four NOT NULL member columns to NULL (a separate
# bug), so relax them for this removal and restore them afterwards.
RELAX = ("MODIFY `mobile` VARCHAR(255) NULL DEFAULT '', MODIFY `webpage` VARCHAR(255) NULL DEFAULT '', "
         "MODIFY `birthdate` DATETIME NULL, MODIFY `anniversary` DATETIME NULL")
sql(f"ALTER TABLE {t('cwmconnect_details')} {RELAX}")
_, _, body = admin.get(SITE + '/administrator/index.php?option=com_users&view=users')
_, _, body = admin.get(SITE + '/administrator/index.php?option=com_privacy&task=request.remove&id=%d&%s=1' % (rid, form_token(body)))
check('removal ran', any('removed' in m.lower() for m in messages(body)), str(messages(body)))
check('M2 unpaired by the removal', member_user(M['M2']) is None)
left = verified(sam)
check('no proof left holding the real address', left is None or left[0] != 'selfreg@example.com', str(left))
print('  OBSERVATION proof row after removal:', left, '| account email now', user_row(sam)[0])
sql(f"DELETE FROM {t('cwmconnect_details')} WHERE alias LIKE 'e2e-%' OR user_id IS NULL AND name = 'Removed'; "
    f"SET SESSION sql_mode = ''; "
    f"ALTER TABLE {t('cwmconnect_details')} MODIFY `mobile` VARCHAR(255) NOT NULL DEFAULT '', MODIFY `webpage` VARCHAR(255) NOT NULL DEFAULT '', "
    f"MODIFY `birthdate` DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00', MODIFY `anniversary` DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00'")
print('  restored the member columns:', sql(f"SELECT GROUP_CONCAT(CONCAT(COLUMN_NAME, ':', IS_NULLABLE)) FROM information_schema.COLUMNS "
                                           f"WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{t('cwmconnect_details')}' "
                                           f"AND COLUMN_NAME IN ('mobile','webpage','birthdate','anniversary')")[0][0])

failed = [label for label, ok in results if not ok]
print(f'\n{len(results) - len(failed)} passed, {len(failed)} failed')
for label in failed:
    print('  FAILED', label)
sys.exit(1 if failed else 0)
