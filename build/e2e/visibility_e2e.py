#!/usr/bin/env python3
"""Live check that members choose what the general membership sees.

Ann hides her email, home phone, address and photo; Bob shares her household,
so her phone and address choices cover him too; Cal is an ordinary member in
another household; Lea is church leadership (a group given "See all member
details"); Dee hid herself; Kitzia and Louvain are Ann and Bob's children,
whom only their household and leadership see. Checks the members list and
search, profiles, vCards, the contact form, households, photos, the map feed,
Smart Search, the PDFs and the birthday module from each side, then sets and
clears the choice through My Profile and the admin's edit form.
Usage: visibility_e2e.py <site-id>
"""
import hashlib
import json
import os
import re
import subprocess
import sys
import tempfile
import unicodedata
import urllib.error
import urllib.parse
import urllib.request

here = os.path.dirname(os.path.abspath(__file__))
SITE_ARG = sys.argv[1]
sys.argv = ['smart_search_e2e.py', SITE_ARG]
ns = {'__file__': os.path.join(here, 'smart_search_e2e.py'), '__name__': 'harness'}
exec(open(ns['__file__']).read().split('plugins = sql(')[0], ns)
if ns['props'].get(f'builder.{SITE_ARG}.role', '').strip() != 'test':
    sys.exit(f'{SITE_ARG} is not a test site (builder.{SITE_ARG}.role=test); refusing to run.')
globals().update({k: ns[k] for k in ('sql', 't', 'php', 'link', 'REMOVE', 'admin_login', 'site_login', 'admin_save_user', 'user_id',
                                     'messages', 'form_token', 'PW', 'SITE_ID', 'SITE', 'SITE_DIR', 'ADMIN_USER', 'ADMIN_PASS')})

USERS = ('vz-ann', 'vz-bob', 'vz-cal', 'vz-lea', 'vz-sam')
ALIASES = ('vz-ann', 'vz-bob', 'vz-cal', 'vz-dee', 'vz-sam', 'vz-eve', 'vz-fay', 'vz-gus', 'vz-hal', 'vz-ivy', 'vz-kit', 'vz-lou', 'vz-mo', 'vz-ned', 'vz-pat')
HOUSEHOLDS = ('vz-h1', 'vz-h2', 'vz-h3', 'vz-h4', 'vz-h5', 'vz-h6', 'vz-h7', 'vz-h8', 'vz-h9', 'vz-h10')
EMPTIED_PC, KEPT_PC, NEW_PC, LEFT_PC = 990777, 990778, 990779, 990780
LEAVER_PC = 990881
FINDER = "type = 'plugin' AND ((folder = 'finder' AND element = 'cwmconnect') OR (folder = 'content' AND element = 'finder'))"
SAM_PC = 990888
ANN_EMAIL, ANN_PHONE, ANN_STREET = 'vz-ann-dir@example.com', '555-0142', '42 Quince Lane'
BOB_EMAIL, BOB_PHONE, BOB_STREET = 'vz-bob-dir@example.com', '555-0177', '7 Quince Lane'
LEADERS = 5  # Publisher: given the permission for the test, then taken back
PHOTOS = 'media/com_cwmconnect/photos'
REPORTS = '/administrator/index.php?option=com_cwmconnect&view=reports'
GENERATE = '/administrator/index.php?option=com_cwmconnect&task=reports.generatepdf'
COMPONENT = "element = 'com_cwmconnect' AND type = 'component'"
CHOICE = 'jform[hidden_fields][]'
results = []

SWEEP = r"""
use CWM\Component\Cwmconnect\Administrator\Service\Pc\CachedHouseholdPhotos;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\DatabaseHouseholdRepository;

$households = new DatabaseHouseholdRepository($db, new CachedHouseholdPhotos(JPATH_ROOT . '/media/com_cwmconnect/photos', \CWM\Component\Cwmconnect\Administrator\Service\Pc\PhotoFileNames::forSite('household')));
echo json_encode(['removed' => $households->deleteEmpty()]);
"""

UPSERT = r"""
use CWM\Component\Cwmconnect\Administrator\Service\Pc\DatabaseHouseholdRepository;
use Joomla\CMS\Component\ComponentHelper;

[$script, $kept, $new] = $argv;
$level      = (int) ComponentHelper::getParams('com_cwmconnect')->get('member_access', 2);
$households = new DatabaseHouseholdRepository($db, null, $level);
$households->upsertByPcHouseholdId(['pc_household_id' => (int) $kept, 'name' => 'Kept household']);
$households->upsertByPcHouseholdId(['pc_household_id' => (int) $new, 'name' => 'New household', 'alias' => 'vz-h9']);
echo json_encode(['level' => $level]);
"""

LEAVE = r"""
use CWM\Component\Cwmconnect\Administrator\Service\Pairing\MemberGroupSync;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\CachedHouseholdPhotos;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\Client;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\DatabaseHouseholdRepository;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\DatabaseMemberRepository;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\MemberRepositoryInterface;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\PersonMapper;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\SyncEngine;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\UpsertOutcome;

[$script, $pcId] = $argv;
// Planning Center lists this person in no household at all.
$page = ['data' => [['type' => 'Person', 'id' => $pcId, 'attributes' => ['first_name' => 'Pat', 'last_name' => 'Leaver',
         'membership' => 'Member', 'status' => 'active'], 'relationships' => ['households' => ['data' => []]]]], 'included' => [], 'links' => []];
$client = new class ($page) extends Client {
    public function __construct(private array $page) {}
    public function getJson(string $path, array $query = []): array { return $this->page; }
    public function getJsonAbsolute(string $url): array { return ['data' => [], 'included' => [], 'links' => []]; }
};
// The real repositories, but the member sweep is held back: this run sees one person.
$real = new DatabaseMemberRepository($db, MemberGroupSync::configured($db));
$repo = new class ($real) implements MemberRepositoryInterface {
    public function __construct(private MemberRepositoryInterface $inner) {}
    public function upsertByPcPersonId(array $attrs): UpsertOutcome { return $this->inner->upsertByPcPersonId($attrs); }
    public function deleteMissingPcPersonIds(array $seen): int { return 0; }
    public function findIdByPcPersonId(int $id): ?int { return $this->inner->findIdByPcPersonId($id); }
    public function updateImageByPcPersonId(int $id, string $path, string $hash): void { $this->inner->updateImageByPcPersonId($id, $path, $hash); }
    public function findImageHashByPcPersonId(int $id): ?string { return $this->inner->findImageHashByPcPersonId($id); }
};
$households = new DatabaseHouseholdRepository($db, new CachedHouseholdPhotos(JPATH_ROOT . '/media/com_cwmconnect/photos', \CWM\Component\Cwmconnect\Administrator\Service\Pc\PhotoFileNames::forSite('household')));
$report     = new SyncEngine(client: $client, repository: $repo, mapper: new PersonMapper(), households: $households)->run([], includePhotos: false);
echo json_encode($report->toArray());
"""

