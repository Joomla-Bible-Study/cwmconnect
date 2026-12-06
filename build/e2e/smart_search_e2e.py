#!/usr/bin/env python3
"""Live check that Smart Search follows every way a member is written.
Usage: smart_search_e2e.py <site-id> [--bench]
"""
import json
import os
import sys
import time

src = open(__file__.replace('smart_search_e2e.py', 'e2e_pairing.py')).read()
exec(src.split('# ---------------------------------------------------------------- run')[0])
SITE_ID = sys.argv[1]
BENCH = '--bench' in sys.argv
props = dict(line.split('=', 1) for line in open(PROPS).read().splitlines() if '=' in line and not line.startswith('#'))
SITE = props[f'builder.{SITE_ID}.url'].strip().replace('https://', 'http://')
SITE_DIR = props[f'builder.{SITE_ID}.path'].strip()
ADMIN_USER = props[f'builder.{SITE_ID}.admin_user'].strip()
ADMIN_PASS = props[f'builder.{SITE_ID}.admin_pass'].strip()
PREFIX = sql("SHOW TABLES LIKE '%\\_cwmconnect\\_details'")[0][0].split('cwmconnect_details')[0]
PC_ID = 990001
results = []

BOOT = r"""<?php
define('_JEXEC', 1);
define('JPATH_BASE', getcwd());
require JPATH_BASE . '/includes/defines.php';
require JPATH_BASE . '/includes/framework.php';
\JLoader::registerNamespace('CWM\\Component\\Cwmconnect\\Administrator', JPATH_ADMINISTRATOR . '/components/com_cwmconnect/src');
require_once JPATH_LIBRARIES . '/namespacemap.php';
(new \JNamespacePsr4Map())->load();
$container = \Joomla\CMS\Factory::getContainer();
$container->alias('session', 'session.cli')->alias('JSession', 'session.cli')->alias(\Joomla\CMS\Session\Session::class, 'session.cli')
    ->alias(\Joomla\Session\Session::class, 'session.cli')->alias(\Joomla\Session\SessionInterface::class, 'session.cli');
\Joomla\CMS\Factory::$application = $container->get(\Joomla\Console\Application::class);
$db = $container->get(\Joomla\Database\DatabaseInterface::class);

use CWM\Component\Cwmconnect\Administrator\Service\Search\FinderSearchIndex;
use CWM\Component\Cwmconnect\Administrator\Service\Search\SearchIndexInterface;

// The real index, with a record of what it was told.
$index = new class (new FinderSearchIndex($db)) implements SearchIndexInterface {
    public array $changed = [];
    public array $removed = [];
    public function __construct(private SearchIndexInterface $inner) {}
    public function memberChanged(int $memberId): void { $this->changed[] = $memberId; $this->inner->memberChanged($memberId); }
    public function membersRemoved(array $memberIds): void { array_push($this->removed, ...$memberIds); $this->inner->membersRemoved($memberIds); }
};
"""

