#!/usr/bin/env python3
"""Live check of the Planning Center lock on the admin member form: what it
shows, and that a save keeps a synced member's locked columns, membership and
mapped custom fields whatever is posted, while a member entered by hand has
them typed in. Usage: lock_e2e.py <site-id>
"""
import json
import os
import re
import sys

here = os.path.dirname(os.path.abspath(__file__))
SITE_ARG = sys.argv[1]
sys.argv = ['smart_search_e2e.py', SITE_ARG]
ns = {'__file__': os.path.join(here, 'smart_search_e2e.py'), '__name__': 'harness'}
exec(open(ns['__file__']).read().split('plugins = sql(')[0], ns)
globals().update({k: ns[k] for k in ('sql', 't', 'admin_login', 'messages', 'SITE_ID', 'SITE')})
results = []


def check(label, ok, detail=''):
    results.append(ok)
    print(('  PASS ' if ok else '  FAIL ') + label + (f'  [{detail}]' if detail else ''), flush=True)


def member(alias, pc='NULL'):
    sql(f"DELETE FROM {t('cwmconnect_details')} WHERE alias = '{alias}'")
    return int(sql(f"INSERT INTO {t('cwmconnect_details')} (name, lname, alias, email_to, telephone, birthdate, params, sortname1, sortname2, "
                   f"sortname3, created_by_alias, metakey, metadesc, metadata, xreference, lat, lng, attribs, published, access, display_in_directory, "
                   f"pc_person_id, created, modified) VALUES ('{alias} Zanzibar', 'Zanzibar', '{alias}', '{alias}@example.com', '555-0123', "
                   f"'1970-04-02 00:00:00', '{{}}', '', '', '', '', '', '', '{{}}', '', 0, 0, '', 1, 2, 1, {pc}, UTC_TIMESTAMP(), UTC_TIMESTAMP()); "
                   f"SELECT LAST_INSERT_ID();")[0][0])


def field(name, ftype, required=0, fieldparams='{}'):
    return int(sql(f"INSERT INTO {t('fields')} (context, group_id, title, name, label, default_value, type, note, description, state, required, "
                   f"params, fieldparams, language, created_time, modified_time, created_user_id, access) VALUES ('com_cwmconnect.member', 0, '{name}', "
                   f"'{name}', '{name}', '', '{ftype}', '', '', 1, {required}, '{{}}', '{fieldparams}', '*', UTC_TIMESTAMP(), UTC_TIMESTAMP(), 0, 1); "
                   f"SELECT LAST_INSERT_ID();")[0][0])


def value(field_id, mid, *values):
    sql(f"DELETE FROM {t('fields_values')} WHERE field_id = {field_id} AND item_id = '{mid}'")
    for v in values:
        sql(f"INSERT INTO {t('fields_values')} (field_id, item_id, value) VALUES ({field_id}, '{mid}', '{v}')")


def stored(field_id, mid):
    return sorted(r[0] for r in sql(f"SELECT value FROM {t('fields_values')} WHERE field_id = {field_id} AND item_id = '{mid}'"))


def column(mid, name):
    return sql(f"SELECT {name} FROM {t('cwmconnect_details')} WHERE id = {mid}")[0][0]


def edit(c, mid):
    url = SITE + f'/administrator/index.php?option=com_cwmconnect&task=member.edit&id={mid}'
    _, _, body = c.get(url)
    return body, c.form(url, lambda f: f.attrs.get('name') == 'adminForm')


def tag(body, name):
    m = re.search(r'<input[^>]*name="' + re.escape(name) + r'"[^>]*>', body)
    return m.group(0) if m else ''


def save(c, form, extra=()):
    for k, v in extra:
        form.set(k, v)
    form.set('task', 'member.save')
    _, status, body = c.submit(form)
    return status, messages(body)


def cleanup():
    sql(f"DELETE FROM {t('cwmconnect_pc_field_map')} WHERE pc_field_slug LIKE 'lk-e2e-%'; "
        f"DELETE FROM {t('fields_values')} WHERE field_id IN (SELECT id FROM {t('fields')} WHERE name LIKE 'lk-e2e-%'); "
        f"DELETE FROM {t('fields')} WHERE name LIKE 'lk-e2e-%'; "
        f"DELETE FROM {t('cwmconnect_details')} WHERE alias IN ('lock-synced', 'lock-manual')")


