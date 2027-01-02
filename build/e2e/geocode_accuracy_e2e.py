#!/usr/bin/env python3
"""Live check of how map pins are found, kept and dropped.

No real geocoder is called. The update model is given a stand-in geocoder:
a street address gets a street pin, a PO box a rough town pin, a neighbour at
the same address is filled in with the same pin, and a household member with
no address of their own gets the household's pin, except one whose pin was
set by hand. The ZIP code reaches the geocoder.

Saving through the admin form (with Google chosen and no key, so any lookup
fails at once): an unchanged address keeps its pin without a lookup, typed
coordinates are kept as set by hand, and a new address drops the old pin.
A Planning Center sync that changes an address drops the old pin and its
failed lookup; one that doesn't keeps both. Rows are made at run time and
removed at the end.
Usage: geocode_accuracy_e2e.py <site-id>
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
globals().update({k: ns[k] for k in ('sql', 't', 'php', 'admin_login', 'messages', 'SITE', 'SITE_ID')})

TAG = 'geoacc'
HOUSE, PO_HOUSE = 990501, 990502
PC_ID = 990601
results = []

FAKE = r"""
use CWM\Component\Cwmconnect\Administrator\Model\GeoupdateModel;
use CWM\Component\Cwmconnect\Administrator\Service\Geocode\AddressNormalizer;
use CWM\Component\Cwmconnect\Administrator\Service\Geocode\GeocodeResult;
use CWM\Component\Cwmconnect\Administrator\Service\Geocode\GeocoderInterface;
// Stands in for the provider: a street gets a street pin, a PO box the town.
$fake = new class implements GeocoderInterface {
    public array $calls = [];
    public function geocode(string $street, string $city, string $state, string $country, string $postcode = ''): GeocodeResult {
        $this->calls[] = ['street' => $street, 'postcode' => $postcode];
        return AddressNormalizer::cleanStreet($street) !== ''
            ? GeocodeResult::found(36.271, -87.061)
            : GeocodeResult::found(36.3, -87.1, GeocodeResult::ROUGH);
    }
    public static function composeAddress(string $street, string $city, string $state, string $country, string $postcode = ''): string { return ''; }
};
$model = new GeoupdateModel(['ignore_request' => true]);
$model->setDatabase($db);
$model->setGeocoder($fake);
foreach (array_slice($argv, 1) as $id) {
    $model->run(true, (int) $id);
}
echo json_encode(['calls' => $fake->calls, 'moved' => $model->propagateHouseholdCoordinates()]);
"""

SYNC = r"""
use CWM\Component\Cwmconnect\Administrator\Service\Pc\DatabaseMemberRepository;
use CWM\Component\Cwmconnect\Administrator\Service\Pairing\MemberGroupSync;
[$script, $pc, $street] = $argv;
$outcome = new DatabaseMemberRepository($db, MemberGroupSync::configured($db), null, $index)->upsertByPcPersonId([
    'pc_person_id' => (int) $pc, 'address' => $street, 'suburb' => 'Sampletown', 'state' => 'TN', 'postcode' => '37015', 'country' => 'US',
]);
echo json_encode(['outcome' => $outcome->name]);
"""


def check(label, ok, detail=''):
    results.append(ok)
    print(('  PASS ' if ok else '  FAIL ') + label + (f'  [{detail}]' if detail and not ok else ''), flush=True)


def lit(value):
    return "'" + str(value).replace('\\', '\\\\').replace("'", "''") + "'"


def member(key, address, funit=0, lat=0, lng=0, source='', pc='NULL'):
    alias = f'{TAG}-{key}'
    return int(sql(
        f"INSERT INTO {t('cwmconnect_details')} (name, lname, alias, email_to, telephone, address, suburb, state, postcode, country, funitid, "
        f"params, sortname1, sortname2, sortname3, created_by_alias, metakey, metadesc, metadata, xreference, lat, lng, geo_source, attribs, "
        f"published, access, display_in_directory, pc_person_id, language, created, modified) VALUES ({lit(alias + ' Example')}, 'Example', "
        f"{lit(alias)}, '', '', {lit(address)}, 'Sampletown', 'TN', '37015-0001', 'US', {funit}, '{{}}', '', '', '', '', '', '', '{{}}', '', "
        f"{lat}, {lng}, {lit(source)}, '', 1, 1, 1, {pc}, '*', UTC_TIMESTAMP(), UTC_TIMESTAMP()); SELECT LAST_INSERT_ID();")[0][0])


def pin(mid):
    lat, lng, source = sql(f"SELECT ROUND(lat, 3), ROUND(lng, 3), geo_source FROM {t('cwmconnect_details')} WHERE id = {mid}")[0]
    return float(lat), float(lng), source


def failures(mid):
    return int(sql(f"SELECT COUNT(*) FROM {t('cwmconnect_geoupdate')} WHERE member_id = {mid}")[0][0])


def save(admin, mid, **fields):
    f = admin.form(SITE + f'/administrator/index.php?option=com_cwmconnect&task=member.edit&id={mid}', lambda f: f.attrs.get('name') == 'adminForm')
    for name, value in fields.items():
        f.set(f'jform[{name}]', value)
    f.set('task', 'member.save')
    _, status, body = admin.submit(f)
    return status == 200 and any('saved' in m.lower() for m in messages(body)), f'HTTP {status} {messages(body)}'


def cleanup():
    sql(f"DELETE g FROM {t('cwmconnect_geoupdate')} g JOIN {t('cwmconnect_details')} d ON d.id = g.member_id WHERE d.alias LIKE '{TAG}-%'")
    sql(f"DELETE FROM {t('cwmconnect_details')} WHERE alias LIKE '{TAG}-%'")


params = sql(f"SELECT params FROM {t('extensions')} WHERE element = 'com_cwmconnect' AND type = 'component'")[0][0]
print(f'== {SITE_ID}: geocode accuracy')
cleanup()
try:
    # The update model, with a stand-in geocoder.
    street = member('street', '12 Example Rd Apt 1', HOUSE)
    neighbour = member('neighbour', '12 Example Rd Apt 2')
    pobox = member('pobox', 'PO Box 44', PO_HOUSE)
    inherits = member('inherits', '', HOUSE)
    by_hand = member('byhand', '', HOUSE, 35.5, -86.5, 'manual')
    po_inherits = member('poinherits', '', PO_HOUSE)
    out, notices = php(FAKE, street, pobox)
    check('the update model runs without notices', notices == [], '; '.join(notices))
    check('the ZIP code reaches the geocoder', [c['postcode'] for c in out['calls']] == ['37015-0001', '37015-0001'], str(out['calls']))
    check('a street address gets a street pin', pin(street) == (36.271, -87.061, 'street'), str(pin(street)))
    check('a neighbour at the same address is filled in, marked street', pin(neighbour) == (36.271, -87.061, 'street'), str(pin(neighbour)))
    check('a PO box gets a rough town pin', pin(pobox) == (36.3, -87.1, 'rough'), str(pin(pobox)))
    check('a household member with no address gets the street pin', pin(inherits) == (36.271, -87.061, 'street'), str(pin(inherits)))
    check('a pin set by hand stays', pin(by_hand) == (35.5, -86.5, 'manual'), str(pin(by_hand)))
    check('a PO-box household passes on its pin as rough', pin(po_inherits) == (36.3, -87.1, 'rough'), str(pin(po_inherits)))

    # Saving through the admin form; Google with no key fails any lookup at once.
    sql(f"UPDATE {t('extensions')} SET params = JSON_SET(params, '$.geocode_provider', 'google', '$.geocode_api_key', '') "
        f"WHERE element = 'com_cwmconnect' AND type = 'component'")
    admin = admin_login()
    saved = member('saved', '20 Sample Ave', 0, 36.2, -87.2, 'street')
    ok, detail = save(admin, saved)
    check('(setup) an unchanged member saves', ok, detail)
    check('an unchanged address keeps its pin and asks no geocoder', pin(saved) == (36.2, -87.2, 'street') and failures(saved) == 0,
          f'{pin(saved)}, {failures(saved)} failed lookups')
    ok, detail = save(admin, saved, lat='36.25', lng='-87.25')
    check('typed coordinates are kept, marked as set by hand', ok and pin(saved) == (36.25, -87.25, 'manual'), f'{detail} {pin(saved)}')
    ok, detail = save(admin, saved)
    check('a later save leaves the hand-set pin alone', ok and pin(saved) == (36.25, -87.25, 'manual'), f'{detail} {pin(saved)}')
    ok, detail = save(admin, saved, address='40 Other St')
    check('a new address drops the old pin', ok and pin(saved) == (0.0, 0.0, ''), f'{detail} {pin(saved)}')

    # A Planning Center sync.
    synced = member('synced', '7 Example Ct', 0, 36.1, -87.1, 'street', PC_ID)
    sql(f"INSERT INTO {t('cwmconnect_geoupdate')} (member_id, status) VALUES ({synced}, 'ZERO_RESULTS')")
    out, notices = php(SYNC, PC_ID, '7 Example Ct')
    check('a sync with the same address keeps the pin', pin(synced) == (36.1, -87.1, 'street') and failures(synced) == 1, f'{out} {pin(synced)}')
    out, notices = php(SYNC, PC_ID, '9 Moved Ln')
    check('a sync with a new address drops the pin and the failed lookup', pin(synced) == (0.0, 0.0, '') and failures(synced) == 0,
          f'{out} {pin(synced)}, {failures(synced)} failed lookups')
    check('the sync runs without notices', notices == [], '; '.join(notices))
finally:
    sql(f"UPDATE {t('extensions')} SET params = {lit(params)} WHERE element = 'com_cwmconnect' AND type = 'component'")
    cleanup()

print(f'  {sum(results)}/{len(results)} checks passed')
sys.exit(0 if results and all(results) else 1)
