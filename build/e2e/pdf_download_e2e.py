#!/usr/bin/env python3
"""Live check that the admin's directory PDFs are never stored where anyone can
fetch them: both the Build PDF button and the export link send the PDF straight
back to the admin who asked, a guest gets nothing, nothing is written to the
public media folder or the tmp folder, and the update removes the old public
exports folder.
Usage: pdf_download_e2e.py <site-id> [--install]
  --install  plant an old public export, then install the freshly built package
"""
import glob
import os
import re
import subprocess
import sys
import urllib.error
import urllib.parse
import urllib.request

here = os.path.dirname(os.path.abspath(__file__))
INSTALL = '--install' in sys.argv
SITE_ARG = sys.argv[1]
sys.argv = ['smart_search_e2e.py', SITE_ARG]
ns = {'__file__': os.path.join(here, 'smart_search_e2e.py'), '__name__': 'harness'}
exec(open(ns['__file__']).read().split('plugins = sql(')[0], ns)
if ns['props'].get(f'builder.{SITE_ARG}.role', '').strip() != 'test':
    sys.exit(f'{SITE_ARG} is not a test site (builder.{SITE_ARG}.role=test); refusing to run.')
globals().update({k: ns[k] for k in ('admin_login', 'form_token', 'SITE_ID', 'SITE', 'SITE_DIR')})
# The package composer build made last (build_install.sh builds it).
ZIPS = glob.glob(os.path.join(here, '..', 'dist', 'pkg_cwmconnect-*.zip'))
if not ZIPS:
    sys.exit('No package in build/dist: run composer build first.')
ZIP = max(ZIPS, key=os.path.getmtime)
REPORTS = SITE + '/administrator/index.php?option=com_cwmconnect&view=reports'
GENERATE = SITE + '/administrator/index.php?option=com_cwmconnect&task=reports.generatepdf'
OLD = 'media/com_cwmconnect/exports'
results = []


def check(label, ok, detail=''):
    results.append(ok)
    print(('  PASS ' if ok else '  FAIL ') + label + (f'  [{detail}]' if detail else ''), flush=True)


def ctr(*cmd):
    out = subprocess.run(['ddev', 'exec', '--raw', *cmd], cwd=SITE_DIR, capture_output=True, text=True)
    return out.stdout.strip()


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


def fetch(client, url, pairs=None):
    """Status, headers and body bytes, with a client's cookies (or none, for a
    guest); redirects are not followed."""
    handlers = [NoRedirect()]
    if client is not None:
        jar = next(h.cookiejar for h in client.op.handlers if isinstance(h, urllib.request.HTTPCookieProcessor))
        handlers.append(urllib.request.HTTPCookieProcessor(jar))
    op = urllib.request.build_opener(*handlers)
    data = urllib.parse.urlencode(pairs).encode() if pairs else None
    try:
        r = op.open(urllib.request.Request(url, data=data), timeout=180)
        return r.status, r.headers, r.read()
    except urllib.error.HTTPError as e:
        return e.code, e.headers, e.read()


def files_written():
    """Every file under the public media folder and the tmp folder, apart from
    mpdf's own working folder."""
    return set(ctr('bash', '-c', f'find {OLD} tmp -type f -not -path "tmp/mpdf/*" 2>/dev/null').split())


if INSTALL:
    print(f'== {SITE_ID}: the update removes the old public exports folder')
    ctr('mkdir', '-p', OLD)
    ctr('bash', '-c', f'printf "%%PDF-1.4 old" > {OLD}/directory-2026-01-01-000000.pdf')
    check('(setup) an old public export is there', ctr('bash', '-c', f'ls {OLD}') != '')
    subprocess.run(['cp', ZIP, SITE_DIR + '/tmp/'], check=True)
    subprocess.run(['ddev', 'mutagen', 'sync'], cwd=SITE_DIR, capture_output=True)
    out = subprocess.run(['ddev', 'exec', 'php', 'cli/joomla.php', 'extension:install', '--path=tmp/' + os.path.basename(ZIP)],
                         cwd=SITE_DIR, capture_output=True, text=True)
    os.remove(SITE_DIR + '/tmp/' + os.path.basename(ZIP))
    subprocess.run(['ddev', 'mutagen', 'sync'], cwd=SITE_DIR, capture_output=True)
    check('(setup) the package installs', 'installed successfully' in out.stdout or 'updated' in out.stdout,
          (out.stdout + out.stderr).strip().splitlines()[-1][:120])
    check('the old exports folder is gone', ctr('bash', '-c', f'test -e {OLD} && echo there || echo gone') == 'gone')

before = files_written()
admin = admin_login()

print(f"== {SITE_ID}: the admin's Build PDF button")
_, _, page = admin.get(REPORTS)
st, headers, body = fetch(admin, GENERATE, [('report', 'directory'), ('include_hidden', '1'), (form_token(page), '1')])
disposition = headers.get('Content-Disposition', '')
check('the staff copy comes straight back as the PDF', st == 200 and headers.get('Content-Type', '').startswith('application/pdf')
      and body[:5] == b'%PDF-', f"HTTP {st} {headers.get('Content-Type')} {len(body)} bytes")
check('... under its file name, with the member count', re.search(r'filename="directory-[0-9-]+\.pdf"', disposition) is not None
      and int(headers.get('X-Cwmconnect-Members', '0')) > 0, f"{disposition}; members {headers.get('X-Cwmconnect-Members')}")
check('... and is not to be cached', 'no-store' in headers.get('Cache-Control', ''), headers.get('Cache-Control', ''))
st, headers, body = fetch(None, GENERATE, [('report', 'directory'), ('include_hidden', '1'), (form_token(page), '1')])
check('a guest posting the same form gets no PDF', body[:5] != b'%PDF-', f"HTTP {st} {headers.get('Content-Type')}")

print('== the export link, without JavaScript')
_, _, page = admin.get(REPORTS)
link = SITE + f'/administrator/index.php?option=com_cwmconnect&task=reports.export&cdtype=pdf&report=directory&{form_token(page)}=1'
st, headers, body = fetch(admin, link)
check('it opens the PDF itself', st == 200 and headers.get('Content-Type', '').startswith('application/pdf') and body[:5] == b'%PDF-'
      and headers.get('Content-Disposition', '').startswith('inline;'), f"HTTP {st} {headers.get('Content-Type')}")
st, headers, body = fetch(None, link)
check('a guest with the link gets no PDF', body[:5] != b'%PDF-', f"HTTP {st} {headers.get('Content-Type')}")

print('== nothing is left behind')
new = files_written() - before
check('no file was written to the public media folder or the tmp folder', new == set(), ' '.join(sorted(new)))
check('the public exports folder does not exist', ctr('bash', '-c', f'test -e {OLD} && echo there || echo gone') == 'gone')

print(f'{sum(results)} passed, {len(results) - sum(results)} failed')
sys.exit(0 if all(results) else 1)