SYNC = r"""
use CWM\Component\Cwmconnect\Administrator\Service\Pairing\MemberGroupSync;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\Client;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\DatabaseMemberRepository;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\MemberRepositoryInterface;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\PersonMapper;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\SyncEngine;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\UpsertOutcome;

[$script, $pcId, $lastName, $phone] = $argv;
$page = [
    'data' => [[
        'type' => 'Person', 'id' => $pcId,
        'attributes' => ['first_name' => 'Sam', 'last_name' => $lastName, 'birthdate' => '1980-05-12', 'anniversary' => '2005-06-18',
                         'gender' => 'M', 'membership' => 'Member', 'status' => 'active',
                         'directory_shared_info' => ['home_address' => true, 'birthdate' => false, 'mobile_phone' => true]],
        'relationships' => ['emails' => ['data' => [['type' => 'Email', 'id' => 'e1']]],
                            'phone_numbers' => ['data' => [['type' => 'PhoneNumber', 'id' => 'p1']]],
                            'addresses' => ['data' => [['type' => 'Address', 'id' => 'a1']]]],
    ]],
    'included' => [
        ['type' => 'Email', 'id' => 'e1', 'attributes' => ['address' => 'sam.ss@example.com', 'primary' => true]],
        ['type' => 'PhoneNumber', 'id' => 'p1', 'attributes' => ['number' => $phone, 'location' => 'Home', 'primary' => true]],
        ['type' => 'Address', 'id' => 'a1', 'attributes' => ['street' => '9 Elm St', 'city' => 'Zanzibar', 'state' => 'TN',
                                                                'country_code' => 'US', 'zip' => '37212', 'primary' => true]],
    ],
    'links' => [],
];
$client = new class ($page) extends Client {
    public function __construct(private array $page) {}
    public function getJson(string $path, array $query = []): array { return $this->page; }
    public function getJsonAbsolute(string $url): array { return ['data' => [], 'included' => [], 'links' => []]; }
};
// The real repository, but its sweep is held back: this run sees one person,
// and the test site keeps other synced rows. The sweep is checked on its own.
$real = new DatabaseMemberRepository($db, MemberGroupSync::configured($db), null, $index);
$repo = new class ($real) implements MemberRepositoryInterface {
    public function __construct(private MemberRepositoryInterface $inner) {}
    public function upsertByPcPersonId(array $attrs): UpsertOutcome { return $this->inner->upsertByPcPersonId($attrs); }
    public function deleteMissingPcPersonIds(array $seen): int { return 0; }
    public function findIdByPcPersonId(int $id): ?int { return $this->inner->findIdByPcPersonId($id); }
    public function updateImageByPcPersonId(int $id, string $path, string $hash): void {}
    public function findImageHashByPcPersonId(int $id): ?string { return null; }
};
$report = new SyncEngine($client, $repo, new PersonMapper(), searchIndex: $index)->run([]);
echo json_encode(['changed' => $index->changed, 'report' => $report->toArray()]);
"""

SWEEP = r"""
use CWM\Component\Cwmconnect\Administrator\Service\Pairing\MemberGroupSync;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\DatabaseMemberRepository;

$seen = array_map('intval', array_slice($argv, 1));
$deleted = new DatabaseMemberRepository($db, MemberGroupSync::configured($db), null, $index)->deleteMissingPcPersonIds($seen);
echo json_encode(['deleted' => $deleted, 'removed' => $index->removed]);
"""

FIELDS = r"""
use CWM\Component\Cwmconnect\Administrator\Service\Pc\DatabaseCustomFieldWriter;

// No user in the session, as a scheduled sync runs.
[$script, $memberId, $fieldId] = $argv;
$w = new DatabaseCustomFieldWriter($db);
$out = [];
foreach (['Choir', 'Choir', 'Ushers'] as $value) {
    $out[] = $w->writeValues((int) $memberId, [(int) $fieldId => [$value]]);
}
echo json_encode($out);
"""

REMOVE = r"""
$index->membersRemoved(array_map('intval', array_slice($argv, 1)));
echo json_encode(['removed' => count($argv) - 1]);
"""

BENCHMARK = r"""
[$script, $first, $last] = $argv;
$ids = range((int) $first, (int) $last);
$t = microtime(true);
foreach ($ids as $id) { $index->memberChanged($id); }
$indexed = microtime(true) - $t;
$t = microtime(true);
$index->membersRemoved($ids);
$removed = microtime(true) - $t;
echo json_encode(['n' => count($ids), 'index_s' => round($indexed, 2), 'remove_s' => round($removed, 2)]);
"""


def php(body, *args):
    path = SITE_DIR + '/tmp/smart-search-e2e.php'
    with open(path, 'w') as fh:
        fh.write(BOOT + body)
    subprocess.run(['ddev', 'mutagen', 'sync'], cwd=SITE_DIR, capture_output=True)
    out = subprocess.run(['ddev', 'exec', 'php', 'tmp/smart-search-e2e.php', *map(str, args)], cwd=SITE_DIR, capture_output=True, text=True)
    os.remove(path)
    subprocess.run(['ddev', 'mutagen', 'sync'], cwd=SITE_DIR, capture_output=True)
    lines = [l for l in out.stdout.strip().splitlines() if l.startswith('{') or l.startswith('[')]
    if out.returncode != 0 or not lines:
        raise RuntimeError(out.stdout + out.stderr)
    notices = [l for l in (out.stdout + out.stderr).splitlines() if 'Deprecated' in l or 'Warning' in l or 'Notice' in l]
    return json.loads(lines[-1]), notices


def check(label, ok, detail=''):
    results.append(ok)
    print(('  PASS ' if ok else '  FAIL ') + label + (f'  [{detail}]' if detail else ''), flush=True)


