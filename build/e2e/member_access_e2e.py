#!/usr/bin/env python3
"""Live check of the member view level for hand-entered members: the one-time
move on update, the new-member default, and members following an Options save.
Installs the freshly built package itself, after setting up the rows the update
must move. Usage: member_access_e2e.py <site-id>
"""
import glob
import os
import re
import subprocess
import sys

here = os.path.dirname(os.path.abspath(__file__))
SITE_ARG = sys.argv[1]
sys.argv = ['smart_search_e2e.py', SITE_ARG]
ns = {'__file__': os.path.join(here, 'smart_search_e2e.py'), '__name__': 'harness'}
exec(open(ns['__file__']).read().split('plugins = sql(')[0], ns)
globals().update({k: ns[k] for k in ('sql', 't', 'php', 'link', 'admin_login', 'messages', 'REMOVE', 'SITE_ID', 'SITE', 'SITE_DIR')})
# The package composer build made last (build_install.sh builds it).
ZIPS = glob.glob(os.path.join(here, '..', 'dist', 'pkg_cwmconnect-*.zip'))
if not ZIPS:
    sys.exit('No package in build/dist: run composer build first.')
ZIP = max(ZIPS, key=os.path.getmtime)
results = []


def check(label, ok, detail=''):
    results.append(ok)
    print(('  PASS ' if ok else '  FAIL ') + label + (f'  [{detail}]' if detail else ''), flush=True)


def row(alias, access, pc='NULL'):
    sql(f"DELETE FROM {t('cwmconnect_details')} WHERE alias = '{alias}'")
    return int(sql(f"INSERT INTO {t('cwmconnect_details')} (name, lname, alias, email_to, params, sortname1, sortname2, sortname3, "
                   f"created_by_alias, metakey, metadesc, metadata, xreference, lat, lng, attribs, published, access, display_in_directory, "
                   f"pc_person_id, created, modified) VALUES ('{alias} Zanzibar', 'Zanzibar', '{alias}', '{alias}@example.com', '{{}}', '', '', '', "
                   f"'', '', '', '{{}}', '', 0, 0, '', 1, {access}, 1, {pc}, UTC_TIMESTAMP(), UTC_TIMESTAMP()); SELECT LAST_INSERT_ID();")[0][0])


def access(mid):
    rows = sql(f"SELECT access FROM {t('cwmconnect_details')} WHERE id = {mid}")
    return int(rows[0][0]) if rows else None


def link_access(mid):
    rows = sql(f"SELECT access FROM {t('finder_links')} WHERE url LIKE '%option=com_cwmconnect&view=member&id={mid}'")
    return int(rows[0][0]) if rows else None


def set_level(level):
    sql(f"UPDATE {t('extensions')} SET params = JSON_SET(IF(JSON_VALID(params), params, '{{}}'), '$.member_access', '{level}') "
        f"WHERE element = 'com_cwmconnect' AND type = 'component'")


def schema():
    return sql(f"SELECT s.version_id FROM {t('schemas')} s JOIN {t('extensions')} e ON e.extension_id = s.extension_id "
               f"WHERE e.element = 'com_cwmconnect' AND e.type = 'component'")[0][0]


def install():
    subprocess.run(['cp', ZIP, SITE_DIR + '/tmp/'], check=True)
    subprocess.run(['ddev', 'mutagen', 'sync'], cwd=SITE_DIR, capture_output=True)
    out = subprocess.run(['ddev', 'exec', 'php', 'cli/joomla.php', 'extension:install', '--path=tmp/' + os.path.basename(ZIP)],
                         cwd=SITE_DIR, capture_output=True, text=True)
    os.remove(SITE_DIR + '/tmp/' + os.path.basename(ZIP))
    subprocess.run(['ddev', 'mutagen', 'sync'], cwd=SITE_DIR, capture_output=True)
    return 'installed successfully' in out.stdout, (out.stdout + out.stderr).strip().splitlines()[-1][:160]


def selected(form, name):
    return next((v for n, v in form.fields if n == name), None)


ALIASES = "('ma-public', 'ma-other', 'ma-synced', 'ma-synced3', 'ma-new', 'ma-indexed')"
FINDER = "type = 'plugin' AND ((folder = 'finder' AND element = 'cwmconnect') OR (folder = 'content' AND element = 'finder'))"
params = sql(f"SELECT params FROM {t('extensions')} WHERE element = 'com_cwmconnect' AND type = 'component'")[0][0]
plugins = sql(f"SELECT extension_id, enabled FROM {t('extensions')} WHERE {FINDER}")
sql(f"DELETE FROM {t('cwmconnect_details')} WHERE alias IN {ALIASES} OR alias LIKE 'ma-new%'")
# A test site only: back to the schema before this change, so the update runs. The update
# re-runs every later file too, so the columns those add go first, as on a site that old.
for column in ('geo_source', 'own_hidden_fields', 'hidden_fields'):
    if sql(f"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() "
           f"AND TABLE_NAME = '{t('cwmconnect_details')}' AND COLUMN_NAME = '{column}'")[0][0] == '1':
        sql(f"ALTER TABLE {t('cwmconnect_details')} DROP COLUMN `{column}`")
sql(f"UPDATE {t('schemas')} s JOIN {t('extensions')} e ON e.extension_id = s.extension_id SET s.version_id = '2.0.0-20261113' "
    f"WHERE e.element = 'com_cwmconnect' AND e.type = 'component'")
