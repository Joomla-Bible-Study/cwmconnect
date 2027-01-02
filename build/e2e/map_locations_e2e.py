#!/usr/bin/env python3
"""Live check of the Map Locations page (view=geostatus).

One member is made for each status: couldn't be found, not looked up yet,
needs a re-check, town only, on the street, set by hand, household pin and
no address. Each shows under its own status and nowhere else, and the
default view shows only the three that need attention. A lookup message is
shown escaped. "Remove pin" takes a pin away; "Look up again" (with Google
chosen and no key, so it fails at once) records the failure and refuses more
than ten members. The re-check run, given a stand-in geocoder so no real
provider is called, looks up only the old pins of unknown source. The
dashboard lists pins to re-check, and the page and menu say Map Locations.
Rows are made at run time and removed at the end.
Usage: map_locations_e2e.py <site-id>
"""
import os
import re
import sys
import urllib.parse

here = os.path.dirname(os.path.abspath(__file__))
SITE_ARG = sys.argv[1]
sys.argv = ['smart_search_e2e.py', SITE_ARG]
ns = {'__file__': os.path.join(here, 'smart_search_e2e.py'), '__name__': 'harness'}
exec(open(ns['__file__']).read().split('plugins = sql(')[0], ns)
if ns['props'].get(f'builder.{SITE_ARG}.role', '').strip() != 'test':
    sys.exit(f'{SITE_ARG} is not a test site (builder.{SITE_ARG}.role=test); refusing to run.')
globals().update({k: ns[k] for k in ('sql', 't', 'php', 'admin_login', 'messages', 'form_token', 'SITE', 'SITE_ID')})

TAG = 'maploc'
PAGE = SITE + '/administrator/index.php?option=com_cwmconnect&view=geostatus'
results = []

RECHECK = r"""
use CWM\Component\Cwmconnect\Administrator\Model\GeoupdateModel;
use CWM\Component\Cwmconnect\Administrator\Service\Geocode\GeocodeResult;
use CWM\Component\Cwmconnect\Administrator\Service\Geocode\GeocoderInterface;
$fake = new class implements GeocoderInterface {
    public array $calls = [];
    public function geocode(string $street, string $city, string $state, string $country, string $postcode = ''): GeocodeResult {
        $this->calls[] = $street;
        return GeocodeResult::found(36.123, -87.321);
    }
    public static function composeAddress(string $street, string $city, string $state, string $country, string $postcode = ''): string { return ''; }
};
$model = new GeoupdateModel(['ignore_request' => true]);
$model->setDatabase($db);
$model->setGeocoder($fake);
$more = $model->startScanning(null, GeoupdateModel::RECHECK);
while ($more) {
    $more = $model->run(true);
}
echo json_encode(['calls' => $fake->calls]);
"""


def check(label, ok, detail=''):
    results.append(ok)
    print(('  PASS ' if ok else '  FAIL ') + label + (f'  [{detail}]' if detail and not ok else ''), flush=True)


def lit(value):
    return "'" + str(value).replace('\\', '\\\\').replace("'", "''") + "'"


def member(key, address, lat=0, lng=0, source='', funit=0):
    alias = f'{TAG}-{key}'
    return int(sql(
        f"INSERT INTO {t('cwmconnect_details')} (name, lname, alias, email_to, telephone, address, suburb, state, postcode, country, funitid, "
        f"params, sortname1, sortname2, sortname3, created_by_alias, metakey, metadesc, metadata, xreference, lat, lng, geo_source, attribs, "
        f"published, access, display_in_directory, language, created, modified) VALUES ({lit(alias + ' Example')}, 'Example', {lit(alias)}, '', '', "
        f"{lit(address)}, 'Sampletown', 'TN', '37015', 'US', {funit}, '{{}}', '', '', '', '', '', '', '{{}}', '', {lat}, {lng}, {lit(source)}, '', "
        f"1, 1, 1, '*', UTC_TIMESTAMP(), UTC_TIMESTAMP()); SELECT LAST_INSERT_ID();")[0][0])


def listing(admin, reason):
    query = urllib.parse.urlencode([('filter[search]', TAG), ('filter[reason]', reason), ('list[limit]', '100')])
    _, status, body = admin.get(PAGE + '&' + query)
    rows = dict(re.findall(r'data-member="(\d+)".*?data-status="([a-z]+)"', body, re.S))
    return status, body, {int(k): v for k, v in rows.items()}


def task(admin, name, ids):
    _, _, body = admin.get(PAGE)
    pairs = [('task', name), ('boxchecked', str(len(ids))), (form_token(body), '1')] + [('cid[]', str(i)) for i in ids]
    _, status, body = admin.post(PAGE, pairs)
    return status, messages(body)


def pin(mid):
    lat, lng, source = sql(f"SELECT ROUND(lat, 3), ROUND(lng, 3), geo_source FROM {t('cwmconnect_details')} WHERE id = {mid}")[0]
    return float(lat), float(lng), source


def cleanup():
    sql(f"DELETE g FROM {t('cwmconnect_geoupdate')} g JOIN {t('cwmconnect_details')} d ON d.id = g.member_id WHERE d.alias LIKE '{TAG}-%'")
    sql(f"DELETE FROM {t('cwmconnect_details')} WHERE alias LIKE '{TAG}-%'")