def member(alias, display, pc='NULL', user='NULL'):
    sql(f"DELETE FROM {t('cwmconnect_details')} WHERE alias = '{alias}'")
    return int(sql(f"INSERT INTO {t('cwmconnect_details')} (name, lname, alias, email_to, telephone, address, params, sortname1, sortname2, sortname3, "
                   f"created_by_alias, metakey, metadesc, metadata, xreference, lat, lng, attribs, published, access, display_in_directory, pc_person_id, "
                   f"user_id, created, modified) VALUES ('{alias} Zanzibar', 'Zanzibar', '{alias}', '{alias}@example.com', '555-0199', '9 Elm St', '{{}}', "
                   f"'', '', '', '', '', '', '{{}}', '', 0, 0, '', 1, 2, {display}, {pc}, {user}, UTC_TIMESTAMP(), UTC_TIMESTAMP()); "
                   f"SELECT LAST_INSERT_ID();")[0][0])


def link(mid):
    rows = sql(f"SELECT title FROM {t('finder_links')} WHERE url LIKE '%option=com_cwmconnect&view=member&id={mid}'")
    return rows[0][0] if rows else None


def save(c, mid):
    f = c.form(SITE + f'/administrator/index.php?option=com_cwmconnect&task=member.edit&id={mid}', lambda f: f.attrs.get('name') == 'adminForm')
    f.set('task', 'member.save')
    _, status, body = c.submit(f)
    return status == 200 and any('saved' in m.lower() for m in messages(body)), f'HTTP {status} {messages(body)}'


def token(c):
    _, _, body = c.get(SITE + '/administrator/index.php?option=com_cwmconnect&view=members')
    return form_token(body)


def account(c, username):
    admin_save_user(c, 0, name=username, username=username, email=f'{username}@example.com', password=PW, password2=PW)
    return user_id(username)


ALIASES = "('ss-shown', 'ss-hidden', 'ss-portal', 'ss-manual', 'ss-merge', 'ss-target', 'ss-field', 'ss-inplace')"
USERS = "('ss-portal', 'ss-merge')"
FINDER = (f"type = 'plugin' AND ((folder = 'finder' AND element = 'cwmconnect') OR (folder = 'content' AND element = 'finder'))")


def cleanup():
    sql(f"DELETE m FROM {t('user_usergroup_map')} m JOIN {t('users')} u ON u.id = m.user_id WHERE u.username IN {USERS}; "
        f"DELETE v FROM {t('cwmconnect_verified_emails')} v JOIN {t('users')} u ON u.id = v.user_id WHERE u.username IN {USERS}; "
        f"UPDATE {t('cwmconnect_details')} d JOIN {t('users')} u ON u.id = d.user_id SET d.user_id = NULL WHERE u.username IN {USERS}; "
        f"DELETE FROM {t('users')} WHERE username IN {USERS}; "
        f"DELETE FROM {t('cwmconnect_details')} WHERE alias IN {ALIASES} OR pc_person_id = {PC_ID} OR alias LIKE 'ss-bench-%'; "
        f"DELETE FROM {t('fields_values')} WHERE field_id IN (SELECT id FROM {t('fields')} WHERE name = 'ss-e2e-field'); "
        f"DELETE FROM {t('fields')} WHERE name = 'ss-e2e-field'")