cleanup()
try:
    print(f'== {SITE_ID}: a synced member')
    text = field('lk-e2e-text', 'text')
    req = field('lk-e2e-req', 'text', required=1)
    boxes = field('lk-e2e-boxes', 'checkboxes', fieldparams=json.dumps({'options': {
        'options0': {'name': 'Choir', 'value': 'Choir'}, 'options1': {'name': 'Ushers', 'value': 'Ushers'}}}))
    free = field('lk-e2e-free', 'text')
    for pc_field, fid in ((9911, text), (9912, req), (9913, boxes)):
        sql(f"INSERT INTO {t('cwmconnect_pc_field_map')} (pc_field_id, pc_field_slug, pc_field_name, joomla_field_id, created_at) "
            f"VALUES ({pc_field}, 'lk-e2e-{pc_field}', 'LK {pc_field}', {fid}, UTC_TIMESTAMP())")
    synced = member('lock-synced', pc=990501)
    sql(f"UPDATE {t('cwmconnect_details')} SET pc_membership = 'Member' WHERE id = {synced}")
    value(text, synced, 'PC Value')
    value(req, synced, 'PC Required')
    value(boxes, synced, 'Choir', 'Ushers')
    value(free, synced, 'Local note')

    admin = admin_login()
    body, form = edit(admin, synced)
    check('its own locked columns show read-only', all('readonly' in tag(body, f'jform[{n}]') for n in ('name', 'lname', 'telephone')),
          tag(body, 'jform[name]')[:120])
    check("its Planning Center membership shows, read-only, and the old member status is gone",
          'readonly' in tag(body, 'jform[pc_membership]') and 'value="Member"' in tag(body, 'jform[pc_membership]') and 'jform[mstatus]' not in body,
          tag(body, 'jform[pc_membership]')[:160])
    check('its mapped custom fields show disabled', 'disabled' in tag(body, 'jform[com_fields][lk-e2e-text]')
          and 'disabled' in tag(body, 'jform[com_fields][lk-e2e-req]') and 'disabled' in tag(body, 'jform[com_fields][lk-e2e-boxes][]'),
          tag(body, 'jform[com_fields][lk-e2e-text]')[:120])
    check('an unmapped custom field stays editable', tag(body, 'jform[com_fields][lk-e2e-free]') != ''
          and 'disabled' not in tag(body, 'jform[com_fields][lk-e2e-free]'), tag(body, 'jform[com_fields][lk-e2e-free]')[:120])

    status, msgs = save(admin, form, [('jform[com_fields][lk-e2e-free]', 'Edited note'), ('jform[sortname1]', 'Edited sort')])
    check('saving the form as shown works, with a required mapped field among the locked ones', any('saved' in m.lower() for m in msgs),
          f'HTTP {status} {msgs}')
    check('... the editable column and custom field are saved', column(synced, 'sortname1') == 'Edited sort'
          and stored(free, synced) == ['Edited note'], f"{column(synced, 'sortname1')} {stored(free, synced)}")
    check('... and every locked custom field keeps its value', stored(text, synced) == ['PC Value'] and stored(req, synced) == ['PC Required']
          and stored(boxes, synced) == ['Choir', 'Ushers'], f'{stored(text, synced)} {stored(req, synced)} {stored(boxes, synced)}')

    _, form = edit(admin, synced)
    status, msgs = save(admin, form, [('jform[name]', 'Hacked Name'), ('jform[lname]', 'Hacked'), ('jform[telephone]', '000'),
                                      ('jform[birthdate]', '1999-01-01 00:00:00'), ('jform[pc_membership]', 'Hacked')])
    check('a save posting changes to locked columns keeps theirs', column(synced, 'name') == 'lock-synced Zanzibar'
          and column(synced, 'lname') == 'Zanzibar' and column(synced, 'telephone') == '555-0123'
          and column(synced, 'birthdate').startswith('1970-04-02') and column(synced, 'pc_membership') == 'Member',
          f"HTTP {status} {msgs} {column(synced, 'name')} {column(synced, 'telephone')} {column(synced, 'birthdate')} {column(synced, 'pc_membership')}")

    _, form = edit(admin, synced)
    status, msgs = save(admin, form, [('jform[com_fields][lk-e2e-text]', 'Hacked'), ('jform[com_fields][lk-e2e-boxes][]', 'Ushers')])
    check('a save posting a locked custom field changes nothing', stored(text, synced) == ['PC Value']
          and stored(boxes, synced) == ['Choir', 'Ushers'], f'HTTP {status} {msgs} {stored(text, synced)} {stored(boxes, synced)}')

    print('== a member entered by hand')
    manual = member('lock-manual')
    value(text, manual, 'Own value')
    body, form = edit(admin, manual)
    check('nothing is locked', 'readonly' not in tag(body, 'jform[name]') and tag(body, 'jform[com_fields][lk-e2e-text]') != ''
          and 'disabled' not in tag(body, 'jform[com_fields][lk-e2e-text]') and tag(body, 'jform[pc_membership]') != ''
          and 'readonly' not in tag(body, 'jform[pc_membership]'), tag(body, 'jform[name]')[:120])
    status, msgs = save(admin, form, [('jform[name]', 'Renamed Zanzibar'), ('jform[com_fields][lk-e2e-text]', 'Changed value'),
                                      ('jform[com_fields][lk-e2e-req]', 'Filled in'), ('jform[pc_membership]', 'Regular Attender')])
    check('... and its columns, membership and custom fields save', column(manual, 'name') == 'Renamed Zanzibar'
          and column(manual, 'pc_membership') == 'Regular Attender' and stored(text, manual) == ['Changed value'],
          f"HTTP {status} {msgs} {column(manual, 'name')} {column(manual, 'pc_membership')} {stored(text, manual)}")
finally:
    cleanup()

print(f'{sum(results)} passed, {len(results) - sum(results)} failed')
sys.exit(0 if all(results) else 1)