SYNC_ONE = r"""
use CWM\Component\Cwmconnect\Administrator\Service\Pairing\MemberGroupSync;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\Client;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\DatabaseMemberRepository;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\MemberRepositoryInterface;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\PersonMapper;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\SyncEngine;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\UpsertOutcome;

[$script, $pcId] = $argv;
$page = ['data' => [['type' => 'Person', 'id' => $pcId, 'attributes' => ['first_name' => 'Sam', 'last_name' => 'Syncedson',
         'membership' => 'Member', 'status' => 'active'], 'relationships' => []]], 'included' => [], 'links' => []];
$client = new class ($page) extends Client {
    public function __construct(private array $page) {}
    public function getJson(string $path, array $query = []): array { return $this->page; }
    public function getJsonAbsolute(string $url): array { return ['data' => [], 'included' => [], 'links' => []]; }
};
// The real repository, but its sweep is held back: this run sees one person.
$real = new DatabaseMemberRepository($db, MemberGroupSync::configured($db));
$repo = new class ($real) implements MemberRepositoryInterface {
    public function __construct(private MemberRepositoryInterface $inner) {}
    public function upsertByPcPersonId(array $attrs): UpsertOutcome { return $this->inner->upsertByPcPersonId($attrs); }
    public function deleteMissingPcPersonIds(array $seen): int { return 0; }
    public function findIdByPcPersonId(int $id): ?int { return $this->inner->findIdByPcPersonId($id); }
    public function updateImageByPcPersonId(int $id, string $path, string $hash): void { $this->inner->updateImageByPcPersonId($id, $path, $hash); }
    public function findImageHashByPcPersonId(int $id): ?string { return $this->inner->findImageHashByPcPersonId($id); }
};
$report = new SyncEngine($client, $repo, new PersonMapper())->run([], includePhotos: false);
echo json_encode($report->toArray());
"""


def check(label, ok, detail=''):
    results.append(ok)
    print(('  PASS ' if ok else '  FAIL ') + label + (f'  [{detail}]' if detail else ''), flush=True)


def ctr(*cmd):
    return subprocess.run(['ddev', 'exec', '--raw', *cmd], cwd=SITE_DIR, capture_output=True, text=True).stdout.strip()


def q(value):
    return "'" + str(value).replace("\\", "\\\\").replace("'", "\\'") + "'"


def member(alias, name, household, uid, email, phone, street, hidden='', display=1, image='', pc='NULL', birthdate=None, anniversary=None, child=0):
    return int(sql(f"INSERT INTO {t('cwmconnect_details')} (name, lname, alias, email_to, telephone, mobile, address, suburb, state, postcode, "
                   f"image, funitid, user_id, pc_person_id, hidden_fields, birthdate, anniversary, is_child, params, sortname1, sortname2, sortname3, created_by_alias, metakey, metadesc, metadata, "
                   f"xreference, lat, lng, attribs, published, access, display_in_directory, created, modified) VALUES ({q(name)}, 'Vizier', {q(alias)}, "
                   f"{q(email)}, {q(phone)}, '555-0199', {q(street)}, 'Zanzibar', 'TN', '37212', {q(image)}, {household}, {uid}, {pc}, {q(hidden)}, {q(birthdate) if birthdate else 'DEFAULT'}, {q(anniversary) if anniversary else 'DEFAULT'}, {child}, '{{}}', "
                   f"'', '', '', '', '', '', '{{}}', '', 36.1, -86.8, '', 1, 2, {display}, UTC_TIMESTAMP(), UTC_TIMESTAMP()); SELECT LAST_INSERT_ID();")[0][0])


def household(alias, name, image=''):
    return int(sql(f"INSERT INTO {t('cwmconnect_familyunit')} (name, alias, description, image, published, metakey, metadesc, metadata, params, "
                   f"checked_out_time, modified, created, publish_up, publish_down) VALUES ({q(name)}, {q(alias)}, '', {q(image)}, 1, '', '', '', '{{}}', "
                   f"UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP(), '2099-01-01 00:00:00'); SELECT LAST_INSERT_ID();")[0][0])


def token(uid, label):
    cleartext = hashlib.sha256(f'{label}-{uid}'.encode()).hexdigest()
    sql(f"INSERT INTO {t('cwmconnect_feed_tokens')} (user_id, token_hash, label, created_at) "
        f"VALUES ({uid}, '{hashlib.sha256(cleartext.encode()).hexdigest()}', {q(label)}, UTC_TIMESTAMP())")
    return cleartext


def stored(mid):
    # Wrapped, or an empty choice would come back as no row at all.
    return sql(f"SELECT CONCAT('[', hidden_fields, ']') FROM {t('cwmconnect_details')} WHERE id = {mid}")[0][0][1:-1]


def page(c, query):
    url = SITE + '/index.php?option=com_cwmconnect&' + query
    if c is None:
        try:
            with urllib.request.urlopen(url, timeout=60) as r:
                return r.status, r.read().decode('utf-8', 'replace')
        except urllib.error.HTTPError as e:
            return e.code, e.read().decode('utf-8', 'replace')
    _, status, body = c.get(url)
    return status, body


def shows_photo(body, mid):
    return re.search(r'<img[^>]+src="[^"]*photo\.serve[^"]*id=' + str(mid) + r'\b', body) is not None


