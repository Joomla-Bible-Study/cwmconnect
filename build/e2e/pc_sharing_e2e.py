#!/usr/bin/env python3
"""Live check of "Follow Church Center sharing".

Runs the sync's sharing pass against the site's database with a stand-in for
Planning Center, then looks at the directory as an ordinary member. Opal
shares everything but her birthday, and had hidden her email and her custom
fields herself; Nell shares no listing at all; Pia shares only her email;
Hank was added by hand; Abe isn't among the people Planning Center sends.
Their choices follow what they share (name only for Nell), the ones they set
themselves are kept aside and come back when the church stops following,
a second pass keeps what was kept aside, My Profile shows the choice as
managed and ignores a posted change, and hand-added or unsent members keep
their own.
Usage: pc_sharing_e2e.py <site-id>
"""
import json
import os
import re
import sys

here = os.path.dirname(os.path.abspath(__file__))
SITE_ARG = sys.argv[1]
sys.argv = ['smart_search_e2e.py', SITE_ARG]
ns = {'__file__': os.path.join(here, 'smart_search_e2e.py'), '__name__': 'harness'}
exec(open(ns['__file__']).read().split('plugins = sql(')[0], ns)
if ns['props'].get(f'builder.{SITE_ARG}.role', '').strip() != 'test':
    sys.exit(f'{SITE_ARG} is not a test site (builder.{SITE_ARG}.role=test); refusing to run.')
globals().update({k: ns[k] for k in ('sql', 't', 'php', 'admin_login', 'site_login', 'admin_save_user', 'user_id', 'messages',
                                     'PW', 'SITE_ID', 'SITE')})

COMPONENT = "element = 'com_cwmconnect' AND type = 'component'"
USERS = ('sh-viewer', 'sh-opal')
PEOPLE = {'sh-opal': 990990001, 'sh-nell': 990990002, 'sh-pia': 990990003, 'sh-abe': 990990004}
CHOICE = 'jform[hidden_fields][]'
results = []

PASS = r"""
use CWM\Component\Cwmconnect\Administrator\Service\Pc\Client;
use CWM\Component\Cwmconnect\Administrator\Service\Pc\DirectorySharingSync;

[$script, $mode, $shared] = $argv;
$client = new class (json_decode($shared, true)) extends Client {
    public function __construct(private array $shared) {}
    public function listDirectorySharing(): array { return $this->shared; }
};
echo json_encode(['changed' => new DirectorySharingSync($client, $db)->run($mode === 'on')]);
"""

EVERYTHING = {'shown_in_directory': True, 'shares_emails': True, 'shares_phone_numbers': True, 'shares_addresses': True,
              'shares_birthday': True, 'shares_anniversary': True, 'shares_avatar': True}
SHARED = {
    str(PEOPLE['sh-opal']): {**EVERYTHING, 'shares_birthday': False},
    str(PEOPLE['sh-nell']): {**EVERYTHING, 'shown_in_directory': False},
    str(PEOPLE['sh-pia']): {**{k: False for k in EVERYTHING}, 'shown_in_directory': True, 'shares_emails': True},
}


def check(label, ok, detail=''):
    results.append(ok)
    print(('  PASS ' if ok else '  FAIL ') + label + (f'  [{detail}]' if detail else ''), flush=True)


def q(value):
    return "'" + str(value).replace("\\", "\\\\").replace("'", "\\'") + "'"


def member(alias, pc, hidden, user='NULL'):
    return int(sql(f"INSERT INTO {t('cwmconnect_details')} (name, lname, alias, email_to, telephone, mobile, address, suburb, state, postcode, "
                   f"params, sortname1, sortname2, sortname3, created_by_alias, metakey, metadesc, metadata, xreference, lat, lng, attribs, "
                   f"published, access, display_in_directory, pc_person_id, user_id, hidden_fields, birthdate, created, modified) VALUES "
                   f"({q(alias.split('-')[1].title() + ' Sharewell')}, 'Sharewell', {q(alias)}, {q(alias + '@example.com')}, '615-555-0100', "
                   f"'615-555-0111', {q('1 ' + alias + ' Lane')}, 'Cedarbrook', 'TN', '37901', '{{}}', '', '', '', '', '', '', '{{}}', '', 0, 0, '', "
                   f"1, 2, 1, {pc}, {user}, {q(hidden)}, '1980-05-06', UTC_TIMESTAMP(), UTC_TIMESTAMP()); SELECT LAST_INSERT_ID();")[0][0])


def stored(mid):
    row = sql(f"SELECT CONCAT('[', hidden_fields, ']'), COALESCE(own_hidden_fields, '<null>'), COALESCE(pc_shared_info, '<null>') "
              f"FROM {t('cwmconnect_details')} WHERE id = {mid}")[0]
    return row[0][1:-1], row[1], row[2]


def params(change):
    sql(f"UPDATE {t('extensions')} SET params = JSON_SET(IF(JSON_VALID(params), params, '{{}}'), {change}) WHERE {COMPONENT}")


def cleanup():
    names = '(' + ', '.join(q(u) for u in USERS) + ')'
    sql(f"DELETE m FROM {t('user_usergroup_map')} m JOIN {t('users')} u ON u.id = m.user_id WHERE u.username IN {names}; "
        f"DELETE FROM {t('users')} WHERE username IN {names}; "
        f"DELETE FROM {t('cwmconnect_details')} WHERE alias LIKE 'sh-%'")


