#!/usr/bin/env python3
"""Live check that the sync writes mapped custom fields with no user in the
session, as a scheduled sync runs. Usage: custom_fields_e2e.py <site-id>
"""
import json
import re
import os
import sys

here = os.path.dirname(os.path.abspath(__file__))
SITE_ARG = sys.argv[1]
sys.argv = ['smart_search_e2e.py', SITE_ARG]
ns = {'__file__': os.path.join(here, 'smart_search_e2e.py'), '__name__': 'harness'}
exec(open(ns['__file__']).read().split('plugins = sql(')[0], ns)
globals().update({k: ns[k] for k in ('sql', 't', 'php', 'member', 'link', 'save', 'admin_login', 'messages', 'REMOVE', 'SITE_ID', 'PC_ID')})
results = []

FIELDSYNC = r"""
use CWM\Component\Cwmconnect\Administrator\Service\Pairing\MemberGroupSync;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\Client;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\DatabaseCustomFieldWriter;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\DatabaseFieldMapRepository;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\DatabaseMemberRepository;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\MemberRepositoryInterface;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\PersonMapper;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\SyncEngine;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\UpsertOutcome;

// No user is put in the session: a scheduled sync has none.
[$script, $people] = $argv;
$data = [];
$included = [];
foreach (json_decode($people, true) as [$pcId, $datums]) {
    $refs = [];
    foreach ($datums as $i => [$pcFieldId, $value]) {
        $refs[] = ['type' => 'FieldDatum', 'id' => "fd$pcId-$i"];
        $included[] = ['type' => 'FieldDatum', 'id' => "fd$pcId-$i", 'attributes' => ['value' => $value],
                       'relationships' => ['field_definition' => ['data' => ['type' => 'FieldDefinition', 'id' => (string) $pcFieldId]]]];
    }
    $data[] = ['type' => 'Person', 'id' => (string) $pcId,
               'attributes' => ['first_name' => 'Cf', 'last_name' => 'Zanzibar' . $pcId, 'status' => 'active'],
               'relationships' => ['field_data' => ['data' => $refs]]];
}
$page = ['data' => $data, 'included' => $included, 'links' => []];
$client = new class ($page) extends Client {
    public function __construct(private array $page) {}
    public function getJson(string $path, array $query = []): array { return $this->page; }
    public function getJsonAbsolute(string $url): array { return ['data' => [], 'included' => [], 'links' => []]; }
};
$real = new DatabaseMemberRepository($db, MemberGroupSync::configured($db), null, $index);
$repo = new class ($real) implements MemberRepositoryInterface {
    public function __construct(private MemberRepositoryInterface $inner) {}
    public function upsertByPcPersonId(array $attrs): UpsertOutcome { return $this->inner->upsertByPcPersonId($attrs); }
    public function deleteMissingPcPersonIds(array $seen): int { return 0; }
    public function findIdByPcPersonId(int $id): ?int { return $this->inner->findIdByPcPersonId($id); }
    public function updateImageByPcPersonId(int $id, string $path, string $hash): void {}
    public function findImageHashByPcPersonId(int $id): ?string { return null; }
};
$report = new SyncEngine($client, $repo, new PersonMapper(), new DatabaseFieldMapRepository($db), new DatabaseCustomFieldWriter($db),
    searchIndex: $index)->run([]);
$session = \Joomla\CMS\Factory::getApplication()->getSession()->get('user');
echo json_encode(['changed' => $index->changed, 'report' => $report->toArray(), 'sessionUser' => $session?->id ?? 0]);
"""


def check(label, ok, detail=''):
    results.append(ok)
    print(('  PASS ' if ok else '  FAIL ') + label + (f'  [{detail}]' if detail else ''), flush=True)


def field(name, ftype, context='com_cwmconnect.member', fieldparams='{}'):
    return int(sql(f"INSERT INTO {t('fields')} (context, group_id, title, name, label, default_value, type, note, description, state, required, "
                   f"params, fieldparams, language, created_time, modified_time, created_user_id, access) VALUES ('{context}', 0, '{name}', "
                   f"'{name}', '{name}', '', '{ftype}', '', '', 1, 0, '{{}}', '{fieldparams}', '*', UTC_TIMESTAMP(), UTC_TIMESTAMP(), 0, 1); "
                   f"SELECT LAST_INSERT_ID();")[0][0])


