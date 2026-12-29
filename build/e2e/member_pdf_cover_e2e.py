#!/usr/bin/env python3
"""Live check of the member directory PDF's cover image and welcome text.
The cover image option, as the media field stores it (a path with a #joomlaImage
suffix), must show on the cover; a path that climbs out of images/ must not. An
<img> with a web address in the welcome text must never make the server fetch it,
and a failure must not show a member what the library said.
Usage: member_pdf_cover_e2e.py <site-id>
"""
import re
import time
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
ALIAS = 'pc-cover'
DIR = 'images/cwm-pc'
COVER = DIR + '/cover.jpg'
PROBE = 'cwm-pdf-hit'  # a script at the web root that records being asked for
HH_DIR = 'media/com_cwmconnect/photos/households'
HH_IMAGE = 'pc-cover-hh.jpg'
COMPONENT = "element = 'com_cwmconnect' AND type = 'component'"
PDF = SITE + '/index.php?option=com_cwmconnect&view=members&format=pdf'
results = []


def check(label, ok, detail=''):
    results.append(ok)
    print(('  PASS ' if ok else '  FAIL ') + label + (f'  [{detail}]' if detail else ''), flush=True)


def ctr(*cmd):
    out = subprocess.run(['ddev', 'exec', '--raw', *cmd], cwd=SITE_DIR, capture_output=True, text=True)
    return out.stdout.strip()


def fetch(c, url):
    try:
        r = c.op.open(urllib.request.Request(url), timeout=240)
        return r.status, r.read()
    except urllib.error.HTTPError as e:
        return e.code, e.read()


def images(pdf):
    return len(re.findall(rb'/Subtype\s*/Image', pdf))


def dims(pdf):
    """The pixel size of every image in the PDF: a placeholder and a photo differ."""
    return sorted(re.findall(rb'/Width\s+(\d+)\s*/Height\s+(\d+)', pdf))


def set_params(**values):
    expr = "IF(JSON_VALID(params), params, '{}')"
    for key, value in values.items():
        expr = f"JSON_SET({expr}, '$.{key}', {json.dumps(value) if not isinstance(value, str) else repr(value)})"
    sql(f"UPDATE {t('extensions')} SET params = {expr} WHERE {COMPONENT}")


def cleanup():
    ids = [r[0] for r in sql(f"SELECT id FROM {t('cwmconnect_details')} WHERE alias = '{ALIAS}'")]
    ids = [i for i in ids if link(int(i)) is not None]
    if ids:
        php(REMOVE, *ids)
    sql(f"DELETE FROM {t('cwmconnect_details')} WHERE alias = '{ALIAS}'")
    ctr('bash', '-c', f'find media/com_cwmconnect/photos/thumb -name "hhn-*" -newer {DIR}/marker -delete 2>/dev/null; '
        f'rm -rf {DIR} {PROBE}.php {PROBE}.log {HH_DIR}/{HH_IMAGE}')


