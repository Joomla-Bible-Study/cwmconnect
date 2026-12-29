#!/usr/bin/env python3
"""Live check that the administrator's reports export is safe to open and share:
- a CSV export carries member columns only: the component's settings (Planning
  Center token, access code, geocoder key) are in no cell and no column name;
- a member's name that starts with = is written as text, not as a formula;
- a KML export still parses as XML when an address holds a CDATA end marker;
- the export sorts only on known columns, and a made-up one is not an SQL error;
- "Include hidden" is honoured only for a user who may see the full directory (a Super User),
  not for one who may only manage the component, and a granted override is written to the action log
  for CSV too.

The three settings are given throwaway values for the run and put back after.
Usage: reports_export_e2e.py <site-id>
"""
import csv
import io
import json
import os
import secrets
import sys
import urllib.error
import urllib.parse
import urllib.request
import xml.dom.minidom
import zipfile

here = os.path.dirname(os.path.abspath(__file__))
SITE_ARG = sys.argv[1]
sys.argv = ['smart_search_e2e.py', SITE_ARG]
ns = {'__file__': os.path.join(here, 'smart_search_e2e.py'), '__name__': 'harness'}
exec(open(ns['__file__']).read().split('plugins = sql(')[0], ns)
if ns['props'].get(f'builder.{SITE_ARG}.role', '').strip() != 'test':
    sys.exit(f'{SITE_ARG} is not a test site (builder.{SITE_ARG}.role=test); refusing to run.')
globals().update({k: ns[k] for k in ('sql', 't', 'php', 'admin_login', 'form_token', 'messages', 'Client', 'SITE_ID', 'SITE')})
results = []

COMPONENT = "element = 'com_cwmconnect' AND type = 'component'"
REPORTS = SITE + '/administrator/index.php?option=com_cwmconnect&view=reports'
FORMULA = '=HYPERLINK("http://example.invalid","x")'
BREAKOUT = 'Main St ]]> <b>x</b>'
SECRETS = {name: 're2e-' + secrets.token_hex(12) for name in ('pc_personal_access_token', 'access_code', 'geocode_api_key')}
ALIASES = ('re-e2e-formula', 're-e2e-cdata', 're-e2e-hidden')
USER = 're-e2e-limited'
GROUP_TITLE = 'e2e-reports-export'
HIDDEN_NAME = 'Hidden Person E2E'


def check(label, ok, detail=''):
    results.append(ok)
    print(('  PASS ' if ok else '  FAIL ') + label + (f'  [{detail}]' if detail and not ok else ''), flush=True)


def hexed(text):
    return "UNHEX('" + text.encode().hex() + "')"


def member(alias, name, address='', shown=1):
    return int(sql(f"INSERT INTO {t('cwmconnect_details')} (name, lname, alias, email_to, telephone, address, params, sortname1, sortname2, "
                   f"sortname3, created_by_alias, metakey, metadesc, metadata, xreference, lat, lng, attribs, published, access, "
                   f"display_in_directory, created, modified) VALUES ({hexed(name)}, 'Export', '{alias}', '{alias}@example.com', '', "
                   f"{hexed(address)}, '{{}}', '', '', '', '', '', '', '{{}}', '', 36.1, -86.8, '', 1, 2, {shown}, UTC_TIMESTAMP(), UTC_TIMESTAMP()); "
                   f"SELECT LAST_INSERT_ID();")[0][0])


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


def fetch(client, url):
    jar = next(h.cookiejar for h in client.op.handlers if isinstance(h, urllib.request.HTTPCookieProcessor))
    op = urllib.request.build_opener(NoRedirect(), urllib.request.HTTPCookieProcessor(jar))
    try:
        r = op.open(urllib.request.Request(url), timeout=180)
        return r.status, r.headers, r.read()
    except urllib.error.HTTPError as e:
        return e.code, e.headers, e.read()


def export(admin, cdtype, **extra):
    _, _, page = admin.get(REPORTS)
    query = {'option': 'com_cwmconnect', 'task': 'reports.export', 'cdtype': cdtype, 'report': 'e2e', form_token(page): '1', **extra}
    return fetch(admin, SITE + '/administrator/index.php?' + urllib.parse.urlencode(query))


