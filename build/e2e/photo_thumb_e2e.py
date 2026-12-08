#!/usr/bin/env python3
"""Live check that member photos work on a host without ext-exif: the sync's
photo step, the admin's Build PDF button, the KMZ export and the site's members
PDF. Turn exif off on the site first: a .ddev/php ini that disables the exif
functions, then ddev restart.
Usage: photo_thumb_e2e.py <site-id> [--before] [--exif-on]
  --before   the unfixed code is installed, so each path should fail on exif_imagetype()
  --exif-on  exif is loaded, as on most hosts; everything should still work
"""
import hashlib
import io
import json
import os
import subprocess
import sys
import urllib.error
import urllib.parse
import urllib.request
import zipfile

here = os.path.dirname(os.path.abspath(__file__))
BEFORE = '--before' in sys.argv
EXIF_ON = '--exif-on' in sys.argv
SITE_ARG = sys.argv[1]
sys.argv = ['smart_search_e2e.py', SITE_ARG]
ns = {'__file__': os.path.join(here, 'smart_search_e2e.py'), '__name__': 'harness'}
exec(open(ns['__file__']).read().split('plugins = sql(')[0], ns)
# It writes members, photos and a KML row, so never on a box with real members.
if ns['props'].get(f'builder.{SITE_ARG}.role', '').strip() != 'test':
    sys.exit(f'{SITE_ARG} is not a test site (builder.{SITE_ARG}.role=test); refusing to run.')
globals().update({k: ns[k] for k in ('sql', 't', 'php', 'link', 'admin_login', 'site_login', 'form_token',
                                     'REMOVE', 'SITE_ID', 'SITE', 'SITE_DIR', 'ADMIN_USER', 'ADMIN_PASS')})
PC_ID = 990777
ALIAS = 'pt-photo'
PHOTO = 'images/cwm-pt/pt-photo.jpg'
THUMB = hashlib.sha1(PHOTO.encode()).hexdigest() + '.jpg'
FAMILY_PHOTO = 'pt-family.jpg'
HOUSEHOLDS = 'media/com_cwmconnect/photos/households'
EXIF = 'exif_imagetype'
# The default family layout shows a household's photo, fitted whole (1200x800
# into 300x400 is 300x200); photo_detail shows each member's own, cropped.
LAYOUTS = (('family', 'a household photo', 'hhn-pt-family.jpg', '300x200'),
           ('photo_detail', "a member's own photo", THUMB, '300x400'))
COMPONENT = "element = 'com_cwmconnect' AND type = 'component'"
results = []

SYNC_PHOTO = r"""
use CWM\Component\Cwmconnect\Administrator\Service\Pairing\MemberGroupSync;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\Client;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\DatabaseMemberRepository;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\MediaPhotoCache;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\MemberRepositoryInterface;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\PersonMapper;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\PhotoFileNames;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\SyncEngine;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\UpsertOutcome;
use Joomla\CMS\Http\HttpFactory;

[$script, $pcId, $avatar] = $argv;
$page = [
    'data' => [[
        'type' => 'Person', 'id' => $pcId,
        'attributes' => ['first_name' => 'Pat', 'last_name' => 'Zanzibar', 'membership' => 'Member', 'status' => 'active', 'avatar' => $avatar],
        'relationships' => [],
    ]],
    'included' => [],
    'links' => [],
];
$client = new class ($page) extends Client {
    public function __construct(private array $page) {}
    public function getJson(string $path, array $query = []): array { return $this->page; }
    public function getJsonAbsolute(string $url): array { return ['data' => [], 'included' => [], 'links' => []]; }
};
// The real repository, but its sweep is held back: this run sees one person,
// and the test site keeps other synced rows.
$real = new DatabaseMemberRepository($db, MemberGroupSync::configured($db));
$repo = new class ($real) implements MemberRepositoryInterface {
    public function __construct(private MemberRepositoryInterface $inner) {}
    public function upsertByPcPersonId(array $attrs): UpsertOutcome { return $this->inner->upsertByPcPersonId($attrs); }
    public function deleteMissingPcPersonIds(array $seen): int { return 0; }
    public function findIdByPcPersonId(int $id): ?int { return $this->inner->findIdByPcPersonId($id); }
    public function updateImageByPcPersonId(int $id, string $path, string $hash): void { $this->inner->updateImageByPcPersonId($id, $path, $hash); }
    public function findImageHashByPcPersonId(int $id): ?string { return $this->inner->findImageHashByPcPersonId($id); }
};
// The photo cache exactly as SyncRunner builds it.
$names  = PhotoFileNames::forSite(PhotoFileNames::PERSON);
$photos = new MediaPhotoCache(http: HttpFactory::getHttp(), cacheRoot: JPATH_ROOT . '/media/com_cwmconnect/photos', names: $names);
$report = new SyncEngine($client, $repo, new PersonMapper(), photoCache: $photos)->run([]);

$member = $db->setQuery($db->createQuery()->select(['id', 'image'])->from('#__cwmconnect_details')->where('pc_person_id = ' . (int) $pcId))->loadObject();
$root   = JPATH_ROOT . '/media/com_cwmconnect/photos/';
$stem   = $names->stem((int) $pcId);
$thumb  = @getimagesize($root . 'thumb/' . $stem . '.jpg');
echo json_encode([
    'report' => $report->toArray(),
    'image'  => (string) ($member->image ?? ''),
    'thumb'  => $thumb ? $thumb[0] . 'x' . $thumb[1] : null,
    'web'    => array_map('basename', glob($root . 'web/' . $stem . '-*') ?: []),
    'stem'   => $stem,
    'by_id'  => array_map('basename', glob($root . '{,web/,thumb/}' . $pcId . '[.-]*', GLOB_BRACE) ?: []),
]);
"""


