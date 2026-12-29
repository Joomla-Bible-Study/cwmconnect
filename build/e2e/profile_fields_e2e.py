#!/usr/bin/env python3
"""Live check that a member's profile shows their custom fields, such as those
mapped from Planning Center, and keeps to who may see them:
- a field shows only to viewers its access level reaches;
- a member who chooses to hide their other details hides every custom field
  from the membership, but nothing else;
- church leadership still sees them;
- the choice is offered on the admin member form;
- the sync stores what Planning Center sends safely for each field type: a
  script in a paragraph field is stripped, a text field keeps a lone '<', and
  a link field keeps a web link but drops a javascript: one.

The member view level is set to Registered for the run and put back after.
Usage: profile_fields_e2e.py <site-id>
"""
import html
import os
import re
import sys

here = os.path.dirname(os.path.abspath(__file__))
SITE_ARG = sys.argv[1]
sys.argv = ['smart_search_e2e.py', SITE_ARG]
ns = {'__file__': os.path.join(here, 'smart_search_e2e.py'), '__name__': 'harness'}
exec(open(ns['__file__']).read().split('plugins = sql(')[0], ns)
if ns['props'].get(f'builder.{SITE_ARG}.role', '').strip() != 'test':
    sys.exit(f'{SITE_ARG} is not a test site (builder.{SITE_ARG}.role=test); refusing to run.')
globals().update({k: ns[k] for k in ('php', 'sql', 't', 'admin_login', 'site_login', 'admin_save_user', 'user_id', 'PW', 'SITE_ID', 'SITE')})
results = []

COMPONENT = "element = 'com_cwmconnect' AND type = 'component'"
VIEWER = 'pf-e2e-viewer'
SPECIAL = 3
XSS = "Line<script>document.title='x'</script>"

LESS_THAN = 'a < b and c > d'
WEB_LINK = 'https://example.org/pf-e2e'
SCRIPT_LINK = 'javascript:document.title=1'

WRITE = r"""
use CWM\Component\Cwmconnect\Administrator\Service\Pc\DatabaseCustomFieldWriter;

[$script, $memberId, $fieldId] = $argv;
$value = <<<'VALUE'
@VALUE@
VALUE;
echo json_encode(['written' => new DatabaseCustomFieldWriter($db)->writeValues((int) $memberId, [(int) $fieldId => [$value]])]);
"""


def write(member, field_id, value):
    """Write one value through the sync's custom-field writer; return (result, stored rows)."""
    written, _ = php(WRITE.replace('@VALUE@', value), member, field_id)
    return written, sql(f"SELECT value FROM {t('fields_values')} WHERE field_id = {field_id} AND item_id = '{member}'")


def check(label, ok, detail=''):
    results.append(ok)
    print(('  PASS ' if ok else '  FAIL ') + label + (f'  [{detail}]' if detail and not ok else ''), flush=True)


def field(name, title, access, ftype='text'):
    return int(sql(f"INSERT INTO {t('fields')} (context, group_id, title, name, label, default_value, type, note, description, state, required, "
                   f"params, fieldparams, language, created_time, modified_time, created_user_id, access) VALUES ('com_cwmconnect.member', 0, '{title}', "
                   f"'{name}', '{title}', '', '{ftype}', '', '', 1, 0, '{{}}', '{{}}', '*', UTC_TIMESTAMP(), UTC_TIMESTAMP(), 0, {access}); "
                   f"SELECT LAST_INSERT_ID();")[0][0])


def member():
    return int(sql(f"INSERT INTO {t('cwmconnect_details')} (name, lname, alias, email_to, telephone, params, sortname1, sortname2, sortname3, "
                   f"created_by_alias, metakey, metadesc, metadata, xreference, lat, lng, attribs, published, access, display_in_directory, "
                   f"created, modified) VALUES ('Ann Fieldwell', 'Fieldwell', 'pf-e2e-ann', 'pf-e2e-ann@example.com', '', '{{}}', '', '', '', '', "
                   f"'', '', '{{}}', '', 0, 0, '', 1, 2, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP()); SELECT LAST_INSERT_ID();")[0][0])


def profile(c, mid):
    _, status, body = c.get(SITE + f'/index.php?option=com_cwmconnect&view=profile&id={mid}')
    return status, html.unescape(body)


def cleanup():
    sql(f"DELETE FROM {t('fields_values')} WHERE field_id IN (SELECT id FROM {t('fields')} WHERE name LIKE 'pf-e2e-%'); "
        f"DELETE FROM {t('fields')} WHERE name LIKE 'pf-e2e-%'; "
        f"DELETE FROM {t('cwmconnect_details')} WHERE alias = 'pf-e2e-ann'; "
        f"DELETE m FROM {t('user_usergroup_map')} m JOIN {t('users')} u ON u.id = m.user_id WHERE u.username = '{VIEWER}'; "
        f"DELETE FROM {t('users')} WHERE username = '{VIEWER}'")


