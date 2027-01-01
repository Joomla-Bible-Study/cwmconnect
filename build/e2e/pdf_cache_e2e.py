#!/usr/bin/env python3
"""Live check of the prepared copies of the members' directory PDF.

Reads the made-up directory seed_directory.py leaves on the test site (and runs
it first when the site has none). A member's "Preparing" page builds the
members copy once and keeps it: the next request is served from it, a guest
never reaches either, and a request without the form token is refused. The
members copy leaves children out, as the general membership sees them; the
staff copy has them. A changed row makes the copy stale: the next request
builds a new one and deletes the old file. The administrator's "Build now"
makes both copies, and a member is then served the one it made. A save in the
admin deletes every copy. The files sit in the site's tmp folder under random
names, never in media/.
Usage: pdf_cache_e2e.py <site-id>
"""
import json
import os
import re
import subprocess
import sys
import tempfile
import urllib.parse
import urllib.request

here = os.path.dirname(os.path.abspath(__file__))
SITE_ARG = sys.argv[1]
sys.argv = ['smart_search_e2e.py', SITE_ARG]
ns = {'__file__': os.path.join(here, 'smart_search_e2e.py'), '__name__': 'harness'}
exec(open(ns['__file__']).read().split('plugins = sql(')[0], ns)
if ns['props'].get(f'builder.{SITE_ARG}.role', '').strip() != 'test':
    sys.exit(f'{SITE_ARG} is not a test site (builder.{SITE_ARG}.role=test); refusing to run.')
globals().update({k: ns[k] for k in ('sql', 't', 'save', 'admin_login', 'site_login', 'admin_save_user', 'user_id', 'form_token',
                                     'messages', 'Client', 'PW', 'SITE_ID', 'SITE', 'SITE_DIR', 'ADMIN_USER', 'ADMIN_PASS')})

USER = 'pcache-mem'
COMPONENT = "element = 'com_cwmconnect' AND type = 'component'"
PREPARE = SITE + '/index.php?option=com_cwmconnect&view=members&layout=prepare'
BUILD = SITE + '/index.php?option=com_cwmconnect&task=members.preparepdf'
PDF = SITE + '/index.php?option=com_cwmconnect&view=members&format=pdf'
FOLDER = 'tmp/cwmconnect-pdf'
results = []


def check(label, ok, detail=''):
    results.append(ok)
    print(('  PASS ' if ok else '  FAIL ') + label + (f'  [{detail}]' if detail else ''), flush=True)


def ctr(*cmd):
    return subprocess.run(['ddev', 'exec', '--raw', *cmd], cwd=SITE_DIR, capture_output=True, text=True).stdout.strip()


def files():
    """The copies' files in the site's tmp folder."""
    return sorted(f for f in ctr('bash', '-c', f'ls {FOLDER} 2>/dev/null').split() if f.endswith('.pdf'))


def copies():
    return {r[0]: (r[1], r[2]) for r in sql(f"SELECT kind, file, built_at FROM {t('cwmconnect_pdf_copies')} WHERE file <> ''")}


def prepare(client, token=True):
    """Ask the Preparing page's build request; its JSON reply."""
    _, status, body = client.get(PREPARE)
    found = re.search(r'data-token="([0-9a-f]{32})"', body)
    pairs = [(found.group(1), '1')] if token and found else []
    _, status, reply = client.post(BUILD, pairs)
    try:
        return status, json.loads(reply)
    except ValueError:
        return status, {'raw': reply[:200]}


def pdf_text(client):
    """The PDF a client downloads: its headers and its words."""
    jar = next(h.cookiejar for h in client.op.handlers if isinstance(h, urllib.request.HTTPCookieProcessor))
    with urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar)).open(PDF, timeout=300) as r:
        headers, body = r.headers, r.read()
    with tempfile.NamedTemporaryFile(suffix='.pdf', delete=False) as fh:
        fh.write(body)
        path = fh.name
    try:
        text = subprocess.run(['pdftotext', path, '-'], capture_output=True, text=True).stdout
    finally:
        os.remove(path)
    return headers, body[:4], ' '.join(text.split())


def cleanup():
    sql(f"DELETE m FROM {t('user_usergroup_map')} m JOIN {t('users')} u ON u.id = m.user_id WHERE u.username = '{USER}'; "
        f"DELETE FROM {t('users')} WHERE username = '{USER}'")


SEED = f"SELECT COUNT(*) FROM {t('cwmconnect_details')} WHERE alias LIKE 'seed-dir-%'"
if int(sql(SEED)[0][0]) < 40:
    subprocess.run([sys.executable, os.path.join(here, 'seed_directory.py'), SITE_ID], check=True)