try:
    print(f'== {SITE_ID}: the update moves hand-entered members still at Public (schema {schema()})')
    set_level(3)
    public, other, synced = row('ma-public', 1), row('ma-other', 6), row('ma-synced', 1, pc=990301)
    ok, detail = install()
    check('(setup) the package installs', ok, detail)
    check('a hand-entered member at Public moves to the member view level', access(public) == 3, str(access(public)))
    check('a hand-entered member at another level keeps it', access(other) == 6, str(access(other)))
    check('a synced member is left to the sync', access(synced) == 1, str(access(synced)))
    sql(f"UPDATE {t('cwmconnect_details')} SET access = 1 WHERE id = {public}")
    ok, detail = install()
    check('installing again moves nobody: the update ran once', ok and access(public) == 1, f'{access(public)} {schema()}')
    sql(f"UPDATE {t('cwmconnect_details')} SET access = 3 WHERE id = {public}")

    print('== a new member starts at the member view level')
    admin = admin_login()
    form = admin.form(SITE + '/administrator/index.php?option=com_cwmconnect&task=member.add', lambda f: f.attrs.get('name') == 'adminForm')
    check('the new-member form offers the member view level', selected(form, 'jform[access]') == '3', str(selected(form, 'jform[access]')))
    form.set('jform[name]', 'ma-new Zanzibar')
    form.set('jform[lname]', 'Zanzibar')
    form.set('jform[alias]', 'ma-new')
    form.set('task', 'member.save')
    _, status, body = admin.submit(form)
    new = sql(f"SELECT id FROM {t('cwmconnect_details')} WHERE alias = 'ma-new'")
    new = int(new[0][0]) if new else None
    check('... and a member saved from it gets it', new is not None and access(new) == 3, f'HTTP {status} {messages(body)} {new and access(new)}')

    print('== saving a new member view level moves the members at the old one')
    sql(f"UPDATE {t('extensions')} SET enabled = 1 WHERE {FINDER}")
    indexed = row('ma-indexed', 3)
    synced3 = row('ma-synced3', 3, pc=990302)
    f = admin.form(SITE + f'/administrator/index.php?option=com_cwmconnect&task=member.edit&id={indexed}', lambda f: f.attrs.get('name') == 'adminForm')
    f.set('task', 'member.save')
    admin.submit(f)
    check('(setup) a member at the old level is in Smart Search under it', link_access(indexed) == 3, str(link_access(indexed)))
    at_old = int(sql(f"SELECT COUNT(*) FROM {t('cwmconnect_details')} WHERE access = 3")[0][0])
    options = admin.form(SITE + '/administrator/index.php?option=com_config&view=component&component=com_cwmconnect',
                         lambda f: f.attrs.get('id') == 'component-form')
    check('(setup) the Options form shows the old level', selected(options, 'jform[member_access]') == '3', str(selected(options, 'jform[member_access]')))
    options.set('jform[member_access]', '2')
    options.set('task', 'component.apply')
    _, status, body = admin.submit(options)
    msgs = messages(body)
    stored = sql(f"SELECT JSON_UNQUOTE(JSON_EXTRACT(params, '$.member_access')) FROM {t('extensions')} WHERE element = 'com_cwmconnect' AND type = 'component'")[0][0]
    check('(setup) the Options save works', status == 200 and stored == '2', f'HTTP {status} stored={stored} {msgs}')
    check('the members at the old level move, hand-entered and synced', [access(m) for m in (public, new, indexed, synced3)] == [2, 2, 2, 2]
          and int(sql(f"SELECT COUNT(*) FROM {t('cwmconnect_details')} WHERE access = 3")[0][0]) == 0,
          f'{[access(m) for m in (public, new, indexed, synced3)]} ({at_old} were at the old level)')
    check('... members at other levels stay', access(other) == 6 and access(synced) == 1, f'{access(other)} {access(synced)}')
    check('... the admin is told how many', any(re.search(rf'\b{at_old} members moved', m) for m in msgs), str(msgs))
    check('... and Smart Search has the moved member under the new level', link_access(indexed) == 2, str(link_access(indexed)))

    options = admin.form(SITE + '/administrator/index.php?option=com_config&view=component&component=com_cwmconnect',
                         lambda f: f.attrs.get('id') == 'component-form')
    options.set('task', 'component.apply')
    _, status, body = admin.submit(options)
    check('saving Options without changing the level moves nobody', not any('moved' in m for m in messages(body))
          and access(other) == 6 and access(public) == 2, str(messages(body)))
finally:
    ids = [r[0] for r in sql(f"SELECT id FROM {t('cwmconnect_details')} WHERE alias IN {ALIASES} OR alias LIKE 'ma-new%'")]
    ids = [i for i in ids if link(int(i)) is not None]
    if ids:
        php(REMOVE, *ids)
    for ext_id, enabled in plugins:
        sql(f"UPDATE {t('extensions')} SET enabled = {enabled} WHERE extension_id = {ext_id}")
    sql(f"UPDATE {t('extensions')} SET params = CONVERT(UNHEX('{params.encode().hex()}') USING utf8mb4) "
        f"WHERE element = 'com_cwmconnect' AND type = 'component'")
    sql(f"DELETE FROM {t('cwmconnect_details')} WHERE alias IN {ALIASES} OR alias LIKE 'ma-new%'")

print(f'{sum(results)} passed, {len(results) - sum(results)} failed')
sys.exit(0 if all(results) else 1)