def household_link(hid):
    """How the Households page links to a household's page, SEF or not."""
    return r'(?:/household/' + str(hid) + r'|view=household&amp;id=' + str(hid) + r')"'


def household_item(body, hid):
    """A household's entry on the Households page, or ''."""
    item = re.search(household_link(hid) + r'.*?</li>', body, re.S)
    return item.group(0) if item is not None else ''


def household_photo(body, hid):
    item = re.search(household_link(hid) + r'.*?</li>', body, re.S)
    return item is not None and '<img' in item.group(0)


def served(c, query):
    """The checksum of what a photo link returns, as a client or a guest."""
    op = c.op if c is not None else urllib.request.build_opener()
    try:
        with op.open(urllib.request.Request(SITE + '/index.php?option=com_cwmconnect&' + query), timeout=60) as r:
            return hashlib.md5(r.read()).hexdigest()
    except urllib.error.HTTPError as e:
        return f'HTTP {e.code}'


INDEX = r"""
foreach (array_slice($argv, 1) as $id) {
    $index->memberChanged((int) $id);
}
echo json_encode(['indexed' => count($argv) - 1]);
"""


def indexed(mid):
    """Every term Smart Search holds for a member."""
    return {r[0] for r in sql(f"SELECT t.term FROM {t('finder_links_terms')} lt JOIN {t('finder_terms')} t ON t.term_id = lt.term_id "
                              f"JOIN {t('finder_links')} l ON l.link_id = lt.link_id "
                              f"WHERE l.url LIKE '%option=com_cwmconnect&view=member&id={mid}'")}


def holds(mid, word):
    return any(word in term for term in indexed(mid))


def pdf_of(c):
    """The members PDF a client downloads, as (filename, text)."""
    jar = next(h.cookiejar for h in c.op.handlers if isinstance(h, urllib.request.HTTPCookieProcessor))
    op = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar))
    with op.open(SITE + '/index.php?option=com_cwmconnect&view=members&format=pdf', timeout=180) as r:
        name, body = r.headers.get('Content-Disposition', ''), r.read()
    # A file of its own, so runs on two sites at once can't remove each other's.
    return name, text_of(body)


def text_of(body):
    """The words of a PDF, with its ligatures ("ﬀ") spelt out."""
    with tempfile.NamedTemporaryFile(suffix='.pdf', delete=False) as fh:
        fh.write(body)
        path = fh.name
    text = subprocess.run(['pdftotext', '-layout', path, '-'], capture_output=True, text=True).stdout
    os.remove(path)
    return ' '.join(unicodedata.normalize('NFKC', text).split())


def print_of(c, staff):
    """The administrator's printed directory, as text: the staff copy, or the one for members."""
    _, _, body = c.get(SITE + REPORTS)
    pairs = [('report', 'directory'), (form_token(body), '1')] + ([('include_hidden', '1')] if staff else [])
    jar = next(h.cookiejar for h in c.op.handlers if isinstance(h, urllib.request.HTTPCookieProcessor))
    op = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar))
    with op.open(urllib.request.Request(SITE + GENERATE, data=urllib.parse.urlencode(pairs).encode()), timeout=180) as r:
        return text_of(r.read())


def params(change):
    sql(f"UPDATE {t('extensions')} SET params = JSON_SET(IF(JSON_VALID(params), params, '{{}}'), {change}) WHERE {COMPONENT}")


def cleanup():
    ids = [r[0] for r in sql(f"SELECT id FROM {t('cwmconnect_details')} WHERE alias IN {ALIASES} OR pc_person_id IN ({SAM_PC}, {LEAVER_PC})")]
    ids = [i for i in ids if link(int(i)) is not None]
    if ids:
        php(REMOVE, *ids)
    names = '(' + ', '.join(q(u) for u in USERS) + ')'
    sql(f"DELETE f FROM {t('cwmconnect_feed_tokens')} f JOIN {t('users')} u ON u.id = f.user_id WHERE u.username IN {names}; "
        f"DELETE m FROM {t('user_usergroup_map')} m JOIN {t('users')} u ON u.id = m.user_id WHERE u.username IN {names}; "
        f"DELETE v FROM {t('cwmconnect_verified_emails')} v JOIN {t('users')} u ON u.id = v.user_id WHERE u.username IN {names}; "
        f"DELETE FROM {t('users')} WHERE username IN {names}; "
        f"DELETE FROM {t('cwmconnect_details')} WHERE alias IN {ALIASES} OR pc_person_id IN ({SAM_PC}, {LEAVER_PC}); "
        f"DELETE FROM {t('cwmconnect_familyunit')} WHERE alias IN {HOUSEHOLDS}; "
        f"DELETE m, mm FROM {t('modules')} m LEFT JOIN {t('modules_menu')} mm ON mm.moduleid = m.id WHERE m.title = 'VZ birthdays'")
    ctr('bash', '-c', f'rm -rf images/vz {PHOTOS}/households/vz-family.jpg {PHOTOS}/households/{EMPTIED_PC}.jpg '
                      f'{PHOTOS}/households/web/{EMPTIED_PC}-* {PHOTOS}/thumb/hhn-{EMPTIED_PC}.jpg')


