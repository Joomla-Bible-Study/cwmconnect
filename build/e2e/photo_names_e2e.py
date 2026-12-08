#!/usr/bin/env python3
"""Live check that an update renames photo caches named by Planning Center id.

Earlier versions named each cached photo by its Planning Center id. nginx
ignores the .htaccess that closes the cache folder, so there a guest could
fetch any member's photo by counting. Run in two steps around an update:

  photo_names_e2e.py <site-id> --seed    on a site still running the old code: a member and a
                                         household whose photos are named by id, a file no row
                                         names, and a guest fetching the member's photo by id
  build/e2e/build_install.sh <site-id>   install the fixed package as an update
  photo_names_e2e.py <site-id> --check   the files carry keyed names, the rows follow, the old
                                         URLs are gone, and the admin's photo proxy still serves it
"""
import hashlib
import os
import subprocess
import sys
import urllib.error
import urllib.request

here = os.path.dirname(os.path.abspath(__file__))
SEED = '--seed' in sys.argv
SITE_ARG = sys.argv[1]
sys.argv = ['smart_search_e2e.py', SITE_ARG]
ns = {'__file__': os.path.join(here, 'smart_search_e2e.py'), '__name__': 'harness'}
exec(open(ns['__file__']).read().split('plugins = sql(')[0], ns)
# It writes members and files, so never on a box with real members.
if ns['props'].get(f'builder.{SITE_ARG}.role', '').strip() != 'test':
    sys.exit(f'{SITE_ARG} is not a test site (builder.{SITE_ARG}.role=test); refusing to run.')
globals().update({k: ns[k] for k in ('sql', 't', 'php', 'admin_login', 'SITE_ID', 'SITE', 'SITE_DIR')})
PC_ID, HH_ID, ORPHAN = 990881, 990882, 990883
ALIAS, HH_ALIAS = 'pn-member', 'pn-household'
ROOT = 'media/com_cwmconnect/photos'
MEMBER_FILES = ('{s}.jpg', 'web/{s}-thumb.webp', 'web/{s}-thumb.jpg', 'web/{s}-medium.webp', 'web/{s}-medium.jpg', 'thumb/{s}.jpg')
HOUSEHOLD_FILES = ('households/{s}.jpg', 'households/web/{s}-thumb.jpg', 'households/thumb/{s}.jpg', 'thumb/hh-{s}.jpg', 'thumb/hhn-{s}.jpg')
results = []

STEMS = r"""
use CWM\Component\Cwmconnect\Administrator\Service\Pc\PhotoFileNames;

[$script, $person, $household] = $argv;
echo json_encode([
    'person'    => PhotoFileNames::forSite(PhotoFileNames::PERSON)->stem((int) $person),
    'household' => PhotoFileNames::forSite(PhotoFileNames::HOUSEHOLD)->stem((int) $household),
]);
"""


def check(label, ok, detail=''):
    results.append(ok)
    print(('  PASS ' if ok else '  FAIL ') + label + (f'  [{detail}]' if detail else ''), flush=True)


def ctr(*cmd):
    """Run a command in the web container, where the site's PHP sees a file at once."""
    out = subprocess.run(['ddev', 'exec', '--raw', *cmd], cwd=SITE_DIR, capture_output=True, text=True)
    return out.stdout.strip()


def guest(path):
    """What a guest's direct request for a file gets, through the site's web server."""
    return ctr('curl', '-s', '-o', '/dev/null', '-w', '%{http_code}', f'http://127.0.0.1/{path}')


def existing(paths):
    return ctr('bash', '-c', f'cd {ROOT} && ls -d {" ".join(paths)} 2>/dev/null; true').split()


def rows():
    member = sql(f"SELECT id, image FROM {t('cwmconnect_details')} WHERE alias = '{ALIAS}'")
    household = sql(f"SELECT id, image FROM {t('cwmconnect_familyunit')} WHERE alias = '{HH_ALIAS}'")
    return (member[0] if member else None), (household[0] if household else None)


def cleanup(stems=None):
    sql(f"DELETE FROM {t('cwmconnect_details')} WHERE alias = '{ALIAS}'; DELETE FROM {t('cwmconnect_familyunit')} WHERE alias = '{HH_ALIAS}'")
    names = [f.format(s=PC_ID) for f in MEMBER_FILES] + [f.format(s=HH_ID) for f in HOUSEHOLD_FILES] + [f'{ORPHAN}.jpg']
    if stems:
        names += [f.format(s=stems['person']) for f in MEMBER_FILES] + [f.format(s=stems['household']) for f in HOUSEHOLD_FILES]
    ctr('bash', '-c', f'cd {ROOT} && rm -f {" ".join(names)}')