original = sql(f"SELECT params FROM {t('extensions')} WHERE {COMPONENT}")[0][0]
cleanup()
try:
    print(f'== {SITE_ID}')
    ctr('mkdir', '-p', DIR, HH_DIR)
    ctr('touch', DIR + '/marker')
    ctr('php', '-r', f'$i = imagecreate(620, 400); imagecolorallocate($i, 200, 30, 30); imagejpeg($i, "{COVER}", 90);')
    ctr('bash', '-c', f"echo '<?php file_put_contents(__DIR__ . \"/{PROBE}.log\", date(\"c\") . \"\\n\", FILE_APPEND);' > {PROBE}.php")
    sql(f"INSERT INTO {t('cwmconnect_details')} (name, lname, alias, email_to, image, params, sortname1, sortname2, sortname3, "
        f"created_by_alias, metakey, metadesc, metadata, xreference, lat, lng, attribs, published, access, display_in_directory, "
        f"created, modified) VALUES ('Cover Aardvark', 'Aardvark', '{ALIAS}', '{ALIAS}@example.com', '', '{{}}', '', '', '', "
        f"'', '', '', '{{}}', '', 0, 0, '', 1, 2, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())")
    site = site_login(ADMIN_USER, ADMIN_PASS)

    print('== cover image')
    set_params(pdf_cover=1, pdf_cover_image='', pdf_welcome=0)
    status, none = fetch(site, PDF)
    check('the PDF builds with no cover image', status == 200 and none[:4] == b'%PDF', f'HTTP {status}, {images(none)} image(s)')

    stored = COVER + '#joomlaImage://local-images/cwm-pc/cover.jpg?width=620&height=400'
    for label, value in (('as the media field stores it', stored), ('as a plain path', COVER)):
        set_params(pdf_cover_image=value)
        status, pdf = fetch(site, PDF)
        check(f'the cover image shows, {label}', status == 200 and images(pdf) > images(none), f'HTTP {status}, {images(pdf)} vs {images(none)} image(s)')

    for label, value in (
        ('a path that climbs out of images/', '../../etc/hosts.jpg'),
        ('a path that climbs back out', DIR + '/../../etc/hosts.jpg'),
        ('a file that is not an image', 'configuration.php'),
        ('a web address', 'http://127.0.0.1/x.jpg'),
        ('a file outside images/', 'media/com_cwmconnect/photos/web.config'),
    ):
        set_params(pdf_cover_image=value)
        status, pdf = fetch(site, PDF)
        check(f'the PDF builds without the cover for {label}', status == 200 and pdf[:4] == b'%PDF' and images(pdf) == images(none),
              f'HTTP {status}, {images(pdf)} vs {images(none)} image(s)')

    print('== welcome text')
    url = f'{SITE}/{PROBE}.php'
    forms = (
        f'<img src="{url}?img=1" width="20" height="20">',
        f'<img src="//127.0.0.1/{PROBE}.php?img=2" width="20" height="20">',
        f'<img src="/{PROBE}.php?img=3" width="20" height="20">',
        f'<img src="{PROBE}.php?img=4" width="20" height="20">',
        f'<img src="../{PROBE}.php?img=5" width="20" height="20">',
        f'<p style="background:url({url}?css=1)">a</p>',
        f'<p style="background:url(//127.0.0.1/{PROBE}.php?css=2)">b</p>',
        f'<p style="background:u/**/rl(//127.0.0.1/{PROBE}.php?css=5)">c</p>',
        f'<p style="background:&#117;rl(//127.0.0.1/{PROBE}.php?css=6)">d</p>',
        f'<style>p{{background:u/**/rl(//127.0.0.1/{PROBE}.php?css=7)}}</style>',
        f'<style>@import url({url}?css=3); p{{background:url(//127.0.0.1/{PROBE}.php?css=4)}}</style>',
        f'<base href="{SITE}/"><img src="{PROBE}.php?img=6" width="20" height="20">',
        f'<table background="{url}?bg=1"><tr><td>c</td></tr></table>',
    )
    set_params(pdf_cover_image='', pdf_welcome=1, pdf_welcome_text='<p>Welcome</p>' + ''.join(forms))
    status, pdf = fetch(site, PDF)
    time.sleep(2)
    hits = ctr('bash', '-c', f'cat {PROBE}.log 2>/dev/null | wc -l')
    check('the PDF builds', status == 200 and pdf[:4] == b'%PDF', f'HTTP {status}')
    check('the server never fetched an address named in the welcome text, in any form', hits == '0', f'{hits} request(s)')

    set_params(pdf_welcome_text='<p>Welcome</p>')
    _, plain = fetch(site, PDF)
    set_params(pdf_welcome_text=f'<p>Welcome</p><img src="{COVER}" width="40"><img src="{COVER}#joomlaImage://local-images/cwm-pc/cover.jpg?width=620" width="40">')
    status, withimg = fetch(site, PDF)
    check('an image from images/ in the welcome text still shows', status == 200 and images(withimg) > images(plain),
          f'HTTP {status}, {images(withimg)} vs {images(plain)} image(s)')

    print('== households')
    set_params(pdf_welcome=0, pdf_layout='family')

    ctr('php', '-r', f'$i = imagecreate(600, 400); imagecolorallocate($i, 30, 120, 60); imagejpeg($i, "{HH_DIR}/{HH_IMAGE}", 90);')

    def household(published):
        return int(sql(f"INSERT INTO {t('cwmconnect_familyunit')} (name, alias, description, image, published, metakey, metadesc, metadata, params, "
                       f"checked_out_time, modified, created, publish_up, publish_down, access) VALUES ('PC Cover Household', 'pc-cover-hh', '', '{HH_IMAGE}', "
                       f"{published}, '', '', '', '{{}}', UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP(), '2099-01-01 00:00:00', 2); "
                       f"SELECT LAST_INSERT_ID();")[0][0])

    def count(funit):
        sql(f"UPDATE {t('cwmconnect_details')} SET funitid = {funit} WHERE alias = '{ALIAS}'")
        status, pdf = fetch(site, PDF)
        return status, dims(pdf)

    _, unlinked = count(0)
    fid = household(1)
    status, shown = count(fid)
    check("a published household's photo shows", status == 200 and shown != unlinked, f'HTTP {status}, {shown} vs {unlinked}')
    sql(f"UPDATE {t('cwmconnect_familyunit')} SET published = 0 WHERE id = {fid}")
    status, hidden = count(fid)
    check("an unpublished household's photo never reaches the PDF, its member counts as in none",
          status == 200 and hidden == unlinked, f'HTTP {status}, {hidden} vs {unlinked}')
finally:
    sql(f"DELETE FROM {t('cwmconnect_familyunit')} WHERE alias = 'pc-cover-hh'")
    sql(f"UPDATE {t('extensions')} SET params = {original!r} WHERE {COMPONENT}")
    cleanup()

print(f'{sum(results)} passed, {len(results) - sum(results)} failed')
sys.exit(0 if all(results) else 1)