def check(label, ok, detail=''):
    results.append(ok)
    print(('  PASS ' if ok else '  FAIL ') + label + (f'  [{detail}]' if detail else ''), flush=True)


def ctr(*cmd):
    """Run a command in the web container, where the site's PHP sees a file at once."""
    out = subprocess.run(['ddev', 'exec', '--raw', *cmd], cwd=SITE_DIR, capture_output=True, text=True)
    return out.stdout.strip()


def thumb_size(name):
    return ctr('php', '-r', f'$s = @getimagesize("media/com_cwmconnect/photos/thumb/{name}"); echo $s ? $s[0] . "x" . $s[1] : "none";')


def raw(c, url, pairs=None):
    """A request through a harness client, with the body kept as bytes."""
    data = urllib.parse.urlencode(pairs).encode() if pairs else None
    try:
        r = c.op.open(urllib.request.Request(url, data=data), timeout=180)
        return r.status, r.headers.get('Content-Type', ''), r.read()
    except urllib.error.HTTPError as e:
        return e.code, e.headers.get('Content-Type', ''), e.read()


def exif_in_fpm():
    ctr('bash', '-c', 'echo \'<?php echo function_exists("exif_imagetype") ? "yes" : "no";\' > cwm-exif-probe.php')
    try:
        with urllib.request.urlopen(SITE + '/cwm-exif-probe.php', timeout=30) as r:
            return r.read().decode().strip()
    finally:
        ctr('rm', '-f', 'cwm-exif-probe.php')


def forget(thumb):
    ctr('rm', '-f', f'media/com_cwmconnect/photos/thumb/{thumb}')


def failed_on_exif(body):
    return EXIF.encode() in body


def layout(value):
    """Set the PDF layout option, or remove it when value is None."""
    params = "IF(JSON_VALID(params), params, '{}')"
    change = f"JSON_SET({params}, '$.pdf_layout', '{value}')" if value else f"JSON_REMOVE({params}, '$.pdf_layout')"
    sql(f"UPDATE {t('extensions')} SET params = {change} WHERE {COMPONENT}")


def cleanup():
    for (image,) in sql(f"SELECT image FROM {t('cwmconnect_details')} WHERE pc_person_id = {PC_ID} AND image NOT LIKE '%/%' AND image <> ''"):
        stem = image.rsplit('.', 1)[0]
        ctr('bash', '-c', f'rm -f media/com_cwmconnect/photos/{image} media/com_cwmconnect/photos/thumb/{stem}.jpg media/com_cwmconnect/photos/web/{stem}-*')
    ids = [r[0] for r in sql(f"SELECT id FROM {t('cwmconnect_details')} WHERE alias = '{ALIAS}' OR pc_person_id = {PC_ID}")]
    ids = [i for i in ids if link(int(i)) is not None]
    if ids:
        php(REMOVE, *ids)
    sql(f"DELETE FROM {t('cwmconnect_details')} WHERE alias = '{ALIAS}' OR pc_person_id = {PC_ID}; "
        f"DELETE FROM {t('cwmconnect_familyunit')} WHERE alias = 'pt-family'; "
        f"DELETE FROM {t('cwmconnect_kml')} WHERE alias = 'pt-kml'")
    ctr('bash', '-c', f'rm -rf images/cwm-pt media/com_cwmconnect/photos/{PC_ID}.* media/com_cwmconnect/photos/thumb/{PC_ID}.jpg '
                      f'media/com_cwmconnect/photos/thumb/{THUMB} media/com_cwmconnect/photos/thumb/hhn-pt-family.jpg '
                      f'media/com_cwmconnect/photos/web/{PC_ID}-* {HOUSEHOLDS}/{FAMILY_PHOTO}')