params = sql(f"SELECT params FROM {t('extensions')} WHERE element = 'com_cwmconnect' AND type = 'component'")[0][0]
print(f'== {SITE_ID}: Map Locations')
cleanup()
try:
    seeds = {
        'notfound': member('notfound', '1 Nowhere Rd'),
        'waiting': member('waiting', '2 Waiting St'),
        'recheck': member('recheck', '3 Old Pin Ave', 36.5, -87.5),
        'rough': member('rough', 'PO Box 7', 36.3, -87.1, 'rough'),
        'street': member('street', '4 Street Ct', 36.2, -87.2, 'street'),
        'manual': member('manual', '5 Hand Ln', 36.4, -87.4, 'manual'),
        'household': member('household', '', 36.2, -87.2, 'street'),
        'noaddress': member('noaddress', ''),
    }
    sql(f"INSERT INTO {t('cwmconnect_geoupdate')} (member_id, status) VALUES ({seeds['notfound']}, 'MISMATCH: <b>Elsewhere</b>')")
    admin = admin_login()

    for status, mid in seeds.items():
        code, body, rows = listing(admin, status)
        check(f'"{status}" lists its member and no other', code == 200 and list(rows.items()) == [(mid, status)], f'HTTP {code} {rows}')

    code, body, rows = listing(admin, '')
    want = {seeds['notfound']: 'notfound', seeds['waiting']: 'waiting', seeds['recheck']: 'recheck'}
    check('the default view shows the three that need attention', rows == want, str(rows))
    check('a lookup message is shown escaped', '&lt;b&gt;Elsewhere&lt;/b&gt;' in body and '<b>Elsewhere</b>' not in body)
    check('the page is titled Map Locations', 'Map Locations' in body and 'GeoUpdate' not in body)
    check('both run buttons are solid, readable in dark mode',
          len(re.findall(r'class="btn btn-primary" data-geoupdate-start', body)) == 2 and 'btn-outline-primary' not in body)
    check('the provider card explains the lookup service', 'id="maploc-provider"' in body and 'one lookup a second' in body)
    totals = {k: int(v) for k, v in re.findall(r'<li class="col" data-status="([a-z]+)">.*?data-count>(\d+)<', body, re.S)}
    check('the totals list every status', sorted(totals) == sorted(seeds), str(totals))
    # Totals over the whole site, worked out here the same way.
    pinned = "(lat <> 0 AND lng <> 0)"
    has = "TRIM(COALESCE(address, '')) <> ''"
    failed = f"EXISTS (SELECT 1 FROM {t('cwmconnect_geoupdate')} g WHERE g.member_id = d.id)"
    want_totals = {
        'waiting': f"{has} AND NOT {pinned} AND NOT {failed} AND geo_source <> 'manual'",
        'noaddress': f"NOT ({has}) AND NOT {pinned}",
        'recheck': f"{has} AND {pinned} AND geo_source = '' AND NOT {failed}",
    }
    for status, where in want_totals.items():
        n = int(sql(f"SELECT COUNT(*) FROM {t('cwmconnect_details')} d WHERE published = 1 AND {where}")[0][0])
        check(f'the "{status}" total counts the whole site', totals.get(status) == n, f'{totals.get(status)} vs {n}')

    code, msgs = task(admin, 'geostatus.removepin', [seeds['recheck']])
    check('"Remove pin" takes the pin away', pin(seeds['recheck']) == (0.0, 0.0, '') and any('removed' in m for m in msgs), f'{msgs} {pin(seeds["recheck"])}')
    sql(f"UPDATE {t('cwmconnect_details')} SET lat = 36.5, lng = -87.5 WHERE id = {seeds['recheck']}")

    sql(f"UPDATE {t('extensions')} SET params = JSON_SET(params, '$.geocode_provider', 'google', '$.geocode_api_key', '') "
        f"WHERE element = 'com_cwmconnect' AND type = 'component'")
    code, msgs = task(admin, 'geostatus.lookup', [seeds['waiting']])
    failure = sql(f"SELECT status FROM {t('cwmconnect_geoupdate')} WHERE member_id = {seeds['waiting']}")
    check('"Look up again" records a failed lookup', bool(failure) and 'REQUEST_DENIED' in failure[0][0] and any('1 not found' in m for m in msgs),
          f'{msgs} {failure}')
    check('... which then shows as not found', listing(admin, 'notfound')[2].get(seeds['waiting']) == 'notfound')
    code, msgs = task(admin, 'geostatus.lookup', list(range(1, 12)))
    check('"Look up again" refuses more than ten members', any('up to 10' in m for m in msgs), str(msgs))
    sql(f"UPDATE {t('extensions')} SET params = {lit(params)} WHERE element = 'com_cwmconnect' AND type = 'component'")

    out, notices = php(RECHECK)
    check('the re-check run looks up only old pins of unknown source', out['calls'] == ['3 Old Pin Ave'], str(out['calls']))
    check('... and marks the new pin as a street pin', pin(seeds['recheck']) == (36.123, -87.321, 'street'), str(pin(seeds['recheck'])))
    check('... leaving pins set by hand and town pins alone',
          pin(seeds['manual']) == (36.4, -87.4, 'manual') and pin(seeds['rough']) == (36.3, -87.1, 'rough'))
    check('the re-check run raises no notices', notices == [], '; '.join(notices))

    sql(f"UPDATE {t('cwmconnect_details')} SET geo_source = '' WHERE id = {seeds['recheck']}")
    _, _, dash = admin.get(SITE + '/administrator/index.php?option=com_cwmconnect&view=cpanel')
    check('the dashboard lists pins to re-check', 'need a re-check' in dash or 'needs a re-check' in dash)
    check('the dashboard button says Map locations', 'Map locations' in dash)
finally:
    sql(f"UPDATE {t('extensions')} SET params = {lit(params)} WHERE element = 'com_cwmconnect' AND type = 'component'")
    cleanup()

print(f'  {sum(results)}/{len(results)} checks passed')
sys.exit(0 if results and all(results) else 1)
