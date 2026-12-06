#!/usr/bin/env python3
"""Live check that a directory PDF that fails part-way leaves nothing of itself
in the reply. Disable GD's imagecreatetruecolor() on the site first (a .ddev/php
ini, then ddev restart): the template then fails at the first thumbnail it
builds, and the admin's Build PDF button must still get a reply it can read.
Usage: pdf_buffer_e2e.py <site-id> [--before]
  --before  the unfixed presenter is installed
"""
import hashlib
import json
import os
import subprocess
import sys
import urllib.error
import urllib.parse
import urllib.request

here = os.path.dirname(os.path.abspath(__file__))
BEFORE = '--before' in sys.argv
SITE_ARG = sys.argv[1]
sys.argv = ['smart_search_e2e.py', SITE_ARG]
ns = {'__file__': os.path.join(here, 'smart_search_e2e.py'), '__name__': 'harness'}
exec(open(ns['__file__']).read().split('plugins = sql(')[0], ns)
# It writes a member and a photo, so never on a box with real members.
if ns['props'].get(f'builder.{SITE_ARG}.role', '').strip() != 'test':
    sys.exit(f'{SITE_ARG} is not a test site (builder.{SITE_ARG}.role=test); refusing to run.')
globals().update({k: ns[k] for k in ('sql', 't', 'php', 'link', 'admin_login', 'site_login', 'form_token',
                                     'REMOVE', 'SITE_ID', 'SITE', 'SITE_DIR', 'ADMIN_USER', 'ADMIN_PASS')})
ALIAS = 'pb-photo'
PHOTO = 'images/cwm-pb/pb-photo.jpg'
THUMB = hashlib.sha1(PHOTO.encode()).hexdigest() + '.jpg'
GD = 'imagecreatetruecolor'
LEAK = 'font-family: DejaVu Sans'  # the template's first style rule
COMPONENT = "element = 'com_cwmconnect' AND type = 'component'"
REPORTS = SITE + '/administrator/index.php?option=com_cwmconnect&view=reports'
results = []


def check(label, ok, detail=''):
    results.append(ok)
    print(('  PASS ' if ok else '  FAIL ') + label + (f'  [{detail}]' if detail else ''), flush=True)


def note(label, detail):
    print(f'  ---- {label}  [{detail}]', flush=True)


def ctr(*cmd):
    out = subprocess.run(['ddev', 'exec', '--raw', *cmd], cwd=SITE_DIR, capture_output=True, text=True)
    return out.stdout.strip()


def raw(c, url, pairs=None):
    data = urllib.parse.urlencode(pairs).encode() if pairs else None
    try:
        r = c.op.open(urllib.request.Request(url, data=data), timeout=180)
        return r.status, r.read().decode('utf-8', 'replace')
    except urllib.error.HTTPError as e:
        return e.code, e.read().decode('utf-8', 'replace')


def gd_in_fpm():
    ctr('bash', '-c', f'echo \'<?php echo function_exists("{GD}") ? "yes" : "no";\' > cwm-gd-probe.php')
    try:
        with urllib.request.urlopen(SITE + '/cwm-gd-probe.php', timeout=30) as r:
            return r.read().decode().strip()
    finally:
        ctr('rm', '-f', 'cwm-gd-probe.php')


def layout(value):
    params = "IF(JSON_VALID(params), params, '{}')"
    change = f"JSON_SET({params}, '$.pdf_layout', '{value}')" if value else f"JSON_REMOVE({params}, '$.pdf_layout')"
    sql(f"UPDATE {t('extensions')} SET params = {change} WHERE {COMPONENT}")


def leaked(text):
    """Whether the template's HTML comes before the page or reply proper."""
    head = text.split('<!DOCTYPE', 1)[0] if '<!DOCTYPE' in text else text.split('{"success"', 1)[0]
    return LEAK in head


