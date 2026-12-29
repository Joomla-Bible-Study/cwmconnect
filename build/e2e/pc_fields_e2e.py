#!/usr/bin/env python3
"""Live check of the Planning Center field picker (PC Field Mappings → From
Planning Center).

Planning Center is faked by a static file the test site serves to itself, so
the component's own client reads it. The check covers:
- the picker's messages when Planning Center isn't set up or can't be read;
- the rows: which fields are listed, the matching field it picks, and the
  field the Options already use;
- a save that makes text, text area and yes/no fields and maps an existing
  one;
- the yes/no field holding Planning Center's own "true" as Yes;
- submissions that are refused whole, with nothing written.

Every setting it changes is put back, and everything it makes is removed.
Usage: pc_fields_e2e.py <site-id>
"""
import html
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
globals().update({k: ns[k] for k in ('sql', 't', 'php', 'admin_login', 'messages', 'SITE_ID', 'SITE', 'SITE_DIR')})
results = []

COMPONENT = "element = 'com_cwmconnect' AND type = 'component'"
PICKER = SITE + '/administrator/index.php?option=com_cwmconnect&view=pcfields'
SAVE = SITE + '/administrator/index.php?option=com_cwmconnect&task=pcfields.save'
FAKE_DIR = 'pcf-e2e'
FAKE_BASE = f'http://localhost/{FAKE_DIR}'
SETTINGS = ('pc_personal_access_token', 'pc_application_id', 'pc_field_board')
CONFIG_FILE = os.path.join(SITE_DIR, 'configuration.php')
CONFIG_BEFORE = open(CONFIG_FILE).read()
PC = {'gifts': 991001, 'shirt': 991002, 'board': 991003, 'volunteer': 991004, 'notes': 991005, 'section': 991006, 'photo': 991007, 'hat': 991008}

WRITE = r"""
use CWM\Component\Cwmconnect\Administrator\Service\Pc\DatabaseCustomFieldWriter;

[$script, $memberId, $fieldId] = $argv;
echo json_encode(['written' => new DatabaseCustomFieldWriter($db)->writeValues((int) $memberId, [(int) $fieldId => ['true']])]);
"""

REMOVE_ASSETS = r"""
use Joomla\CMS\Table\Asset;

$removed = 0;
foreach (array_slice($argv, 1) as $name) {
    $asset = new Asset($db);
    if ($asset->loadByName($name) && $asset->delete()) {
        $removed++;
    }
}
echo json_encode(['removed' => $removed]);
"""


def check(label, ok, detail=''):
    results.append(ok)
    print(('  PASS ' if ok else '  FAIL ') + label + (f'  [{detail}]' if detail and not ok else ''), flush=True)


def q(value):
    return "'" + str(value).replace("\\", "\\\\").replace("'", "\\'") + "'"


def ctr(*cmd):
    return subprocess.run(['ddev', 'exec', '--raw', *cmd], cwd=SITE_DIR, capture_output=True, text=True).stdout.strip()


def definition(key, name, data_type, tab):
    return {'type': 'FieldDefinition', 'id': str(PC[key]), 'attributes': {'slug': f'pcf-e2e-{key}', 'name': name, 'data_type': data_type},
            'relationships': {'tab': {'data': {'type': 'Tab', 'id': tab}}}}


def serve(path):
    """Serve the fake field list at FAKE_BASE + path; Planning Center's query string is ignored by a static file."""
    target = os.path.join(SITE_DIR, FAKE_DIR, path)
    os.makedirs(os.path.dirname(target), exist_ok=True)
    with open(target, 'w') as fh:
        json.dump({
            'data': [
                definition('gifts', 'Spiritual gifts', 'checkboxes', '1'),
                definition('shirt', 'Shirt size', 'select', '2'),
                definition('board', 'Church board member', 'boolean', '1'),
                definition('volunteer', 'Volunteer', 'boolean', '1'),
                definition('notes', 'Notes', 'text', '2'),
                definition('section', 'Section', 'header', '2'),
                definition('photo', 'Photo ID', 'file', '2'),
                definition('hat', 'Hat size', 'select', '2'),
            ],
            'included': [{'type': 'Tab', 'id': '1', 'attributes': {'name': 'Ministry'}}, {'type': 'Tab', 'id': '2', 'attributes': {'name': 'Personal'}}],
            'links': {},
        }, fh)
    subprocess.run(['ddev', 'mutagen', 'sync'], cwd=SITE_DIR, capture_output=True)