original_params = sql(f"SELECT params FROM {t('extensions')} WHERE {COMPONENT}")[0][0]
original_rules = sql(f"SELECT rules FROM {t('assets')} WHERE name = 'com_cwmconnect'")[0][0]
had_households = ctr('bash', '-c', f'test -d {PHOTOS}/households && echo yes') == 'yes'
plugins = sql(f"SELECT extension_id, enabled FROM {t('extensions')} WHERE {FINDER}")
month = ctr('date', '+%m')
cleanup()
try:
    print(f'== {SITE_ID}: setting up Ann, Bob, Cal, Lea and Dee')
    admin = admin_login()
    for name in USERS:
        admin_save_user(admin, 0, name=name, username=name, email=f'{name}@example.com', password=PW, password2=PW)
    uid = {name: int(user_id(name)) for name in USERS}
    sql(f"INSERT INTO {t('user_usergroup_map')} (user_id, group_id) VALUES ({uid['vz-lea']}, {LEADERS})")
    sql(f"UPDATE {t('assets')} SET rules = JSON_SET(rules, '$.\"cwmconnect.directory.full\"', JSON_OBJECT('{LEADERS}', 1), '$.\"cwmconnect.directory.map\"', JSON_OBJECT('2', 1)) WHERE name = 'com_cwmconnect'")
    params("'$.allow_vcard', '1', '$.show_email_form', '1', '$.pdf_page_size', 'letter'")
    ctr('mkdir', '-p', 'images/vz', f'{PHOTOS}/households')
    ctr('php', '-r', '$i = imagecreatetruecolor(400, 400); imagefill($i, 0, 0, imagecolorallocate($i, 90, 40, 160)); '
                     f'imagejpeg($i, "images/vz/ann.jpg"); imagejpeg($i, "{PHOTOS}/households/vz-family.jpg"); '
                     '$k = imagecreatetruecolor(400, 400); imagefill($k, 0, 0, imagecolorallocate($k, 30, 150, 90)); imagejpeg($k, "images/vz/lou.jpg");')
    h1, h2 = household('vz-h1', 'Vizier household', 'vz-family.jpg'), household('vz-h2', 'Other household')
    ann = member('vz-ann', 'Ann Vizier', h1, uid['vz-ann'], ANN_EMAIL, ANN_PHONE, ANN_STREET, 'email,phone,address,photo', image='images/vz/ann.jpg')
    bob = member('vz-bob', 'Bob Vizier', h1, uid['vz-bob'], BOB_EMAIL, BOB_PHONE, BOB_STREET)
    cal = member('vz-cal', 'Cal Other', h2, uid['vz-cal'], 'vz-cal-dir@example.com', '555-0155', '1 Elm St')
    dee = member('vz-dee', 'Deirdra Hidden', 0, 'NULL', 'vz-dee-dir@example.com', '555-0166', '2 Elm St', display=0)
    sam = member('vz-sam', 'Sam Synced', 0, uid['vz-sam'], 'vz-sam-dir@example.com', '555-0133', '3 Elm St', 'email,mobile', pc=SAM_PC)
    day = lambda d: f'1980-{month}-{d:02d}'
    sql(f"UPDATE {t('cwmconnect_details')} SET birthdate = '{day(9)}' WHERE id = {dee}")
    member('vz-eve', 'Eve Birthday', 0, 'NULL', 'vz-eve@example.com', '', '4 Elm St', 'birthdate', birthdate=day(5))
    member('vz-fay', 'Fay Shown', 0, 'NULL', 'vz-fay@example.com', '', '5 Elm St', birthdate=day(6))
    h3, h4 = household('vz-h3', 'Grove household'), household('vz-h4', 'Ivy household')
    member('vz-gus', 'Gus Grove', h3, 'NULL', 'vz-gus@example.com', '', '6 Elm St', 'anniversary', anniversary=f'2001-{month}-07')
    member('vz-hal', 'Hal Grove', h3, 'NULL', 'vz-hal@example.com', '', '6 Elm St', anniversary=f'2001-{month}-07')
    member('vz-ivy', 'Ivy Open', h4, 'NULL', 'vz-ivy@example.com', '', '8 Elm St', anniversary=f'2002-{month}-08')
    member('vz-kit', 'Kitzia Vizier', h1, 'NULL', '', '', ANN_STREET, display=0, child=1)
    lou = member('vz-lou', 'Louvain Vizier', h1, 'NULL', '', '', ANN_STREET, image='images/vz/lou.jpg', birthdate=day(10), child=1)
    h5 = household('vz-h5', 'Hollow household')
    member('vz-mo', 'Moira Hollow', h5, 'NULL', 'vz-mo@example.com', '', '9 Elm St', display=0)
    mod = int(sql(f"INSERT INTO {t('modules')} (title, note, content, ordering, position, published, module, access, showtitle, params, client_id, language) "
                  f"VALUES ('VZ birthdays', '', '', 1, 'sidebar-right', 1, 'mod_birthdayanniversary', 1, 1, '{{\"month\":\"\",\"catid\":\"0\"}}', 0, '*'); "
                  f"SELECT LAST_INSERT_ID();")[0][0])
    sql(f"INSERT INTO {t('modules_menu')} (moduleid, menuid) VALUES ({mod}, 0)")
    sql(f"UPDATE {t('extensions')} SET enabled = 1 WHERE {FINDER}")
    php(INDEX, ann, bob, cal, lou)
    who = {name: site_login(name, PW) for name in USERS}
    feed = {name: token(uid[name], name) for name in ('vz-cal', 'vz-lea')}

    print("== Cal, an ordinary member, sees only what Ann shows")
    _, body = page(who['vz-cal'], f'view=profile&id={ann}')
    check("Ann's profile shows none of her hidden details", 'Ann Vizier' in body and not any(s in body for s in (ANN_EMAIL, ANN_PHONE, ANN_STREET))
          and not shows_photo(body, ann), str([s for s in (ANN_EMAIL, ANN_PHONE, ANN_STREET) if s in body]))
    check('... and offers no contact form', 'profile.submit' not in body)
    _, body = page(who['vz-cal'], f'view=profile&id={bob}')
    check("Bob's profile hides the phone and address his household shares, not his email",
          BOB_EMAIL in body and BOB_PHONE not in body and BOB_STREET not in body, str([s for s in (BOB_EMAIL, BOB_PHONE, BOB_STREET) if s in body]))
    _, body = page(who['vz-cal'], f'view=profile&format=vcf&id={ann}')
    check("Ann's vCard has none of them either", 'Ann Vizier' in body and not re.search(r'^(EMAIL|TEL;TYPE=VOICE|ADR)', body, re.M), body[:200])
    _, body = page(who['vz-cal'], 'view=members&per_page=0&filter_search=' + urllib.parse.quote(ANN_EMAIL))
    check("searching for Ann's email doesn't find her", 'Ann Vizier' not in body)
    _, body = page(who['vz-cal'], 'view=members&per_page=0&filter_search=' + urllib.parse.quote(BOB_EMAIL))
    check("... while searching for Bob's does find him", 'Bob Vizier' in body)
    _, body = page(who['vz-cal'], 'view=myprofile')
    _, status, body = who['vz-cal'].post(SITE + f'/index.php?option=com_cwmconnect&task=profile.submit&id={ann}',
                                         [('jform[cwmconnect_name]', 'Cal'), ('jform[cwmconnect_email]', 'vz-cal@example.com'),
                                          ('jform[cwmconnect_subject]', 'Hello'), ('jform[cwmconnect_message]', 'Hello Ann'), (form_token(body), '1')])
    check("a message posted to Ann's contact form is refused", any("can't be contacted" in m for m in messages(body)), str(messages(body)))
    _, body = page(who['vz-cal'], 'view=households&limit=100')
    check("the Vizier household's photo is left out, since Ann hides hers", not household_photo(body, h1) and household_item(body, h1) != '')
    check('... and it counts the two adults he finds there, not their children', '2 members' in household_item(body, h1),
          re.sub(r'\s+', ' ', re.sub(r'<[^>]+>', ' ', household_item(body, h1))).strip())
    check("the Hollow household, whose only member hid herself, isn't listed at all", household_item(body, h5) == '' and not re.search(household_link(h5), body)
          and 'Hollow household' not in body)
    status, body = page(who['vz-cal'], f'view=profile&id={dee}')
    check("Dee, who hid herself, can't be opened", status == 404, f'HTTP {status}')
    _, body = page(who['vz-cal'], 'view=members&per_page=0&filter_search=')
    check('... nor is she on the list', 'Deirdra Hidden' not in body and 'Ann Vizier' in body)
    status, _ = page(who['vz-cal'], f'view=profile&id={lou}')
    check("Louvain, a child in another household, can't be opened", status == 404, f'HTTP {status}')
    status, _ = page(who['vz-cal'], f'view=profile&format=vcf&id={lou}')
    check('... nor her vCard', status == 404, f'HTTP {status}')
    _, body = page(None, f'view=members&format=kml&token={feed["vz-cal"]}')
    check("Cal's map feed has his own pin, but none for Ann or Bob, whose shared address is hidden",
          'Cal Other' in body and 'Ann Vizier' not in body and 'Bob Vizier' not in body, body[:120])
    check('... and none of their hidden details', not any(s in body for s in (ANN_EMAIL, ANN_PHONE, ANN_STREET, BOB_PHONE, BOB_STREET)),
          str([s for s in (ANN_EMAIL, ANN_PHONE, ANN_STREET, BOB_PHONE, BOB_STREET) if s in body]))

    print('== Lea, church leadership, sees everything')
    _, body = page(who['vz-lea'], f'view=profile&id={ann}')
    check("Ann's profile shows all her details and photo", all(s in body for s in (ANN_EMAIL, ANN_PHONE, ANN_STREET)) and shows_photo(body, ann),
          str([s for s in (ANN_EMAIL, ANN_PHONE, ANN_STREET) if s not in body]))
    _, body = page(who['vz-lea'], f'view=profile&format=vcf&id={ann}')
    check("... and so does her vCard", all(re.search(p, body, re.M) for p in (r'^EMAIL', r'^TEL;TYPE=VOICE', r'^ADR')), body[:200])
    _, body = page(who['vz-lea'], 'view=members&per_page=0&filter_search=' + urllib.parse.quote(ANN_EMAIL))
    check("searching for Ann's email finds her", 'Ann Vizier' in body)
    _, body = page(who['vz-lea'], 'view=households&limit=100')
    check("the Vizier household's photo is there", household_photo(body, h1))
    check('... and so is the Hollow household, with Moira, who hid herself', '1 member' in household_item(body, h5))
    status, body = page(who['vz-lea'], f'view=profile&id={dee}')
    check('Dee, who hid herself, opens', status == 200 and 'Deirdra Hidden' in body, f'HTTP {status}')
    status, body = page(who['vz-lea'], f'view=profile&id={lou}')
    check('so does Louvain, a child', status == 200 and 'Louvain Vizier' in body, f'HTTP {status}')
    _, body = page(who['vz-lea'], 'view=members&per_page=0&filter_search=')
    check('... and is on the list', 'Deirdra Hidden' in body)
    _, body = page(None, f'view=members&format=kml&token={feed["vz-lea"]}')
    check("Lea's map feed has Ann, with her details", 'Ann Vizier' in body and ANN_EMAIL in body and ANN_PHONE in body)

    print("== photo links follow the choice too")
    ann_photo = ctr('md5sum', 'images/vz/ann.jpg').split()[0]
    family_photo = ctr('md5sum', f'{PHOTOS}/households/vz-family.jpg').split()[0]
    check("Cal asking for Ann's photo directly gets the placeholder", served(who['vz-cal'], f'task=photo.serve&id={ann}') != ann_photo)
    check('... so does his map feed\'s token', served(None, f'task=photo.serve&id={ann}&token={feed["vz-cal"]}') != ann_photo)
    check("... and asking for the Vizier household's photo gets the placeholder", served(who['vz-cal'], f'task=photo.servehousehold&id={h1}') != family_photo)
    check("Lea gets Ann's photo, by her session and by her token", served(who['vz-lea'], f'task=photo.serve&id={ann}') == ann_photo
          and served(None, f'task=photo.serve&id={ann}&token={feed["vz-lea"]}') == ann_photo)
    check("... and the household's", served(who['vz-lea'], f'task=photo.servehousehold&id={h1}') == family_photo)
    check('Ann gets her own', served(who['vz-ann'], f'task=photo.serve&id={ann}') == ann_photo)
    lou_photo = ctr('md5sum', 'images/vz/lou.jpg').split()[0]
    check("Cal asking for Louvain's photo directly gets the placeholder, by his session and by his token",
          served(who['vz-cal'], f'task=photo.serve&id={lou}') != lou_photo and served(None, f'task=photo.serve&id={lou}&token={feed["vz-cal"]}') != lou_photo)
    check('Bob, her household, and Lea get it', served(who['vz-bob'], f'task=photo.serve&id={lou}') == lou_photo
          and served(who['vz-lea'], f'task=photo.serve&id={lou}') == lou_photo)

    print('== Ann and her household see all of her')
    for name in ('vz-ann', 'vz-bob'):
        _, body = page(who[name], f'view=profile&id={ann}')
        check(f"{name[3:].title()} sees Ann's hidden details", all(s in body for s in (ANN_EMAIL, ANN_PHONE, ANN_STREET)),
              str([s for s in (ANN_EMAIL, ANN_PHONE, ANN_STREET) if s not in body]))
    status, body = page(who['vz-bob'], f'view=profile&id={lou}')
    check('Bob opens Louvain, his child', status == 200 and 'Louvain Vizier' in body, f'HTTP {status}')

    print("== the site's Super User sees everything too")
    _, body = page(site_login(ADMIN_USER, ADMIN_PASS), f'view=profile&id={ann}')
    check("Ann's hidden details", all(s in body for s in (ANN_EMAIL, ANN_PHONE, ANN_STREET)), str([s for s in (ANN_EMAIL, ANN_PHONE, ANN_STREET) if s not in body]))

    print('== Sam, synced from Planning Center, keeps his choice')
    out, _ = php(SYNC_ONE, SAM_PC)
    name = sql(f"SELECT name FROM {t('cwmconnect_details')} WHERE id = {sam}")[0][0]
    check('a sync updates him and leaves his choice alone', name == 'Sam Syncedson' and stored(sam) == 'email,mobile' and out['errorCount'] == 0,
          f"name {name!r}, choice {stored(sam)!r}, errors {out['errors']}")
    form = who['vz-sam'].form(SITE + '/index.php?option=com_cwmconnect&view=myprofile', lambda f: 'myprofile.save' in f.action)
    ticked = sorted(v for n, v in form.fields if n == CHOICE)
    form.fields = [f for f in form.fields if f[0] != CHOICE] + [[CHOICE, 'address']]
    _, _, body = who['vz-sam'].submit(form)
    check('My Profile shows his choice and changes it, though his synced fields are locked', ticked == ['email', 'mobile'] and stored(sam) == 'address',
          f"ticked {ticked}, now {stored(sam)!r} {messages(body)}")
    f = admin.form(SITE + f'/administrator/index.php?option=com_cwmconnect&task=member.edit&id={sam}', lambda f: f.attrs.get('name') == 'adminForm')
    f.fields = [x for x in f.fields if x[0] != CHOICE]
    f.set('task', 'member.save')
    _, _, body = admin.submit(f)
    check('... and so does his edit form', stored(sam) == '', f"{stored(sam)!r} {messages(body)}")

    print('== Smart Search holds nothing a member keeps from the general membership')
    check("Ann is in the index, without her hidden email, phone or address", holds(ann, 'vizier') and not holds(ann, 'ann-dir')
          and not holds(ann, '0142') and not holds(ann, 'quince'), str(sorted(x for x in indexed(ann) if 'quince' in x or 'ann-dir' in x or '0142' in x)))
    check("... and Bob's entry leaves out the phone and address his household shares, not his email", holds(bob, 'bob-dir')
          and not holds(bob, '0177') and not holds(bob, 'quince'), str(sorted(x for x in indexed(bob) if 'quince' in x or '0177' in x)))
    check('Louvain, a child, has no entry at all', indexed(lou) == set(), str(sorted(indexed(lou))))

    print("== the members PDF")
    name, text = pdf_of(who['vz-cal'])
    check("Cal's PDF is an ordinary copy, without anyone's hidden details", 'staff' not in name and 'STAFF COPY' not in text
          and not any(x in text for x in (ANN_EMAIL, ANN_PHONE, ANN_STREET)), name)
    # The cover carries no footer, so numbering shows from the first page after it.
    check('... and its pages say it is for member use only, and number themselves', 'For member use only' in text and re.search(r'Page \d', text) is not None)
    check('... nor the adult who hid herself, nor the Viziers\' children', not any(x in text for x in ('Kitzia', 'Deirdra Hidden', 'Louvain')),
          str([x for x in ('Kitzia', 'Deirdra Hidden', 'Louvain') if x in text]))
    name, text = pdf_of(who['vz-bob'])
    # Every member is given the one members copy, as the general membership
    # sees it: children are in the staff copy only, even a member's own.
    check("Bob's PDF is the members copy, without children, his own included", not any(x in text for x in ('Kitzia', 'Louvain'))
          and 'staff' not in name, str([x for x in ('Kitzia', 'Louvain') if x in text]))
    name, text = pdf_of(who['vz-lea'])
    check("Lea's PDF says STAFF COPY, by name and on its pages", 'staff-copy' in name and 'STAFF COPY' in text, name)
    check('... and that it is for church staff only', 'For church staff only' in text and 'For member use only' not in text)
    check('... and has everyone, hidden details included', all(x in text for x in (ANN_PHONE, 'Kitzia', 'Deirdra Hidden', 'Louvain')),
          str([x for x in (ANN_PHONE, 'Kitzia', 'Deirdra Hidden', 'Louvain') if x not in text]))

    print("== birthdays and anniversaries at the back of the PDF")
    _, text = pdf_of(who['vz-cal'])
    check('they are off until the church turns them on', 'Birthdays' not in text and 'Anniversaries' not in text)
    params("'$.pdf_birthdays', '1', '$.pdf_anniversaries', '1'")

    def back(c):
        """The birthday and anniversary pages of a member's PDF, each as text."""
        _, text = pdf_of(c)
        b, a, i = text.rfind('Birthdays'), text.rfind('Anniversaries'), text.rfind('Index of Names')
        return text[b:a], text[a:i if i > a else len(text)]

    births, weddings = back(who['vz-cal'])
    check("Cal's copy lists the birthdays nobody hid", 'Fay Shown' in births, births[:200])
    check('... but not a hidden birthday, one who hid themselves, or a child outside his household',
          not any(x in births for x in ('Eve Birthday', 'Deirdra', 'Louvain')), str([x for x in ('Eve Birthday', 'Deirdra', 'Louvain') if x in births]))
    check('... and the anniversaries, without the one a household hid', 'Ivy Open' in weddings and 'Grove' not in weddings, weddings[:200])
    check('... and never a year', '1980' not in births and not re.search(r'\b20(01|02)\b', weddings))
    births, _ = back(who['vz-bob'])
    check("Bob's copy, the members copy, has no child's birthday, his own included", 'Louvain' not in births and 'Eve Birthday' not in births)
    births, weddings = back(who['vz-lea'])
    check("Lea's staff copy has every birthday and anniversary",
          all(x in births for x in ('Fay Shown', 'Eve Birthday', 'Deirdra', 'Louvain')) and 'Gus Grove & Hal Grove' in weddings,
          str([x for x in ('Fay Shown', 'Eve Birthday', 'Deirdra', 'Louvain') if x not in births]) + ' ' + weddings[:160])
    params("'$.pdf_birthdays', '0', '$.pdf_anniversaries', '0'")

    print("== the birthday and anniversary module")
    _, _, body = who['vz-cal'].get(SITE + '/index.php')
    check("Cal sees the birthdays and anniversaries nobody hid", 'Fay Shown' in body and 'Ivy household' in body)
    check('... but not a hidden birthday, one who hid themselves, or a household\'s hidden anniversary',
          not any(x in body for x in ('Eve Birthday', 'Deirdra Hidden', 'Grove household')),
          str([x for x in ('Eve Birthday', 'Deirdra Hidden', 'Grove household') if x in body]))
    _, _, body = who['vz-lea'].get(SITE + '/index.php')
    check('Lea sees them all', all(x in body for x in ('Fay Shown', 'Eve Birthday', 'Deirdra Hidden', 'Grove household', 'Ivy household')),
          str([x for x in ('Fay Shown', 'Eve Birthday', 'Deirdra Hidden', 'Grove household', 'Ivy household') if x not in body]))
    check("... except a child's: children's birthdays are left out for everyone", 'Louvain' not in body)
    _, _, body = who['vz-bob'].get(SITE + '/index.php')
    check('... even for their own household', 'Fay Shown' in body and 'Louvain' not in body)

    print("== the administrator's printed directory")
    text = print_of(admin, staff=False)
    check('the copy for members leaves out the children and the adult who hid herself, as Cal\'s PDF does',
          'VIZIER, Ann' in text and not any(x in text for x in ('Kitzia', 'Louvain', 'Deirdra Hidden')),
          str([x for x in ('Kitzia', 'Louvain', 'Deirdra Hidden') if x in text]))
    check("... and none of the details Ann or her household hide", not any(x in text for x in (ANN_PHONE, ANN_STREET, 'vz-ann-', BOB_PHONE, BOB_STREET)),
          str([x for x in (ANN_PHONE, ANN_STREET, 'vz-ann-', BOB_PHONE, BOB_STREET) if x in text]))
    check('... and says on every page that it is for member use only, when it was printed, and how many it lists',
          'For member use only' in text and 'Printed ' in text and 'Page 1' in text and re.search(r'\b\d+ members?\b', text) is not None
          and 'STAFF COPY' not in text, text[:160])
    text = print_of(admin, staff=True)
    check('the staff copy has them all, with the details they hide', all(x in text for x in ('Kitzia', 'Louvain', 'Deirdra Hidden', ANN_PHONE, BOB_PHONE)),
          str([x for x in ('Kitzia', 'Louvain', 'Deirdra Hidden', ANN_PHONE, BOB_PHONE) if x not in text]))
    check('... and says it is a staff copy, for church staff only', 'STAFF COPY' in text and 'For church staff only' in text
          and '{STAFF COPY}' not in text)

    print('== the sync deletes the Planning Center households it left empty')
    h6, h7, h8 = household('vz-h6', 'Emptied household', f'{EMPTIED_PC}.jpg'), household('vz-h7', 'Kept household'), household('vz-h8', 'Hand-made household')
    sql(f"UPDATE {t('cwmconnect_familyunit')} SET pc_household_id = {EMPTIED_PC} WHERE id = {h6}; "
        f"UPDATE {t('cwmconnect_familyunit')} SET pc_household_id = {KEPT_PC} WHERE id = {h7}")
    ned = member('vz-ned', 'Ned Kept', h7, 'NULL', 'vz-ned@example.com', '', '10 Elm St')
    sql(f"UPDATE {t('cwmconnect_details')} SET published = 0 WHERE id = {ned}")
    files = (f'{PHOTOS}/households/{EMPTIED_PC}.jpg', f'{PHOTOS}/households/web/{EMPTIED_PC}-thumb.webp', f'{PHOTOS}/thumb/hhn-{EMPTIED_PC}.jpg')
    ctr('mkdir', '-p', f'{PHOTOS}/households/web', f'{PHOTOS}/thumb')
    ctr('touch', *files)
    out, _ = php(SWEEP)
    left = {r[0] for r in sql(f"SELECT alias FROM {t('cwmconnect_familyunit')} WHERE id IN ({h6}, {h7}, {h8})")}
    check('the household nobody is in any more goes', 'vz-h6' not in left and out['removed'] >= 1, f"{sorted(left)}, removed {out['removed']}")
    check('... with its family photo, the photo\'s web copies and its print thumbnail',
          ctr('bash', '-c', 'ls ' + ' '.join(files) + ' 2>/dev/null') == '', ctr('bash', '-c', 'ls ' + ' '.join(files) + ' 2>/dev/null'))
    check('a household whose one member is unpublished stays, as does one an administrator added by hand', {'vz-h7', 'vz-h8'} <= left, str(sorted(left)))

    print('== a member Planning Center lists in no household leaves theirs')
    h10 = household('vz-h10', 'Left household')
    sql(f"UPDATE {t('cwmconnect_familyunit')} SET pc_household_id = {LEFT_PC} WHERE id = {h10}")
    pat = member('vz-pat', 'Pat Leaver', h10, 'NULL', 'vz-pat@example.com', '', '11 Elm St', pc=LEAVER_PC)
    out, _ = php(LEAVE, LEAVER_PC)
    funit = sql(f"SELECT funitid FROM {t('cwmconnect_details')} WHERE id = {pat}")[0][0]
    check('a sync that finds them in no household takes them out of theirs', funit == '0' and out['errorCount'] == 0,
          f"funitid {funit}, errors {out['errors']}")
    check('... and deletes the household they left empty', not sql(f"SELECT id FROM {t('cwmconnect_familyunit')} WHERE id = {h10}")
          and out['householdsRemoved'] >= 1, f"removed {out['householdsRemoved']}")

    print('== households get the member view level, not Public')
    out, _ = php(UPSERT, KEPT_PC, NEW_PC)
    levels = dict(sql(f"SELECT pc_household_id, access FROM {t('cwmconnect_familyunit')} WHERE pc_household_id IN ({KEPT_PC}, {NEW_PC})"))
    check('the sync gives a household it makes the member view level, and moves one it already had to it',
          levels.get(str(NEW_PC)) == str(out['level']) and levels.get(str(KEPT_PC)) == str(out['level']), f"{levels}, level {out['level']}")
    f = admin.form(SITE + '/administrator/index.php?option=com_cwmconnect&task=familyunit.add', lambda f: f.attrs.get('name') == 'adminForm')
    check('a household added by hand starts at it too', f.get('jform[access]') == str(out['level']), f"{f.get('jform[access]')!r}")

    print('== the vCard option is respected')
    params("'$.allow_vcard', '0'")
    status, _ = page(who['vz-lea'], f'view=profile&format=vcf&id={ann}')
    check('with vCards off, asking for one directly is refused', status == 404, f'HTTP {status}')
    params("'$.allow_vcard', '1'")

    print('== Ann changes her choice in My Profile')
    form = who['vz-ann'].form(SITE + '/index.php?option=com_cwmconnect&view=myprofile', lambda f: 'myprofile.save' in f.action)
    ticked = sorted(v for n, v in form.fields if n == CHOICE)
    check('her current choice is ticked', ticked == ['address', 'email', 'phone', 'photo'], str(ticked))
    _, status, body = who['vz-ann'].submit(form)
    check('saving My Profile as a browser sends it keeps her choice', stored(ann) == 'email,phone,address,photo', f"{stored(ann)!r} {messages(body)}")
    form = who['vz-ann'].form(SITE + '/index.php?option=com_cwmconnect&view=myprofile', lambda f: 'myprofile.save' in f.action)
    form.fields = [f for f in form.fields if f[0] != CHOICE]
    _, status, body = who['vz-ann'].submit(form)
    check('unticking every box clears it', stored(ann) == '', f"{stored(ann)!r} {messages(body)}")
    _, body = page(who['vz-cal'], f'view=profile&id={ann}')
    check('... and Cal sees her details again', all(s in body for s in (ANN_EMAIL, ANN_PHONE, ANN_STREET)) and shows_photo(body, ann))
    check('... Smart Search re-indexes her, and her household with her', holds(ann, 'ann-dir') and holds(ann, 'quince') and holds(bob, 'quince'),
          f"ann {holds(ann, 'ann-dir')}/{holds(ann, 'quince')}, bob {holds(bob, 'quince')}")
    form = who['vz-ann'].form(SITE + '/index.php?option=com_cwmconnect&view=myprofile', lambda f: 'myprofile.save' in f.action)
    form.fields += [[CHOICE, 'mobile'], [CHOICE, 'email']]
    who['vz-ann'].submit(form)
    check('ticking two hides those two, stored in a fixed order', stored(ann) == 'email,mobile', repr(stored(ann)))

    form = who['vz-ann'].form(SITE + '/index.php?option=com_cwmconnect&view=myprofile', lambda f: 'myprofile.save' in f.action)
    shown = form.get('jform[display_in_directory]')
    form.set('jform[display_in_directory]', '0')
    who['vz-ann'].submit(form)
    hidden = sql(f"SELECT display_in_directory FROM {t('cwmconnect_details')} WHERE id = {ann}")[0][0]
    check('"Show me in the directory" is part of the form, and turning it off is saved', shown == '1' and hidden == '0', f'shown {shown}, now {hidden}')
    sql(f"UPDATE {t('cwmconnect_details')} SET display_in_directory = 1 WHERE id = {ann}")

    print("== an admin changes it on the member's edit form")
    f = admin.form(SITE + f'/administrator/index.php?option=com_cwmconnect&task=member.edit&id={ann}', lambda f: f.attrs.get('name') == 'adminForm')
    ticked = sorted(v for n, v in f.fields if n == CHOICE)
    check('the edit form shows her choice', ticked == ['email', 'mobile'], str(ticked))
    f.fields = [x for x in f.fields if x[0] != CHOICE] + [[CHOICE, 'birthdate'], [CHOICE, 'address'], [CHOICE, 'not-a-detail']]
    f.set('task', 'member.save')
    _, _, body = admin.submit(f)
    check('saving two boxes stores just those, ignoring anything else posted', stored(ann) == 'address,birthdate', f"{stored(ann)!r} {messages(body)}")
    f = admin.form(SITE + f'/administrator/index.php?option=com_cwmconnect&task=member.edit&id={ann}', lambda f: f.attrs.get('name') == 'adminForm')
    f.fields = [x for x in f.fields if x[0] != CHOICE]
    f.set('task', 'member.save')
    _, _, body = admin.submit(f)
    check('unticking both clears it', stored(ann) == '', f"{stored(ann)!r} {messages(body)}")
finally:
    sql(f"UPDATE {t('extensions')} SET params = {q(original_params)} WHERE {COMPONENT}")
    sql(f"UPDATE {t('assets')} SET rules = {q(original_rules)} WHERE name = 'com_cwmconnect'")
    cleanup()
    for ext_id, enabled in plugins:
        sql(f"UPDATE {t('extensions')} SET enabled = {enabled} WHERE extension_id = {ext_id}")
    if not had_households:
        ctr('rm', '-rf', f'{PHOTOS}/households')

print(f'{sum(results)} passed, {len(results) - sum(results)} failed')
sys.exit(0 if all(results) else 1)