def cleanup():
    ids = [r[0] for r in sql(f"SELECT id FROM {t('cwmconnect_details')} WHERE alias = '{ALIAS}'")]
    ids = [i for i in ids if link(int(i)) is not None]
    if ids:
        php(REMOVE, *ids)
    sql(f"DELETE FROM {t('cwmconnect_details')} WHERE alias = '{ALIAS}'")
    ctr('bash', '-c', f'rm -rf images/cwm-pb media/com_cwmconnect/photos/thumb/{THUMB}')


original_layout = sql(f"SELECT JSON_UNQUOTE(JSON_EXTRACT(params, '$.pdf_layout')) FROM {t('extensions')} WHERE {COMPONENT}")[0][0]
original_layout = None if original_layout == 'NULL' else original_layout
cleanup()
try:
    print(f"== {SITE_ID}: {'the unfixed presenter' if BEFORE else 'the fix'}, {GD}() disabled")
    web, cli = gd_in_fpm(), ctr('php', '-r', f'echo function_exists("{GD}") ? "yes" : "no";')
    check(f'(setup) {GD}() is gone for the web and the CLI', web == 'no' and cli == 'no', f'web {web}, cli {cli}')
    ctr('mkdir', '-p', 'images/cwm-pb')
    # imagecreate() still works: the photo is a palette image.
    ctr('php', '-r', f'$i = imagecreate(600, 800); imagecolorallocate($i, 40, 90, 160); imagejpeg($i, "{PHOTO}", 88);')
    sql(f"INSERT INTO {t('cwmconnect_details')} (name, lname, alias, email_to, image, params, sortname1, sortname2, sortname3, "
        f"created_by_alias, metakey, metadesc, metadata, xreference, lat, lng, attribs, published, access, display_in_directory, "
        f"created, modified) VALUES ('Photo Aardvark', 'Aardvark', '{ALIAS}', '{ALIAS}@example.com', '{PHOTO}', '{{}}', '', '', '', "
        f"'', '', '', '{{}}', '', 0, 0, '', 1, 2, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())")
    layout('photo_detail')
    admin = admin_login()
    site = site_login(ADMIN_USER, ADMIN_PASS)

    print("== the admin's Build PDF button")
    _, _, body = admin.get(REPORTS)
    status, text = raw(admin, SITE + '/administrator/index.php?option=com_cwmconnect&task=reports.generatepdf',
                       [('report', 'directory'), (form_token(body), '1')])
    try:
        reply = json.loads(text)
    except ValueError:
        reply = None
    if BEFORE:
        check("its reply has the half-rendered template ahead of the error, so the page can't read it",
              reply is None and leaked(text) and GD in text, f'HTTP {status}, starts {text[:60]!r}')
    else:
        check('its reply is clean JSON', reply is not None, f'HTTP {status}, starts {text[:60]!r}')
        check(f'... that names the error, for the page to show', reply is not None and reply.get('success') is False
              and GD in (reply.get('message') or ''), str((reply or {}).get('message'))[:160])

    print("== the admin's export link, without JavaScript")
    _, _, body = admin.get(REPORTS)
    status, text = raw(admin, SITE + f'/administrator/index.php?option=com_cwmconnect&task=reports.export&cdtype=pdf&report=directory&{form_token(body)}=1')
    if BEFORE:
        note('what it returns', f'HTTP {status}, template ahead of the page: {leaked(text)}, names the error: {GD in text}')
    else:
        check('it shows the error page, and nothing of the template ahead of it', status >= 500 and not leaked(text) and GD in text,
              f'HTTP {status}, starts {text.lstrip()[:40]!r}')

    print("== the site's members PDF")
    status, text = raw(site, SITE + '/index.php?option=com_cwmconnect&view=members&format=pdf')
    if BEFORE:
        note('what it returns', f'HTTP {status}, template ahead of the page: {leaked(text)}, names the error: {GD in text}')
    else:
        check('it shows the error page, and nothing of the template ahead of it', status >= 500 and not leaked(text) and GD in text,
              f'HTTP {status}, starts {text.lstrip()[:40]!r}')
finally:
    layout(original_layout)
    cleanup()

print(f'{sum(results)} passed, {len(results) - sum(results)} failed')
sys.exit(0 if all(results) else 1)