params = json.loads(sql(f"SELECT params FROM {t('extensions')} WHERE {COMPONENT}")[0][0] or '{}')
group = int(params.get('member_group') or 2)
child = sql(f"SELECT fname, lname FROM {t('cwmconnect_details')} WHERE alias LIKE 'seed-dir-%' AND is_child = 1 LIMIT 1")[0]
adult = sql(f"SELECT id, telephone FROM {t('cwmconnect_details')} WHERE alias LIKE 'seed-dir-%' AND is_child = 0 AND telephone <> '' LIMIT 1")[0]
cleanup()
try:
    print(f'== {SITE_ID}: the prepared copies of the members PDF')
    sql(f"DELETE FROM {t('cwmconnect_pdf_copies')}")
    ctr('bash', '-c', f'rm -f {FOLDER}/*.pdf')
    admin = admin_login()
    admin_save_user(admin, 0, name='Prep Cache', username=USER, email=f'{USER}@example.com', password=PW, password2=PW)
    sql(f"INSERT IGNORE INTO {t('user_usergroup_map')} (user_id, group_id) VALUES ({user_id(USER)}, {group})")
    member = site_login(USER, PW)

    _, status, body = Client().get(PREPARE)
    check('a guest never sees the Preparing page', 'cwm-prepare' not in body, f'HTTP {status}')
    status, reply = prepare(Client(), token=False)
    check('... nor starts a build', not reply.get('data'), f'HTTP {status} {str(reply)[:120]}')

    _, status, body = member.get(PREPARE)
    check("a member's Preparing page says what it is doing", status == 200 and 'cwm-prepare' in body and 'data-build=' in body, f'HTTP {status}')
    status, reply = prepare(member, token=False)
    check('a build request without the form token is refused', status == 403 and reply.get('success') is False, f'HTTP {status} {str(reply)[:120]}')

    status, reply = prepare(member)
    first = copies()
    check('the first request builds the members copy', reply.get('success') and reply['data'] == {'ready': True, 'built': True}
          and set(first) == {'members'}, f'{str(reply)[:120]} {first}')
    check('... into one file in the tmp folder, under a random name', len(files()) == 1 and re.fullmatch(r'[0-9a-f]{32}\.pdf', files()[0])
          and files()[0] == first['members'][0], str(files()))
    check('... and nothing under media/', ctr('bash', '-c', 'find media/com_cwmconnect -name "*.pdf" | wc -l') == '0')
    guards = ctr('bash', '-c', f'ls -a {FOLDER}')
    check('... whose folder keeps web servers out', all(g in guards for g in ('.htaccess', 'web.config', 'index.html')), guards)

    status, reply = prepare(member)
    check('the next request is served from it', reply.get('data') == {'ready': True, 'built': False} and copies() == first, str(reply)[:120])
    headers, magic, text = pdf_text(member)
    check('the download is that PDF, never kept by the browser', magic == b'%PDF' and 'no-store' in headers.get('Cache-Control', '')
          and copies() == first, headers.get('Cache-Control', ''))
    # The seed's children's names are never an adult's.
    check('the members copy leaves children out', re.search(r'\b' + re.escape(child[0]) + r'\b', text) is None, child[0])
    check('... and is for members, not staff', 'STAFF COPY' not in text)

    print('== a change makes the copy stale')
    new = '(615) 555-0177'
    sql(f"UPDATE {t('cwmconnect_details')} SET telephone = '{new}' WHERE id = {adult[0]}")
    status, reply = prepare(member)
    second = copies()
    check('the next request builds a new copy', reply.get('data') == {'ready': True, 'built': True} and second['members'][0] != first['members'][0], str(reply)[:120])
    check('... and the old file is gone', files() == [second['members'][0]], str(files()))
    _, _, text = pdf_text(member)
    check('... with the change in it', new in text)

    print("== the administrator's copies")
    _, _, body = admin.get(SITE + '/administrator/index.php?option=com_cwmconnect&view=reports')
    check('the reports page offers both copies to build', 'id="copyMembers"' in body and 'id="copyStaff"' in body)
    _, status, body = admin.post(SITE + '/administrator/index.php?option=com_cwmconnect&view=reports',
                                 [('task', 'reports.buildcopies'), ('copies[]', 'members'), ('copies[]', 'staff'), (form_token(body), '1')])
    built = copies()
    check('"Build now" makes the staff copy, and leaves the current members copy as it is', set(built) == {'members', 'staff'}
          and built['members'] == second['members'], f'{messages(body)} {built}')
    status, reply = prepare(member)
    check('a member is served the copy it made', reply.get('data') == {'ready': True, 'built': False}, str(reply)[:120])
    _, _, body = admin.get(SITE + '/administrator/index.php?option=com_cwmconnect&view=reports')
    check('the reports page lists the copies it holds', body.count('COM_CWMCONNECT_REPORTS_COPIES') == 0 and 'Staff copy' in body and 'Members copy' in body)
    _, _, staff = pdf_text(site_login(ADMIN_USER, ADMIN_PASS))
    check('church leadership downloads the staff copy it made, with the children', 'STAFF COPY' in staff
          and re.search(r'\b' + re.escape(child[0]) + r'\b', staff) is not None and copies() == built, child[0])

    print('== saving a member deletes every copy')
    ok, detail = save(admin, int(adult[0]))
    check('an admin save goes through', ok, detail)
    check('... and no copy is left, in the table or the folder', copies() == {} and files() == [], f'{copies()} {files()}')
finally:
    sql(f"UPDATE {t('cwmconnect_details')} SET telephone = '{adult[1]}' WHERE id = {adult[0]}")
    cleanup()

print(f'\n{sum(results)}/{len(results)} checks passed')
sys.exit(0 if all(results) else 1)