def mapping(pc_field_id, field_id):
    sql(f"INSERT INTO {t('cwmconnect_pc_field_map')} (pc_field_id, pc_field_slug, pc_field_name, joomla_field_id, created_at) "
        f"VALUES ({pc_field_id}, 'cf-e2e-{pc_field_id}', 'CF e2e {pc_field_id}', {field_id}, UTC_TIMESTAMP())")


def stored(field_id, mid):
    return sorted(r[0] for r in sql(f"SELECT IFNULL(value, '<NULL>') FROM {t('fields_values')} WHERE field_id = {field_id} AND item_id = '{mid}'"))


def sync(a, b=None):
    """One run with the member under test, and a second person when given."""
    people = [[PC_ID, [list(d) for d in a]]] + ([[PC_ID + 1, [list(d) for d in b]]] if b is not None else [])
    return php(FIELDSYNC, json.dumps(people))


def cleanup():
    sql(f"DELETE FROM {t('cwmconnect_pc_field_map')} WHERE pc_field_slug LIKE 'cf-e2e-%'; "
        f"DELETE FROM {t('fields_values')} WHERE field_id IN (SELECT id FROM {t('fields')} WHERE name LIKE 'cf-e2e-%'); "
        f"DELETE FROM {t('fields')} WHERE name LIKE 'cf-e2e-%'; "
        f"DELETE FROM {t('cwmconnect_details')} WHERE pc_person_id IN ({PC_ID}, {PC_ID + 1})")