if SEED:
    print(f'== {SITE_ID}: photos cached under Planning Center ids, as the old code named them')
    cleanup()
    ctr('mkdir', '-p', f'{ROOT}/web', f'{ROOT}/thumb', f'{ROOT}/households/web', f'{ROOT}/households/thumb')
    ctr('php', '-r', '$i = imagecreatetruecolor(60, 80); imagefill($i, 0, 0, imagecolorallocate($i, 40, 90, 160)); '
                     f'imagejpeg($i, "{ROOT}/{PC_ID}.jpg", 88);')
    files = [f.format(s=PC_ID) for f in MEMBER_FILES[1:]] + [f.format(s=HH_ID) for f in HOUSEHOLD_FILES] + [f'{ORPHAN}.jpg']
    ctr('bash', '-c', f'cd {ROOT} && for f in {" ".join(files)}; do cp {PC_ID}.jpg "$f"; done')
    hid = int(sql(f"INSERT INTO {t('cwmconnect_familyunit')} (name, alias, description, image, pc_household_id, published, metakey, metadesc, "
                  f"metadata, params, checked_out_time, modified, created, publish_up, publish_down) VALUES ('Names household', '{HH_ALIAS}', '', "
                  f"'{HH_ID}.jpg', {HH_ID}, 1, '', '', '', '{{}}', UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP(), "
                  f"'2099-01-01 00:00:00'); SELECT LAST_INSERT_ID();")[0][0])
    sql(f"INSERT INTO {t('cwmconnect_details')} (name, lname, alias, email_to, image, image_hash, pc_person_id, funitid, params, sortname1, "
        f"sortname2, sortname3, created_by_alias, metakey, metadesc, metadata, xreference, lat, lng, attribs, published, access, "
        f"display_in_directory, created, modified) VALUES ('Names Zanzibar', 'Zanzibar', '{ALIAS}', '{ALIAS}@example.com', '{PC_ID}.jpg', "
        f"'abc', {PC_ID}, {hid}, '{{}}', '', '', '', '', '', '', '{{}}', '', 0, 0, '', 1, 2, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())")
    member, household = rows()
    check('(setup) a member and a household point at their id-named photos',
          member is not None and member[1] == f'{PC_ID}.jpg' and household is not None and household[1] == f'{HH_ID}.jpg', f'{member} {household}')
    check('(setup) all twelve id-named files are on disk', len(existing(files + [f'{PC_ID}.jpg'])) == 12, str(existing(files + [f'{PC_ID}.jpg'])))
    served = guest(f'{ROOT}/{PC_ID}.jpg')
    print(f'  a guest asking for {ROOT}/{PC_ID}.jpg gets {served}: what the update has to fix on this server')
else:
    print(f'== {SITE_ID}: after the update')
    stems, _ = php(STEMS, PC_ID, HH_ID)
    member, household = rows()
    try:
        check('the member now points at its keyed name', member is not None and member[1] == stems['person'] + '.jpg', str(member))
        check('the household too', household is not None and household[1] == stems['household'] + '.jpg', str(household))
        keyed = [f.format(s=stems['person']) for f in MEMBER_FILES] + [f.format(s=stems['household']) for f in HOUSEHOLD_FILES]
        check('every file was renamed, thumbnails and web copies included', sorted(existing(keyed)) == sorted(keyed),
              str(sorted(set(keyed) - set(existing(keyed)))))
        by_id = [f.format(s=PC_ID) for f in MEMBER_FILES] + [f.format(s=HH_ID) for f in HOUSEHOLD_FILES] + [f'{ORPHAN}.jpg']
        check('no file is named by a Planning Center id any more, the stray one included', existing(by_id) == [], str(existing(by_id)))
        check(f'a guest asking for {ROOT}/{PC_ID}.jpg gets 404', guest(f'{ROOT}/{PC_ID}.jpg') == '404', guest(f'{ROOT}/{PC_ID}.jpg'))
        admin = admin_login()
        try:
            r = admin.op.open(urllib.request.Request(f'{SITE}/administrator/index.php?option=com_cwmconnect&task=photo.serve&id={member[0]}'),
                              timeout=60)
            status, body = r.status, r.read()
        except urllib.error.HTTPError as e:
            status, body = e.code, e.read()
        # The photo itself, not the placeholder the proxy falls back to.
        want = ctr('md5sum', f"{ROOT}/{stems['person']}.jpg").split()[:1]
        check("the admin's photo proxy still serves the member's photo", status == 200 and [hashlib.md5(body).hexdigest()] == want,
              f'{status}, {len(body)} bytes')
    finally:
        cleanup(stems)

print(f'{sum(results)} passed, {len(results) - sum(results)} failed')
sys.exit(0 if all(results) else 1)