level = sql(f"SELECT COALESCE(JSON_UNQUOTE(JSON_EXTRACT(params, '$.member_access')), '<none>') FROM {t('extensions')} WHERE {COMPONENT}")[0][0]
cleanup()
try:
    sql(f"UPDATE {t('extensions')} SET params = JSON_SET(IF(JSON_VALID(params), params, '{{}}'), '$.member_access', '2') WHERE {COMPONENT}")
    admin = admin_login()
    admin_save_user(admin, 0, name=VIEWER, username=VIEWER, email=f'{VIEWER}@example.com', password=PW, password2=PW)
    ann = member()
    gifts = field('pf-e2e-gifts', 'PF Gifts', 1)
    note = field('pf-e2e-note', 'PF Staff note', SPECIAL)
    sql(f"INSERT INTO {t('fields_values')} (field_id, item_id, value) VALUES ({gifts}, '{ann}', 'Teaching'), ({note}, '{ann}', 'Staff only')")
    viewer = site_login(VIEWER, PW)

    print(f'== {SITE_ID}: an ordinary member looks at Ann')
    status, body = profile(viewer, ann)
    check("the profile shows Ann's custom field and its value", status == 200 and 'PF Gifts' in body and 'Teaching' in body, f'HTTP {status}')
    check('but not a field set to a level the viewer lacks', 'PF Staff note' not in body and 'Staff only' not in body)
    check('with no PHP warning or notice', not re.search(r'<b>(Warning|Notice|Deprecated)</b>', body))

    print(f'== {SITE_ID}: a script in a paragraph value from Planning Center')
    para = field('pf-e2e-para', 'PF About', 1, 'textarea')
    written, stored = write(ann, para, XSS)
    check('the sync writes the value', written.get('written') == 1 and len(stored) == 1, f'{written} {stored}')
    check('without the script element', stored != [] and '<script' not in stored[0][0].lower() and 'Line' in stored[0][0], stored)
    status, body = profile(viewer, ann)
    about = re.search(r'PF About</dt>\s*<dd[^>]*>(.*?)</dd>', body, re.S)
    check('the profile shows the text but carries no script', status == 200 and about is not None and 'Line' in about.group(1) and '<script' not in about.group(1).lower() and '<script>document.title' not in body,
          f'HTTP {status} {about.group(1) if about else None}')

    print(f'== {SITE_ID}: a lone "<" in a text value, and links')
    plain = field('pf-e2e-plain', 'PF Plain', 1, 'text')
    written, stored = write(ann, plain, LESS_THAN)
    check('a text field keeps a lone "<" as Planning Center sent it', [list(r) for r in stored] == [[LESS_THAN]], stored)
    link = field('pf-e2e-link', 'PF Link', 1, 'url')
    written, stored = write(ann, link, WEB_LINK)
    check('a link field keeps a web link', [list(r) for r in stored] == [[WEB_LINK]], stored)
    written, stored = write(ann, link, SCRIPT_LINK)
    # sql() drops empty values, so an empty stored value reads back as no row.
    check('but stores a javascript: link empty', [list(r) for r in stored] in ([['']], [[None]], [[]], []), stored)
    # profile() unescapes the page, so this check reads the raw HTML.
    _, status, raw = viewer.get(SITE + f'/index.php?option=com_cwmconnect&view=profile&id={ann}')
    plain_dd = re.search(r'PF Plain</dt>\s*<dd[^>]*>(.*?)</dd>', raw, re.S)
    check('the profile shows the text field escaped, with its "<"', status == 200 and plain_dd is not None and 'a &lt; b and c &gt; d' in plain_dd.group(1), f'HTTP {status} {plain_dd.group(1) if plain_dd else None}')
    check('and no javascript: link', 'javascript:document.title' not in html.unescape(raw))

    print(f'== {SITE_ID}: Ann hides her other details')
    sql(f"UPDATE {t('cwmconnect_details')} SET hidden_fields = 'extras' WHERE id = {ann}")
    status, body = profile(viewer, ann)
    check('the member no longer sees her custom fields', status == 200 and 'PF Gifts' not in body and 'Teaching' not in body, f'HTTP {status}')
    check('but still sees what she did not hide', 'pf-e2e-ann@example.com' in body)
    status, body = profile(site_login(ns['ADMIN_USER'], ns['ADMIN_PASS']), ann)
    check('leadership still sees every field', status == 200 and 'Teaching' in body and 'Staff only' in body, f'HTTP {status}')

    _, _, body = admin.get(SITE + f'/administrator/index.php?option=com_cwmconnect&task=member.edit&id={ann}')
    check('the admin member form offers the "Other details" choice, ticked', re.search(r'<input[^>]*name="jform\[hidden_fields\]\[\]"[^>]*value="extras"[^>]*checked', body) is not None)
finally:
    cleanup()
    if level == '<none>':
        sql(f"UPDATE {t('extensions')} SET params = JSON_REMOVE(params, '$.member_access') WHERE {COMPONENT} AND JSON_VALID(params)")
    else:
        sql(f"UPDATE {t('extensions')} SET params = JSON_SET(params, '$.member_access', '{level}') WHERE {COMPONENT}")

check('the member view level is put back', sql(f"SELECT COALESCE(JSON_UNQUOTE(JSON_EXTRACT(params, '$.member_access')), '<none>') FROM {t('extensions')} WHERE {COMPONENT}")[0][0] == level)
print(f'{sum(results)} passed, {len(results) - sum(results)} failed')
sys.exit(0 if all(results) else 1)