def setting(key, value):
    sql(f"UPDATE {t('extensions')} SET params = JSON_SET(IF(JSON_VALID(params), params, '{{}}'), '$.{key}', {q(value)}) WHERE {COMPONENT}")


def base_url(url):
    """Point the client at the fake: the API base is a server setting (configuration.php), not an Option."""
    text = CONFIG_BEFORE.rstrip()
    assert text.endswith('}')
    with open(CONFIG_FILE, 'w') as fh:
        fh.write(text[:-1] + f"\tpublic $cwmconnect_pc_base_url = '{url}';\n}}\n")
    subprocess.run(['ddev', 'mutagen', 'sync'], cwd=SITE_DIR, capture_output=True)
    # PHP's opcache may keep serving the old configuration.php for a few seconds; no request may reach the real API meanwhile.
    time.sleep(8)


def saved_setting(key):
    return sql(f"SELECT COALESCE(JSON_UNQUOTE(JSON_EXTRACT(params, '$.{key}')), '<none>') FROM {t('extensions')} WHERE {COMPONENT}")[0][0]


def field(title, ftype='text', name=None):
    name = name or 'pcf-e2e-' + title.lower().replace(' ', '-')
    return int(sql(f"INSERT INTO {t('fields')} (context, group_id, title, name, label, default_value, type, note, description, state, required, "
                   f"params, fieldparams, language, created_time, modified_time, created_user_id, access) VALUES ('com_cwmconnect.member', 0, {q(title)}, "
                   f"{q(name)}, {q(title)}, '', '{ftype}', '', '', 1, 0, '{{}}', '{{}}', '*', UTC_TIMESTAMP(), UTC_TIMESTAMP(), 0, 1); "
                   f"SELECT LAST_INSERT_ID();")[0][0])


def member(alias):
    return int(sql(f"INSERT INTO {t('cwmconnect_details')} (name, lname, alias, email_to, telephone, params, sortname1, sortname2, sortname3, "
                   f"created_by_alias, metakey, metadesc, metadata, xreference, lat, lng, attribs, published, access, display_in_directory, "
                   f"created, modified) VALUES ('Pia Zanzibar', 'Zanzibar', {q(alias)}, '', '', '{{}}', '', '', '', '', '', '', '{{}}', '', 0, 0, '', "
                   f"1, 2, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP()); SELECT LAST_INSERT_ID();")[0][0])


def maps():
    return {int(r[0]): int(r[1]) for r in sql(f"SELECT pc_field_id, joomla_field_id FROM {t('cwmconnect_pc_field_map')} WHERE pc_field_id BETWEEN 991001 AND 991099")}


def made():
    rows = sql(f"SELECT id, name, type, access, state, asset_id, fieldparams FROM {t('fields')} WHERE name LIKE 'pc-pcf-e2e-%'")
    return {r[1]: {'id': int(r[0]), 'type': r[2], 'access': int(r[3]), 'state': int(r[4]), 'asset': int(r[5]), 'fieldparams': r[6]} for r in rows}


def row(body, key):
    """The picker's cell for one Planning Center field: its select, or what it is mapped to."""
    m = re.search(r'<th scope="row">\s*' + re.escape(key) + r'.*?</tr>', body, re.S)
    return m.group(0) if m else ''


def picker_form(c):
    return c.form(PICKER, lambda f: f.attrs.get('id') == 'adminForm')


def submit(c, choices):
    form = picker_form(c)
    for name, value in choices.items():
        form.set(f'choice[{PC[name] if name in PC else name}]', str(value))
    form.set('task', 'pcfields.save')
    _, status, body = c.submit(form)
    return status, messages(body)