def log_count():
    return int(sql(f"SELECT COUNT(*) FROM {t('action_logs')} WHERE message_language_key = 'COM_CWMCONNECT_ACTIONLOG_PRINT_HIDDEN'")[0][0])


def cleanup():
    sql(f"DELETE FROM {t('cwmconnect_details')} WHERE alias IN ({', '.join(repr(a) for a in ALIASES)})")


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
$data = ['name' => 'E2E Limited', 'username' => $argv[1], 'email' => 're-limited@example.com',
         'password' => $argv[2], 'password2' => $argv[2], 'groups' => [(int) $argv[3]], 'block' => 0, 'sendEmail' => 0];
$ok = $u->bind($data) && $u->save();
echo json_encode(['id' => $ok ? (int) $u->id : 0]);
"""

DROP_USER = r"""
$id = (int) \Joomla\CMS\User\UserHelper::getUserId($argv[1]);
echo json_encode(['dropped' => $id ? \Joomla\CMS\User\User::getInstance($id)->delete() : false]);
"""


def q(value):
    return "'" + str(value).replace("\\", "\\\\").replace("'", "\\'") + "'"


def rules_of(name):
    return sql(f"SELECT rules FROM {t('assets')} WHERE name = {q(name)}")[0][0]


def grant(asset, action, gid):
    rules = json.loads(rules_of(asset) or '{}')
    rules.setdefault(action, {})[str(gid)] = 1
    sql(f"UPDATE {t('assets')} SET rules = {q(json.dumps(rules))} WHERE name = {q(asset)}")


def limited_login(username, password):
    c = Client()
    f = c.form(SITE + '/administrator/index.php', lambda f: f.get('option') == 'com_login')
    f.set('username', username)
    f.set('passwd', password)
    _, status, body = c.submit(f)
    if status != 200 or 'name="passwd"' in body:
        raise RuntimeError('limited login failed: ' + '; '.join(messages(body)))
    return c


original = sql(f"SELECT params FROM {t('extensions')} WHERE {COMPONENT}")[0][0]
kml_row = int(sql(f"SELECT COUNT(*) FROM {t('cwmconnect_kml')} WHERE published = 1")[0][0])
cleanup()
root_rules, component_rules = rules_of('root.1'), rules_of('com_cwmconnect')
special_rules = sql(f"SELECT rules FROM {t('viewlevels')} WHERE id = 3")[0][0]
gid = 0
try:
    sets = ', '.join(f"'$.{k}', '{v}'" for k, v in SECRETS.items())
    sql(f"UPDATE {t('extensions')} SET params = JSON_SET(IF(JSON_VALID(params), params, '{{}}'), {sets}) WHERE {COMPONENT}")
    member('re-e2e-formula', FORMULA)
    member('re-e2e-cdata', 'Cdata Member', BREAKOUT)
    member('re-e2e-hidden', HIDDEN_NAME, shown=0)
    if kml_row == 0:
        sql(f"INSERT INTO {t('cwmconnect_kml')} (name, alias, description, published, metakey, metadesc, metadata, params, style, access) "
            f"VALUES ('re-e2e-kml', 're-e2e-kml', '', 1, '', '', '{{}}', '{{}}', '', 1)")
    admin = admin_login()

    print(f'== {SITE_ID}: the CSV export')
    st, headers, body = export(admin, 'csv', include_hidden='1')
    text = body.decode('utf-8', 'replace')
    check('the CSV comes back', st == 200 and headers.get('Content-Type', '').startswith('text/csv'), f'HTTP {st} {headers.get("Content-Type")}')
    for name, value in SECRETS.items():
        check(f'the {name} value is nowhere in it', value not in text)
    header = next(csv.reader(io.StringIO(text)), [])
    check('no settings column is in the header', not any(h.startswith(('pc_', 'geocode_', 'access_code', 'kml_', 'category_params'))
                                                    or h in ('params', 'metadata') for h in header), ','.join(header))
    rows = list(csv.DictReader(io.StringIO(text)))
    ours = [r for r in rows if r.get('alias') == 're-e2e-formula' or FORMULA in ''.join(r.values()) or "'" + FORMULA in ''.join(r.values())]
    check('a Super User\'s "Include hidden" brings in the hidden member', HIDDEN_NAME in text)
    check('the formula name is written as text', any(r.get('name') == "'" + FORMULA for r in rows),
          repr([r.get('name') for r in ours][:2]))
    check('no cell starts with a bare formula sign', not any(c[:1] in ('=', '@', '\t', '\r') for r in rows for c in r.values() if c))

    print('== the sort column')
    st, _, _ = export(admin, 'csv', filter_order='no_such_column')
    check('a made-up sort column is not an SQL error', st == 200, f'HTTP {st}')
    st, _, body = export(admin, 'csv', filter_order='a.name')
    check('a known sort column sorts', st == 200 and body[:3] != b'<!D')

    print('== the KML export')
    st, headers, body = export(admin, 'kml', include_hidden='1')
    parsed = False
    detail = f'HTTP {st} {headers.get("Content-Type")}'
    if st == 200:
        try:
            doc = zipfile.ZipFile(io.BytesIO(body)).read('doc.kml')
            xml.dom.minidom.parseString(doc)
            parsed = BREAKOUT.encode() in doc.replace(b']]]]><![CDATA[>', b']]>')
        except Exception as e:
            detail = f'{type(e).__name__}: {e}'
    check('it parses as XML and keeps the address', parsed, detail)
    for name, value in SECRETS.items():
        check(f'the {name} value is not in the KML', value.encode() not in body)

    print('== the action log')
    before = log_count()
    export(admin, 'csv', include_hidden='1')
    after_hidden = log_count()
    export(admin, 'csv')
    check('"Include hidden" on a CSV export is logged', after_hidden == before + 1, f'{before} -> {after_hidden}')
    check('an export without it is not', log_count() == after_hidden)
    print('== a user who may only manage the component')
    gid = php(GROUP, GROUP_TITLE)[0]['id']
    password = secrets.token_urlsafe(24)
    uid = php(MAKE_USER, USER, password, gid)[0]['id']
    check('the limited user and group exist', gid > 0 and uid > 0)
    grant('root.1', 'core.login.admin', gid)
    grant('com_cwmconnect', 'core.manage', gid)
    sql(f"UPDATE {t('viewlevels')} SET rules = {q(json.dumps(json.loads(special_rules) + [gid]))} WHERE id = 3")
    limited = limited_login(USER, password)
    before = log_count()
    st, headers, body = export(limited, 'csv', include_hidden='1')
    text = body.decode('utf-8', 'replace')
    check('their CSV export works', st == 200 and headers.get('Content-Type', '').startswith('text/csv') and 'Cdata Member' in text, f'HTTP {st}')
    check('"Include hidden" is ignored: no hidden member', HIDDEN_NAME not in text)
    check('... and no override is logged', log_count() == before)
    st, headers, body = export(limited, 'kml', include_hidden='1')
    check('their KML export has no hidden member either', st == 200 and HIDDEN_NAME.encode() not in body, f'HTTP {st}')
    grant('com_cwmconnect', 'cwmconnect.directory.full', gid)
    st, headers, body = export(limited, 'csv', include_hidden='1')
    check('with the full-directory permission the hidden member is included', HIDDEN_NAME in body.decode('utf-8', 'replace'))
    check('... and the override is logged', log_count() == before + 1)
finally:
    sql(f"UPDATE {t('extensions')} SET params = {hexed(original)} WHERE {COMPONENT}")
    if kml_row == 0:
        sql(f"DELETE FROM {t('cwmconnect_kml')} WHERE alias = 're-e2e-kml'")
    cleanup()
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
check('the settings are put back', sql(f"SELECT params FROM {t('extensions')} WHERE {COMPONENT}")[0][0] == original)

print(f'{sum(results)} passed, {len(results) - sum(results)} failed')
sys.exit(0 if all(results) else 1)