original = sql(f"SELECT params FROM {t('extensions')} WHERE {COMPONENT}")[0][0]
group = int(json.loads(original or '{}').get('member_group') or 2)
cleanup()
try:
    print(f'== {SITE_ID}: following Church Center sharing')
    admin = admin_login()
    for name in USERS:
        admin_save_user(admin, 0, name=name, username=name, email=f'{name}@example.com', password=PW, password2=PW)
        sql(f"INSERT IGNORE INTO {t('user_usergroup_map')} (user_id, group_id) VALUES ({user_id(name)}, {group})")
    opal = member('sh-opal', PEOPLE['sh-opal'], 'email,extras', user_id('sh-opal'))
    nell = member('sh-nell', PEOPLE['sh-nell'], '')
    pia = member('sh-pia', PEOPLE['sh-pia'], 'photo')
    abe = member('sh-abe', PEOPLE['sh-abe'], 'mobile')
    hank = member('sh-hank', 'NULL', 'email')
    viewer = site_login('sh-viewer', PW)

    out, _ = php(PASS, 'on', json.dumps(SHARED))
    check('the pass sets the choices of the three Planning Center sent', out['changed'] == 3, str(out))
    check("Opal's follow what she shares, with her own custom-field choice kept", stored(opal)[0] == 'birthdate,extras', str(stored(opal)))
    check('... and the choice she set herself is kept aside', stored(opal)[1] == 'email,extras' and '"shares_birthday": false' in stored(opal)[2].replace(':false', ': false'),
          str(stored(opal)))
    check('Nell, who shares no listing, is name only', stored(nell)[0] == 'email,phone,mobile,address,birthdate,anniversary,photo,extras', str(stored(nell)))
    check('Pia shares only her email', stored(pia)[0] == 'phone,mobile,address,birthdate,anniversary,photo', str(stored(pia)))
    check('Hank, added by hand, keeps his own', stored(hank)[:2] == ('email', '<null>'), str(stored(hank)))
    check('Abe, whom Planning Center did not send, keeps his own', stored(abe)[:2] == ('mobile', '<null>'), str(stored(abe)))

    print('== what another member sees')
    _, _, body = viewer.get(SITE + f'/index.php?option=com_cwmconnect&view=profile&id={opal}')
    check("Opal's profile shows the email she shares in Church Center", 'sh-opal@example.com' in body)
    _, _, body = viewer.get(SITE + f'/index.php?option=com_cwmconnect&view=profile&id={nell}')
    check("Nell's profile shows her name and nothing else", 'Nell Sharewell' in body and not any(x in body for x in ('sh-nell@example.com', '0111', 'sh-nell Lane')))
    _, _, body = viewer.get(SITE + f'/index.php?option=com_cwmconnect&view=profile&id={pia}')
    check("Pia's shows her email, not her phone or address", 'sh-pia@example.com' in body and not any(x in body for x in ('0111', 'sh-pia Lane')))
    _, _, body = viewer.get(SITE + '/index.php?option=com_cwmconnect&view=members&layout_mode=table&filter_search=sh-nell%40example.com')
    check("searching for Nell's email finds no one", 'Nell Sharewell' not in body)
    _, _, body = viewer.get(SITE + '/index.php?option=com_cwmconnect&view=members&layout_mode=table&filter_search=sh-pia%40example.com')
    check("... while Pia's finds her", 'Pia Sharewell' in body)

    print('== My Profile, while the church follows Church Center')
    params("'$.pc_enabled', '1', '$.pc_directory_sharing', '1'")
    me = site_login('sh-opal', PW)
    form = me.form(SITE + '/index.php?option=com_cwmconnect&view=myprofile', lambda f: 'myprofile.save' in f.action)
    _, _, page = me.get(SITE + '/index.php?option=com_cwmconnect&view=myprofile')
    check('her choices say they come from Church Center', 'Church Center' in page)
    form.fields = [f for f in form.fields if f[0] != CHOICE] + [[CHOICE, 'address']]
    _, _, body = me.submit(form)
    check('a posted change is ignored, and the save still goes through', stored(opal)[0] == 'birthdate,extras'
          and not any('error' in m.lower() for m in messages(body)), f'{stored(opal)} {messages(body)}')

    out, _ = php(PASS, 'on', json.dumps(SHARED))
    check('a second pass changes nothing, and keeps her own choice aside', out['changed'] == 0 and stored(opal)[1] == 'email,extras', f'{out} {stored(opal)}')

    print('== the church stops following')
    params("'$.pc_directory_sharing', '0'")
    out, _ = php(PASS, 'off', '{}')
    check('everyone gets back the choices they had', (stored(opal)[:2], stored(nell)[:2], stored(pia)[:2]) == (('email,extras', '<null>'), ('', '<null>'), ('photo', '<null>')),
          f'{out} {stored(opal)} {stored(nell)} {stored(pia)}')
    form = me.form(SITE + '/index.php?option=com_cwmconnect&view=myprofile', lambda f: 'myprofile.save' in f.action)
    form.fields = [f for f in form.fields if f[0] != CHOICE] + [[CHOICE, 'address']]
    me.submit(form)
    check('... and can change them again in My Profile', stored(opal)[0] == 'address', str(stored(opal)))
finally:
    sql(f"UPDATE {t('extensions')} SET params = {q(original)} WHERE {COMPONENT}")
    cleanup()

print(f'\n{sum(results)}/{len(results)} checks passed')
sys.exit(0 if all(results) else 1)