FINDER = "type = 'plugin' AND ((folder = 'finder' AND element = 'cwmconnect') OR (folder = 'content' AND element = 'finder'))"
plugins = sql(f"SELECT extension_id, enabled FROM {t('extensions')} WHERE {FINDER}")
existing_maps = sql(f"SELECT COUNT(*) FROM {t('cwmconnect_pc_field_map')} WHERE pc_field_slug NOT LIKE 'cf-e2e-%'")[0][0]
cleanup()
sql(f"UPDATE {t('extensions')} SET enabled = 1 WHERE {FINDER}")
mid = None
try:
    print(f'== {SITE_ID}: custom fields from a sync with no user in the session ({existing_maps} other mappings)')
    text = field('cf-e2e-text', 'text')
    boxes = field('cf-e2e-boxes', 'checkboxes', fieldparams=json.dumps({'options': {
        'options0': {'name': 'Choir', 'value': 'Choir'}, 'options1': {'name': 'Ushers', 'value': 'Ushers'},
        'options2': {'name': 'Greeters', 'value': 'Greeters'}}}))
    other = field('cf-e2e-other', 'text', context='com_content.article')
    mapping(9901, text)
    mapping(9902, boxes)
    mapping(9903, other)

    out, notices = sync([(9901, 'Veteran'), (9902, 'Choir'), (9902, 'Ushers'), (9903, 'Elsewhere')])
    mid = int(sql(f"SELECT id FROM {t('cwmconnect_details')} WHERE pc_person_id = {PC_ID}")[0][0])
    check('(setup) nobody is in the session', out['sessionUser'] == 0, str(out['sessionUser']))
    check('a text field is written', stored(text, mid) == ['Veteran'], str(stored(text, mid)))
    check('a checkboxes field keeps every checked option', stored(boxes, mid) == ['Choir', 'Ushers'], str(stored(boxes, mid)))
    check('a mapping to a field of another component writes nothing', stored(other, mid) == [], str(stored(other, mid)))
    check('... and two fields count as written', out['report']['customFieldsWritten'] == 2 and out['report']['errors'] == [],
          f"{out['report']['customFieldsWritten']} {out['report']['errors']}")
    check('... without notices', notices == [], '; '.join(notices)[:200])

    out, _ = sync([(9901, 'Veteran'), (9902, 'Choir'), (9902, 'Ushers')])
    check('the same values again change nothing', out['report']['customFieldsWritten'] == 0 and out['changed'] == [],
          f"{out['report']['customFieldsWritten']} {out['changed']}")
    out, _ = sync([(9901, 'Veteran'), (9902, 'Ushers'), (9902, 'Choir')])
    check('options in another order change nothing', out['report']['customFieldsWritten'] == 0 and out['changed'] == [],
          f"{out['report']['customFieldsWritten']} {out['changed']}")
    out, _ = sync([(9901, 'Retired'), (9902, 'Choir'), (9902, 'Ushers')])
    check('a changed value is written and reindexes the member', stored(text, mid) == ['Retired']
          and out['report']['customFieldsWritten'] == 1 and out['changed'] == [mid], f"{stored(text, mid)} {out['changed']}")

    admin = admin_login()
    _, _, html = admin.get(ns['SITE'] + f'/administrator/index.php?option=com_cwmconnect&task=member.edit&id={mid}')
    locked = [re.search(r'<input[^>]*name="jform\[com_fields\]\[' + n + r'\][^"]*"[^>]*>', html) for n in ('cf-e2e-text', 'cf-e2e-boxes')]
    check('(setup) the member form shows both fields, locked', all(m and 'disabled' in m.group(0) for m in locked),
          str([m.group(0)[:80] if m else None for m in locked]))
    admin.get(ns['SITE'] + f'/administrator/index.php?option=com_cwmconnect&task=member.cancel&id={mid}')
    ok, detail = save(admin, mid)
    check('saving the member in the admin form works', ok, detail)
    check('... and leaves both fields as the sync wrote them', stored(text, mid) == ['Retired'] and stored(boxes, mid) == ['Choir', 'Ushers'],
          f'{stored(text, mid)} {stored(boxes, mid)}')

    out, _ = sync([(9902, 'Choir')], [(9902, 'Greeters')])
    other_mid = int(sql(f"SELECT id FROM {t('cwmconnect_details')} WHERE pc_person_id = {PC_ID + 1}")[0][0])
    check('a field nobody in the run holds keeps its values', stored(text, mid) == ['Retired'] and stored(boxes, mid) == ['Choir'],
          f'{stored(text, mid)} {stored(boxes, mid)}')
    out, _ = sync([(9902, 'Choir')], [(9901, 'Other'), (9902, 'Greeters')])
    check('a value gone from Planning Center is cleared once someone else holds that field', stored(text, mid) == []
          and stored(text, other_mid) == ['Other'], f'{stored(text, mid)} {stored(text, other_mid)}')
    check('... and the cleared member is reindexed', mid in out['changed'], str(out['changed']))
    out, _ = sync([], [])
    check('a page with no field data at all clears nothing', stored(boxes, mid) == ['Choir'] and stored(text, other_mid) == ['Other']
          and out['report']['customFieldsWritten'] == 0, f"{stored(boxes, mid)} {stored(text, other_mid)} {out['report']['customFieldsWritten']}")

    joined = field('cf-e2e-joined', 'text')
    mapping(9904, joined)
    out, _ = sync([(9902, 'Choir'), (9904, 'Worship'), (9904, 'Choir')])
    check('a text field mapped from several options holds them joined', stored(joined, mid) == ['Choir, Worship']
          and out['report']['customFieldsWritten'] == 1, f"{stored(joined, mid)} {out['report']['customFieldsWritten']}")
    out, _ = sync([(9902, 'Choir'), (9904, 'Choir'), (9904, 'Worship')])
    check('... and the same options in another order change nothing', out['report']['customFieldsWritten'] == 0
          and out['changed'] == [], f"{out['report']['customFieldsWritten']} {out['changed']}")
finally:
    indexed = [r[0] for r in sql(f"SELECT id FROM {t('cwmconnect_details')} WHERE pc_person_id IN ({PC_ID}, {PC_ID + 1})")]
    indexed = [i for i in indexed if link(int(i)) is not None]
    if indexed:
        php(REMOVE, *indexed)
    for ext_id, enabled in plugins:
        sql(f"UPDATE {t('extensions')} SET enabled = {enabled} WHERE extension_id = {ext_id}")
    cleanup()

print(f'{sum(results)} passed, {len(results) - sum(results)} failed')
sys.exit(0 if all(results) else 1)
