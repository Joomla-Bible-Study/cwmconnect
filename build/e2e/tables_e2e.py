#!/usr/bin/env python3
"""Live check that the admin tables and the schema check run on the installed
Joomla without a PHP warning or notice: each table checks a record the way a
save does, and the dashboard's schema check runs. Nothing is saved. Joomla
raises its own deprecation notices silenced, so those don't count.
Usage: tables_e2e.py <site-id>
"""
import os
import sys

here = os.path.dirname(os.path.abspath(__file__))
SITE_ARG = sys.argv[1]
sys.argv = ['smart_search_e2e.py', SITE_ARG]
ns = {'__file__': os.path.join(here, 'smart_search_e2e.py'), '__name__': 'harness'}
exec(open(ns['__file__']).read().split('plugins = sql(')[0], ns)
if ns['props'].get(f'builder.{SITE_ARG}.role', '').strip() != 'test':
    sys.exit(f'{SITE_ARG} is not a test site (builder.{SITE_ARG}.role=test); refusing to run.')
php, SITE_ID = ns['php'], ns['SITE_ID']
results = []

# Every table the admin saves through, checked as a save would check it, with
# whatever PHP reports caught. check() reads the database but writes nothing.
CHECK = r"""
use CWM\Component\Cwmconnect\Administrator\Helper\SchemaCheck;

$reports = [];
// Only what reaches PHP unsilenced counts: Joomla raises its own deprecation
// notices silenced (@). Each report names the first place outside Joomla's
// own libraries that led to it, which is the code to fix.
set_error_handler(function (int $level, string $message) use (&$reports) {
    if (!(error_reporting() & $level)) {
        return true;
    }

    $where = '';
    foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
        if (isset($frame['file']) && !str_starts_with($frame['file'], JPATH_LIBRARIES)) {
            $where = str_replace(JPATH_ROOT . '/', '', $frame['file']) . ':' . $frame['line'];
            break;
        }
    }
    $reports[] = $message . ' (' . $where . ')';
    return true;
});
$out = [];

foreach (['Member', 'Familyunit', 'Position', 'Kml', 'Dirheader', 'PcFieldMap', 'FeedToken'] as $name) {
    $class = 'CWM\\Component\\Cwmconnect\\Administrator\\Table\\' . $name . 'Table';
    $reports = [];
    $table = new $class($db);

    if ($table->hasField('name')) {
        $table->name = 'Tables e2e ' . bin2hex(random_bytes(3));
    }

    $checked = $table->check();
    $out[$name] = ['checked' => $checked, 'reports' => $reports];
}

$reports = [];
SchemaCheck::hasFindings();
$out['SchemaCheck'] = ['checked' => true, 'reports' => $reports];

restore_error_handler();
echo json_encode($out);
"""


def check(label, ok, detail=''):
    results.append(ok)
    print(('  PASS ' if ok else '  FAIL ') + label + (f'  [{detail}]' if detail else ''), flush=True)


print(f'== {SITE_ID}: the admin tables and the schema check')
out, _ = php(CHECK)
for name, result in out.items():
    check(f'{name} runs without a PHP warning or notice', result['reports'] == [], '; '.join(result['reports'])[:300])

print(f'{sum(results)} passed, {len(results) - sum(results)} failed')
sys.exit(0 if all(results) else 1)