plugins = sql(f"SELECT extension_id, enabled FROM {t('extensions')} WHERE {FINDER}")
cleanup()
sql(f"UPDATE {t('extensions')} SET enabled = 1 WHERE {FINDER}")
try:
    admin = admin_login()
    print(f'== {SITE_ID}: the member form')
    shown, hidden = member('ss-shown', 1), member('ss-hidden', 0)
    ok, detail = save(admin, shown)
    check('saving a listed member works', ok, detail)
    check('... and indexes it', link(shown) is not None)
    ok, detail = save(admin, hidden)
    check('saving a member hidden from the directory works', ok, detail)
    check('... and leaves it out', link(hidden) is None)
    sql(f"UPDATE {t('cwmconnect_details')} SET display_in_directory = 0 WHERE id = {shown}")
    save(admin, shown)
    check('saving a member hidden since it was indexed takes it out', link(shown) is None)

    print('== the My Profile portal')
    uid = account(admin, 'ss-portal')
    portal = member('ss-portal', 1, user=uid)
    save(admin, portal)
    check('(setup) the portal member is indexed', link(portal) is not None)
    me = site_login('ss-portal', PW)
    for value, want in (('0', False), ('1', True)):
        f = me.form(SITE + '/index.php?option=com_cwmconnect&view=myprofile', lambda f: 'myprofile.save' in f.action)
        f.set('jform[display_in_directory]', value)
        _, status, body = me.submit(f)
        stored = sql(f"SELECT display_in_directory FROM {t('cwmconnect_details')} WHERE id = {portal}")[0][0]
        check(f'a member {"listing" if want else "hiding"} themselves {"is indexed again" if want else "drops out"}',
              stored == value and (link(portal) is not None) == want, f'HTTP {status} stored={stored} {messages(body)}')

    print('== the Planning Center sync')
    run, notices = php(SYNC, PC_ID, 'Zanzibar', '555-0100')
    mid = int(sql(f"SELECT id FROM {t('cwmconnect_details')} WHERE pc_person_id = {PC_ID}")[0][0])
    check('a new member is indexed', run['changed'] == [mid] and run['report']['added'] == 1 and link(mid) == 'Sam Zanzibar',
          f"{run['changed']} {link(mid)}")
    check('... without notices', notices == [], '; '.join(notices)[:200])
    before = sql(f"SELECT modified, pc_last_synced_at FROM {t('cwmconnect_details')} WHERE id = {mid}")[0]
    time.sleep(1.1)
    run, _ = php(SYNC, PC_ID, 'Zanzibar', '555-0100')
    after = sql(f"SELECT modified, pc_last_synced_at FROM {t('cwmconnect_details')} WHERE id = {mid}")[0]
    check('the same details again are left alone', run['changed'] == [] and run['report']['updated'] == 1, str(run['changed']))
    check('... modified stays, the sync time moves', after[0] == before[0] and after[1] != before[1], f'{before} -> {after}')
    run, _ = php(SYNC, PC_ID, 'Zanzibar', '555-0177')
    check('a changed phone number reindexes', run['changed'] == [mid])
    after2 = sql(f"SELECT modified FROM {t('cwmconnect_details')} WHERE id = {mid}")[0][0]
    check('... and moves modified', after2 != after[0], f'{after[0]} -> {after2}')
    run, _ = php(SYNC, PC_ID, 'Zanzibart', '555-0177')
    check('a changed name shows in the index', run['changed'] == [mid] and link(mid) == 'Sam Zanzibart', str(link(mid)))
    others = [r[0] for r in sql(f"SELECT pc_person_id FROM {t('cwmconnect_details')} WHERE pc_person_id IS NOT NULL AND pc_person_id <> {PC_ID}")]
    run, _ = php(SWEEP, *(others or [1]))
    check('the sweep takes a departed member out', run['removed'] == [mid] and link(mid) is None
          and not sql(f"SELECT 1 FROM {t('cwmconnect_details')} WHERE id = {mid}"), str(run))

    print('== the custom-field writer')
    fid = int(sql(f"INSERT INTO {t('fields')} (context, group_id, title, name, label, default_value, type, note, description, state, required, "
                  f"params, fieldparams, language, created_time, modified_time, created_user_id, access) VALUES ('com_cwmconnect.member', 0, "
                  f"'SS e2e', 'ss-e2e-field', 'SS e2e', '', 'text', '', '', 1, 0, '{{}}', '{{}}', '*', UTC_TIMESTAMP(), UTC_TIMESTAMP(), 0, 1); "
                  f"SELECT LAST_INSERT_ID();")[0][0])
    fm = member('ss-field', 1)
    out, _ = php(FIELDS, fm, fid)
    stored = sql(f"SELECT value FROM {t('fields_values')} WHERE field_id = {fid} AND item_id = '{fm}'")
    check('a value is written, the same value again is not, a new one is', out == [1, 0, 1] and stored == [['Ushers']], f'{out} {stored}')

    print('== Reconcile')
    manual = member('ss-manual', 1)
    save(admin, manual)
    check('(setup) the hand-entered member is indexed', link(manual) is not None)
    admin.post(SITE + '/administrator/index.php?option=com_cwmconnect', [('task', 'reconcile.delete'), ('id', str(manual)), (token(admin), '1')])
    check('deleting it takes it out', link(manual) is None and not sql(f"SELECT 1 FROM {t('cwmconnect_details')} WHERE id = {manual}"))
    um = account(admin, 'ss-merge')
    merge = member('ss-merge', 1, user=um)
    target = member('ss-target', 1, pc=PC_ID)
    save(admin, merge)
    check('(setup) the duplicate is indexed and the synced row is not', link(merge) is not None and link(target) is None)
    admin.post(SITE + '/administrator/index.php?option=com_cwmconnect',
               [('task', 'reconcile.merge'), ('id', str(merge)), ('pc_person_id', str(PC_ID)), (token(admin), '1')])
    check('merging takes the duplicate out', link(merge) is None and not sql(f"SELECT 1 FROM {t('cwmconnect_details')} WHERE id = {merge}"))
    check('... and moves the account to the synced row', sql(f"SELECT user_id FROM {t('cwmconnect_details')} WHERE id = {target}")[0][0] == str(um))

    print('== a removal after a full index updated the entry in place')
    inplace = member('ss-inplace', 1)
    sql(f"UPDATE {t('cwmconnect_details')} SET telephone = '555-7731', email_to = 'inplace7731@example.com' WHERE id = {inplace}")
    save(admin, inplace)
    terms = lambda: int(sql(f"SELECT COUNT(*) FROM {t('finder_terms')} WHERE term LIKE '%7731%'")[0][0])
    count = lambda: sql(f"SELECT links FROM {t('finder_terms')} WHERE term = '555-7731'")
    check('(setup) indexed once, counted once', terms() > 0 and count() == [['1']], str(count()))
    sql(f"UPDATE {t('cwmconnect_details')} SET modified = modified + INTERVAL 1 MINUTE WHERE id = {inplace}")
    subprocess.run(['ddev', 'exec', 'php', 'cli/joomla.php', 'finder:index', '--no-interaction'], cwd=SITE_DIR, capture_output=True, text=True)
    check("(setup) core's in-place update counted it again", count() == [['2']], str(count()))
    save(admin, inplace)
    check('saving it counts it once again', count() == [['1']], str(count()))
    sql(f"UPDATE {t('cwmconnect_details')} SET modified = modified + INTERVAL 1 MINUTE WHERE id = {inplace}")
    subprocess.run(['ddev', 'exec', 'php', 'cli/joomla.php', 'finder:index', '--no-interaction'], cwd=SITE_DIR, capture_output=True, text=True)
    php(REMOVE, inplace)
    check('removing it after another in-place update leaves none of its terms', link(inplace) is None and terms() == 0, f'{terms()} left')

    if BENCH:
        print('== timing')
        sql(f"INSERT INTO {t('cwmconnect_details')} (name, lname, alias, email_to, telephone, address, suburb, state, postcode, params, sortname1, "
            f"sortname2, sortname3, created_by_alias, metakey, metadesc, metadata, xreference, lat, lng, attribs, published, access, "
            f"display_in_directory, created, modified) SELECT CONCAT('Bench Person ', n), 'Person', CONCAT('ss-bench-', n), "
            f"CONCAT('bench', n, '@example.com'), '555-0100', CONCAT(n, ' Elm St'), 'Nashville', 'TN', '37212', '{{}}', '', '', '', '', '', '', "
            f"'{{}}', '', 0, 0, '', 1, 2, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP() FROM (SELECT a.N + b.N * 10 + c.N * 100 + 1 AS n FROM "
            f"(SELECT 0 N UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9) a, "
            f"(SELECT 0 N UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9) b, "
            f"(SELECT 0 N UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5) c) nums WHERE n <= 540")
        first, last = [int(x) for x in sql(f"SELECT MIN(id), MAX(id) FROM {t('cwmconnect_details')} WHERE alias LIKE 'ss-bench-%'")[0]]
        out, _ = php(BENCHMARK, first, last)
        print(f"  {out['n']} members: indexed in {out['index_s']} s ({out['index_s'] / out['n'] * 1000:.0f} ms each), "
              f"removed in {out['remove_s']} s", flush=True)
finally:
    # Through the index, while the plugin is on: deleting the rows directly
    # would leave their terms behind, counted as still in use.
    ids = [r[0] for r in sql(f"SELECT SUBSTRING_INDEX(url, '&id=', -1) FROM {t('finder_links')} "
                             f"WHERE url LIKE '%option=com_cwmconnect&view=member&id=%'")]
    if ids:
        php(REMOVE, *ids)
    for ext_id, enabled in plugins:
        sql(f"UPDATE {t('extensions')} SET enabled = {enabled} WHERE extension_id = {ext_id}")
    cleanup()

print(f'{sum(results)} passed, {len(results) - sum(results)} failed')
sys.exit(0 if all(results) else 1)
