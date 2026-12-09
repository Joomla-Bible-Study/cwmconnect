#!/usr/bin/env python3
"""Live check that a test site takes the published release through Joomla's own
updater, as System > Update > Extensions does it: the update server in the
installed package offers the release, its download matches the feed's checksum,
and the installer brings every part of the package to the new version.

Run it after publishing a release, on a site still running an older version. It
changes the site, so it takes a DDEV database snapshot first and prints how to
restore it.
Usage: feed_update_e2e.py <site-id>
"""
import os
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
php, SITE_ID, SITE_DIR = ns['php'], ns['SITE_ID'], ns['SITE_DIR']
results = []

# Every step needs the package's row and com_installer's minimum stability,
# which the administrator's Update button passes too.
SETUP = r"""
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Updater\Update;
use Joomla\CMS\Updater\Updater;

$pkg = $db->setQuery(
    $db->createQuery()->select('extension_id, manifest_cache')->from('#__extensions')
        ->where($db->quoteName('element') . ' = ' . $db->quote('pkg_cwmconnect'))
)->loadObject();
$pkgId     = (int) $pkg->extension_id;
$stability = (int) ComponentHelper::getParams('com_installer')->get('minimum_stability', Updater::STABILITY_STABLE);

function pendingUpdate($db, int $pkgId): ?object
{
    return $db->setQuery(
        $db->createQuery()->select('update_id, version, detailsurl')->from('#__updates')
            ->where($db->quoteName('extension_id') . ' = ' . $pkgId)
    )->loadObject();
}
"""

FIND = SETUP + r"""
// A cache timeout of 0 reads the feed now, however recently the site looked.
Updater::getInstance()->findUpdates([$pkgId], 0, $stability);
$row = pendingUpdate($db, $pkgId);
$out = ['installed' => json_decode($pkg->manifest_cache)->version ?? '', 'update' => null];

if ($row) {
    $update = new Update();
    $update->loadFromXml($row->detailsurl, $stability);
    $checksums = [];

    foreach (['sha256', 'sha384', 'sha512'] as $hash) {
        if ($update->get($hash, false)) {
            $checksums[] = $hash;
        }
    }

    $out['update'] = [
        'id'        => (int) $row->update_id,
        'version'   => $row->version,
        'download'  => trim((string) ($update->get('downloadurl')->_data ?? '')),
        'checksums' => $checksums,
    ];
}

echo json_encode($out);
"""

APPLY = SETUP + r"""
[$script, $updateId] = $argv;
$app = \Joomla\CMS\Factory::getApplication();
$app->getLanguage()->load('lib_joomla', JPATH_ADMINISTRATOR);
$app->getLanguage()->load('com_installer', JPATH_ADMINISTRATOR);

// Whatever PHP reports during the update, and where. Joomla raises its own
// deprecation notices silenced (@), so those don't count.
$reports = [];
set_error_handler(function (int $level, string $message, string $file = '', int $line = 0) use (&$reports) {
    if (error_reporting() & $level) {
        $reports[] = $message . ' (' . str_replace(JPATH_ROOT . '/', '', $file) . ':' . $line . ')';
    }

    return true;
});

// What System > Update > Extensions > Update runs for the selected update:
// download, checksum, then the installer's update route.
$model = $app->bootComponent('com_installer')->getMVCFactory()
    ->createModel('Update', 'Administrator', ['ignore_request' => true]);
$model->update([(int) $updateId], $stability);
restore_error_handler();

$messages = [];

foreach ($app->getMessageQueue() as $type => $queued) {
    foreach ((array) $queued as $message) {
        $messages[] = ['type' => $type, 'text' => trim(strip_tags((string) $message))];
    }
}

echo json_encode(['result' => (bool) $model->getState('result'), 'messages' => $messages, 'reports' => $reports]);
"""

AFTER = SETUP + r"""
$parts = [];
$rows  = $db->setQuery(
    $db->createQuery()->select('type, folder, element, manifest_cache')->from('#__extensions')
        ->where('(' . $db->quoteName('extension_id') . ' = ' . $pkgId . ' OR ' . $db->quoteName('package_id') . ' = ' . $pkgId . ')')
)->loadObjectList();

foreach ($rows as $row) {
    $parts[] = [
        'name'    => implode(' ', array_filter([$row->type, $row->folder, $row->element])),
        'version' => json_decode($row->manifest_cache)->version ?? '',
    ];
}

Updater::getInstance()->findUpdates([$pkgId], 0, $stability);
echo json_encode(['parts' => $parts, 'pending' => pendingUpdate($db, $pkgId)?->version]);
"""


def check(label, ok, detail=''):
    """Detail explains a failure, so a pass leaves it out."""
    results.append(ok)
    print(('  PASS ' if ok else '  FAIL ') + label + (f'  [{detail}]' if detail and not ok else ''), flush=True)


def finish():
    print(f'{sum(results)} passed, {len(results) - sum(results)} failed')
    sys.exit(0 if results and all(results) else 1)


print(f"== {SITE_ID}: the published release, through Joomla's updater")
found, _ = php(FIND)
update = found['update']
check(f"the update server offers a newer release than the installed {found['installed']}", update is not None,
      'nothing newer is published; restore a snapshot from before the last update, or install an older build')
if not update:
    finish()

print(f"  offered {update['version']} ({', '.join(update['checksums']) or 'no checksum'}), downloaded from {update['download']}")
check('the feed gives a checksum for the download', update['checksums'] != [], 'no sha256, sha384 or sha512: Joomla warns that it cannot check the file')

name = f"pre-{update['version']}-update-{time.strftime('%Y%m%d%H%M%S')}"
snapshot = subprocess.run(['ddev', 'snapshot', '--name', name], cwd=SITE_DIR, capture_output=True, text=True)
if snapshot.returncode != 0:
    check('a database snapshot is taken first', False, (snapshot.stdout + snapshot.stderr).strip()[-300:])
    finish()
print(f'  snapshot {name}: `ddev snapshot restore {name}` in {SITE_DIR} puts the site back')

applied, notices = php(APPLY, update['id'])
notices = [n for n in notices if not n.startswith('{')]
for message in applied['messages']:
    print(f"  [{message['type']}] {message['text']}")
trouble = [m['text'] for m in applied['messages'] if m['type'] in ('error', 'warning')]
check('the download passes its checksum and installs', applied['result'] and not trouble, '; '.join(trouble)[:300])
check('the update raises no PHP warning or notice', not applied['reports'] and not notices, '; '.join(applied['reports'] + notices)[:300])

after, _ = php(AFTER)
behind = [f"{p['name']} {p['version']}" for p in after['parts'] if p['version'] != update['version']]
check(f"every part of the package is at {update['version']}", len(after['parts']) > 1 and not behind, ', '.join(behind))
check('a fresh check offers nothing newer', after['pending'] is None, f"still offered {after['pending']}")
finish()