def cleanup():
    names = [r[0] for r in sql(f"SELECT CONCAT('com_cwmconnect.field.', id) FROM {t('fields')} WHERE name LIKE 'pc-pcf-e2e-%'")]
    if names:
        php(REMOVE_ASSETS, *names)
    sql(f"DELETE FROM {t('cwmconnect_pc_field_map')} WHERE pc_field_id BETWEEN 991001 AND 991099; "
        f"DELETE FROM {t('fields_values')} WHERE field_id IN (SELECT id FROM {t('fields')} WHERE name LIKE 'pc-pcf-e2e-%' OR name LIKE 'pcf-e2e-%'); "
        f"DELETE FROM {t('fields')} WHERE name LIKE 'pc-pcf-e2e-%' OR name LIKE 'pcf-e2e-%'; "
        f"DELETE FROM {t('cwmconnect_details')} WHERE alias = 'pcf-e2e-member'")
    subprocess.run(['rm', '-rf', os.path.join(SITE_DIR, FAKE_DIR)])
    subprocess.run(['ddev', 'mutagen', 'sync'], cwd=SITE_DIR, capture_output=True)


original = {key: saved_setting(key) for key in SETTINGS}
cleanup()
try:
    admin = admin_login()

    print(f'== {SITE_ID}: the picker before Planning Center is set up')
    setting('pc_personal_access_token', '')
    _, status, body = admin.get(PICKER)
    check("with no token it says Planning Center isn't set up", status == 200 and "Planning Center isn't set up" in html.unescape(body), f'HTTP {status}')

    base_url(FAKE_BASE + '-missing')
    setting('pc_personal_access_token', 'pcf-e2e-token')
    setting('pc_application_id', 'pcf-e2e-app')
    _, status, body = admin.get(PICKER)
    check("when Planning Center can't be read it says why", status == 200 and "Couldn't read the fields from Planning Center" in html.unescape(body) and ('404' in body or 'redirect' in body), f'HTTP {status}')

    print(f'== {SITE_ID}: the picker with Planning Center (faked)')
    serve('people/v2/field_definitions')
    reached = ctr('curl', '-s', '-o', '/dev/null', '-w', '%{http_code}', FAKE_BASE + '/people/v2/field_definitions?include=tab&per_page=100')
    check('the fake Planning Center answers inside the site', reached == '200', reached)
    base_url(FAKE_BASE)
    setting('pc_field_board', 'pcf-e2e-board')
    gifts = field('Spiritual Gifts')
    spare = field('Spare', name='pcf-e2e-spare')
    _, status, body = admin.get(PICKER)
    check('the picker lists the fields that hold member data', status == 200 and all(row(body, n) for n in ('Spiritual gifts', 'Shirt size', 'Church board member', 'Volunteer', 'Notes', 'Hat size')), f'HTTP {status}')
    check('and leaves out headers and files', 'Section' not in body and 'Photo ID' not in body)
    check('it shows each field with its tab', 'Ministry' in row(body, 'Spiritual gifts') and 'Personal' in row(body, 'Shirt size'))
    check('the Joomla field with the same name is chosen for you', re.search(rf'<option value="{gifts}"\s+selected', row(body, 'Spiritual gifts')) is not None, row(body, 'Spiritual gifts')[:300])
    check('a field the Options use says so, with nothing chosen', 'The Options already use this field' in row(body, 'Church board member')
          and ' selected' not in row(body, 'Church board member'))
    check('no PHP warning or notice on the picker', not re.search(r'<b>(Warning|Notice|Deprecated)</b>', body))

    print(f'== {SITE_ID}: saving choices')
    before = maps()
    status, msgs = submit(admin, {'gifts': gifts, 'shirt': 'new', 'volunteer': 'new', 'notes': 'new', 'board': '', 'hat': ''})
    check('the save reports what it did', any('4 Planning Center fields mapped' in m and '3 new Joomla fields created' in m for m in msgs), str(msgs))
    fields, mapped = made(), maps()
    level = int(sql(f"SELECT COALESCE(JSON_UNQUOTE(JSON_EXTRACT(params, '$.member_access')), 2) FROM {t('extensions')} WHERE {COMPONENT}")[0][0])
    check('it made a text, a text area and a yes/no field', {n: f['type'] for n, f in fields.items()}
          == {'pc-pcf-e2e-shirt': 'text', 'pc-pcf-e2e-volunteer': 'radio', 'pc-pcf-e2e-notes': 'textarea'}, str(fields))
    check('published, for the member view level, each with its permissions record', all(f['state'] == 1 and f['access'] == level and f['asset'] > 0 for f in fields.values()), str(fields))
    volunteer = fields.get('pc-pcf-e2e-volunteer', {})
    check("the yes/no field's options are Planning Center's true and false", json.loads(volunteer.get('fieldparams') or '{}').get('options')
          == {'options0': {'name': 'JYES', 'value': 'true'}, 'options1': {'name': 'JNO', 'value': 'false'}}, volunteer.get('fieldparams'))
    check('each chosen field is mapped, and nothing else', mapped == {
        **before, PC['gifts']: gifts, PC['shirt']: fields.get('pc-pcf-e2e-shirt', {}).get('id'), PC['volunteer']: volunteer.get('id'),
        PC['notes']: fields.get('pc-pcf-e2e-notes', {}).get('id')}, str(mapped))
    _, _, body = admin.get(PICKER)
    check('the picker then shows them mapped', 'Mapped to Spiritual Gifts' in row(body, 'Spiritual gifts') and 'Mapped to Shirt size' in row(body, 'Shirt size')
          and '<select' in row(body, 'Hat size'))

    print(f'== {SITE_ID}: a yes/no value from Planning Center')
    mid = member('pcf-e2e-member')
    written, notices = php(WRITE, mid, volunteer.get('id', 0))
    _, _, body = admin.get(SITE + f'/administrator/index.php?option=com_cwmconnect&task=member.edit&id={mid}')
    radios = re.findall(r'<input[^>]*name="jform\[com_fields\]\[pc-pcf-e2e-volunteer\]"[^>]*>', body)
    yes = [r for r in radios if 'value="true"' in r]
    label = re.search(r'<label[^>]*for="' + re.escape(re.search(r'id="([^"]+)"', yes[0]).group(1) if yes else 'none') + r'"[^>]*>\s*([^<]+?)\s*<', body)
    check('the sync writes "true", and the member form shows Yes ticked', written.get('written') == 1 and yes and 'checked' in yes[0] and label is not None and label.group(1) == 'Yes',
          f'{written} {radios[:2]} {label.group(1) if label else None}')

    print(f'== {SITE_ID}: refused whole, nothing written')
    count = (len(maps()), len(made()))
    status, msgs = submit(admin, {'hat': gifts})
    check('a Joomla field that is already mapped is refused', any("can't be used" in m for m in msgs) and any('Nothing was saved' in m for m in msgs), str(msgs))
    status, msgs = submit(admin, {'board': spare, 'hat': spare})
    check('one Joomla field chosen twice is refused', any('more than one' in m for m in msgs), str(msgs))
    status, msgs = submit(admin, {'hat': 'new', '123456': 'new'})
    check('a Planning Center field that does not exist is refused, with the rest', any('has no field 123456' in m for m in msgs), str(msgs))
    admin.post(SAVE, [('choice[991008]', 'new'), ('task', 'pcfields.save')])
    check('a save without the form token changes nothing', (len(maps()), len(made())) == count, f'{count} -> {(len(maps()), len(made()))}')
finally:
    with open(CONFIG_FILE, 'w') as fh:
        fh.write(CONFIG_BEFORE)
    subprocess.run(['ddev', 'mutagen', 'sync'], cwd=SITE_DIR, capture_output=True)
    cleanup()
    for key, value in original.items():
        if value == '<none>':
            sql(f"UPDATE {t('extensions')} SET params = JSON_REMOVE(params, '$.{key}') WHERE {COMPONENT} AND JSON_VALID(params)")
        else:
            setting(key, value)

check('the settings are put back as they were', {key: saved_setting(key) for key in SETTINGS} == original)
check('everything it made is gone', maps() == {} and made() == {} and int(sql(f"SELECT COUNT(*) FROM {t('assets')} WHERE name LIKE 'com_cwmconnect.field.%' "
                                                                        f"AND id NOT IN (SELECT asset_id FROM {t('fields')})")[0][0]) == 0)

print(f'{sum(results)} passed, {len(results) - sum(results)} failed')
sys.exit(0 if all(results) else 1)