original_layout = sql(f"SELECT JSON_UNQUOTE(JSON_EXTRACT(params, '$.pdf_layout')) FROM {t('extensions')} WHERE {COMPONENT}")[0][0]
original_layout = None if original_layout == 'NULL' else original_layout
had_households = ctr('bash', '-c', f'test -d {HOUSEHOLDS} && echo yes') == 'yes'
cleanup()
exports = []
try:
    mode = 'the unfixed code' if BEFORE else 'the fix'
    print(f"== {SITE_ID}: {mode}, exif {'loaded' if EXIF_ON else 'off'}")
    want = 'yes' if EXIF_ON else 'no'
    fpm, cli = exif_in_fpm(), ctr('php', '-r', 'echo function_exists("exif_imagetype") ? "yes" : "no";')
    check(f'(setup) exif_imagetype() exists for the web and the CLI: {want}', fpm == want and cli == want, f'web {fpm}, cli {cli}')
    ctr('mkdir', '-p', 'images/cwm-pt')
    ctr('php', '-r', '$i = imagecreatetruecolor(600, 800); for ($y = 0; $y < 800; $y++) { imageline($i, 0, $y, 599, $y, '
                     f'imagecolorallocate($i, 40, intdiv($y, 4), 160)); }} imagejpeg($i, "{PHOTO}", 88);')
    served = ctr('curl', '-s', '-o', '/dev/null', '-w', '%{http_code}', f'http://127.0.0.1/{PHOTO}')
    check('(setup) the test photo is on the site and served', served == '200', served)

    print("== the sync caches a new member's photo")
    out, notices = php(SYNC_PHOTO, PC_ID, f'http://127.0.0.1/{PHOTO}')
    report = out['report']
    errors = [e.get('message', '') for e in report['errors']]
    if BEFORE:
        check('the photo step fails on exif_imagetype(), and the member gets no photo',
              any(EXIF in e for e in errors) and out['image'] == '', f"{errors} image={out['image']!r}")
    else:
        check('the photo is downloaded with no errors', report['photosDownloaded'] == 1 and errors == [],
              f"downloaded {report['photosDownloaded']}, errors {errors}")
        check('... the member gets it, under its keyed name', out['image'] == out['stem'] + '.jpg', repr(out['image']))
        check('... and no file is named by the Planning Center id', out['by_id'] == [], str(out['by_id']))
        check('... with its 300x400 directory thumbnail', out['thumb'] == '300x400', str(out['thumb']))
        check('... and its four web sizes', sorted(out['web']) == sorted(f"{out['stem']}-{s}.{f}" for s in ('thumb', 'medium') for f in ('webp', 'jpg')),
              str(out['web']))
    ours = [n for n in notices if 'cwmconnect' in n]
    check('PHP raised no warning or notice in our code', ours == [], str(ours[:3]))

    # A member entered by hand, with their own photo and a household photo.
    ctr('mkdir', '-p', HOUSEHOLDS)
    ctr('php', '-r', '$i = imagecreatetruecolor(1200, 800); imagefill($i, 0, 0, imagecolorallocate($i, 200, 120, 40)); '
                     f'imagejpeg($i, "{HOUSEHOLDS}/{FAMILY_PHOTO}", 88);')
    fid = int(sql(f"INSERT INTO {t('cwmconnect_familyunit')} (name, alias, description, image, published, metakey, metadesc, metadata, params, "
                  f"checked_out_time, modified, created, publish_up, publish_down) VALUES ('Zanzibar household', 'pt-family', '', '{FAMILY_PHOTO}', 1, "
                  f"'', '', '', '{{}}', UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP(), '2099-01-01 00:00:00'); "
                  f"SELECT LAST_INSERT_ID();")[0][0])
    mid = int(sql(f"INSERT INTO {t('cwmconnect_details')} (name, lname, alias, email_to, image, funitid, params, sortname1, sortname2, sortname3, "
                  f"created_by_alias, metakey, metadesc, metadata, xreference, lat, lng, attribs, published, access, display_in_directory, "
                  f"created, modified) VALUES ('Photo Zanzibar', 'Zanzibar', '{ALIAS}', '{ALIAS}@example.com', '{PHOTO}', {fid}, '{{}}', '', '', '', "
                  f"'', '', '', '{{}}', '', 36.1, -86.8, '', 1, 2, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP()); SELECT LAST_INSERT_ID();")[0][0])
    admin = admin_login()
    site = site_login(ADMIN_USER, ADMIN_PASS)

    for value, what, thumb, size in LAYOUTS:
        layout(value)

        print(f"== the admin's Build PDF button, {value} layout: {what}")
        forget(thumb)
        _, _, body = admin.get(SITE + '/administrator/index.php?option=com_cwmconnect&view=reports')
        status, ctype, data = raw(admin, SITE + '/administrator/index.php?option=com_cwmconnect&task=reports.generatepdf',
                                  [('report', 'directory'), (form_token(body), '1')])
        text = data.decode('utf-8', 'replace')
        try:
            reply = json.loads(data)
        except ValueError:
            reply = None
        if BEFORE:
            # The template's half-built HTML leaks ahead of the error reply.
            check('it fails on exif_imagetype()', EXIF in text, f"HTTP {status}, {'JSON' if reply else 'not JSON'}, ends {text[-160:]!r}")
        else:
            check('it sends the PDF back', status == 200 and ctype.startswith('application/pdf') and data[:5] == b'%PDF-',
                  f'HTTP {status} {ctype} {data[:60]!r}')
            check(f'... and {what} got its {size} thumbnail', thumb_size(thumb) == size, thumb_size(thumb))

        print(f"== the site's members PDF, {value} layout: {what}")
        forget(thumb)
        st, ct, pdf = raw(site, SITE + '/index.php?option=com_cwmconnect&view=members&format=pdf')
        if BEFORE:
            check('it fails on exif_imagetype()', failed_on_exif(pdf), f'HTTP {st} {ct} {pdf[:160]!r}')
        else:
            check('it renders', st == 200 and pdf.startswith(b'%PDF'), f'HTTP {st} {ct} {pdf[:160]!r}')
            check(f'... and {what} got its {size} thumbnail', thumb_size(thumb) == size, thumb_size(thumb))

    print("== the KMZ export: a member's own photo")
    if not sql(f"SELECT 1 FROM {t('cwmconnect_kml')} WHERE published = 1"):
        sql(f"INSERT INTO {t('cwmconnect_kml')} (name, alias, description, published, metakey, metadesc, metadata, params, style, created, "
            f"modified, publish_up, checked_out_time, publish_down) VALUES ('Photo test', 'pt-kml', '', 1, '', '', '', '{{}}', '', UTC_TIMESTAMP(), "
            f"UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP(), '2099-01-01 00:00:00')")
    forget(THUMB)
    _, _, body = admin.get(SITE + '/administrator/index.php?option=com_cwmconnect&view=reports')
    st, ct, kmz = raw(admin, SITE + f'/administrator/index.php?option=com_cwmconnect&task=reports.export&cdtype=kml&report=directory&{form_token(body)}=1')
    if BEFORE:
        check('it fails on exif_imagetype()', failed_on_exif(kmz), f'HTTP {st} {ct} {kmz[:160]!r}')
    else:
        names = zipfile.ZipFile(io.BytesIO(kmz)).namelist() if kmz[:2] == b'PK' else []
        check('it downloads a KMZ', st == 200 and names != [], f'HTTP {st} {ct} {kmz[:160]!r}')
        check("... carrying the member's photo", f'files/{mid}.jpg' in names, str(names[:6]))
        check('... as its 300x400 thumbnail', thumb_size(THUMB) == '300x400', thumb_size(THUMB))
finally:
    for path in exports:
        ctr('rm', '-f', path)
    layout(original_layout)
    cleanup()
    if not had_households:
        ctr('rm', '-rf', HOUSEHOLDS)

print(f'{sum(results)} passed, {len(results) - sum(results)} failed')
sys.exit(0 if all(results) else 1)
