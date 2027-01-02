#!/usr/bin/env python3
"""Live check of the component's dashboard and its shorter menu.

The dashboard's figures match the database (members listed, households, map
coverage), a waiting directory request shows under "Needs attention" and
goes when it is dealt with, the Setup card links the pages moved off the
menu, the footer carries the version and licence the Info page used to, the
admin menu holds the seven everyday pages, and the Info page is gone.
Usage: dashboard_e2e.py <site-id>
"""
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
globals().update({k: ns[k] for k in ('sql', 't', 'admin_login', 'SITE_ID', 'SITE')})

DASHBOARD = SITE + '/administrator/index.php?option=com_cwmconnect&view=cpanel'
results = []


def check(label, ok, detail=''):
    results.append(ok)
    print(('  PASS ' if ok else '  FAIL ') + label + (f'  [{detail}]' if detail else ''), flush=True)


def figure(body, label):
    """The number a dashboard tile shows under its label."""
    found = re.search(re.escape(label) + r'</div>\s*<div class="fs-3 fw-bold">([^<]*)</div>', body)
    return found.group(1).strip() if found else None


def one(query):
    return int(sql(query)[0][0] or 0)


admin = admin_login()
probe = None
try:
    print(f'== {SITE_ID}: the dashboard')
    _, status, body = admin.get(DASHBOARD)
    check('the dashboard opens', status == 200 and 'id="dashboard-figures"' in body, f'HTTP {status}')

    listed = one(f"SELECT COUNT(*) FROM {t('cwmconnect_details')} WHERE published = 1 AND display_in_directory = 1 AND is_child = 0")
    households = one(f"SELECT COUNT(*) FROM {t('cwmconnect_familyunit')} WHERE published = 1")
    mapped = one(f"SELECT COUNT(*) FROM {t('cwmconnect_details')} WHERE published = 1 AND (lat <> 0 OR lng <> 0)")
    unmapped = one(f"SELECT COUNT(*) FROM {t('cwmconnect_details')} WHERE published = 1 AND lat = 0 AND lng = 0 AND TRIM(address) <> ''")
    check('it counts the members listed', figure(body, 'Members listed') == str(listed), f'{figure(body, "Members listed")} vs {listed}')
    check('... and the households', figure(body, 'Households') == str(households), f'{figure(body, "Households")} vs {households}')
    check('... and how many of those with an address are on the map', figure(body, 'On the map') == f'{mapped} of {mapped + unmapped}',
          f'{figure(body, "On the map")} vs {mapped} of {mapped + unmapped}')

    print('== what needs attention')
    sql(f"DELETE FROM {t('cwmconnect_requests')} WHERE message = 'dashboard-e2e'")
    before = one(f"SELECT COUNT(*) FROM {t('cwmconnect_requests')} WHERE status = 'pending'")
    probe = int(sql(f"INSERT INTO {t('cwmconnect_requests')} (member_id, user_id, type, message, status, created) "
                    f"VALUES (0, 0, 'listing', 'dashboard-e2e', 'pending', UTC_TIMESTAMP()); SELECT LAST_INSERT_ID();")[0][0])
    _, _, body = admin.get(DASHBOARD)
    waiting = before + 1
    expected = '1 directory request is waiting for review' if waiting == 1 else f'{waiting} directory requests are waiting for review'
    check('a waiting request is listed, with a link to review it', expected in body and 'view=requests' in body.split('id="dashboard-attention"')[1][:3000], expected)
    sql(f"UPDATE {t('cwmconnect_requests')} SET status = 'approved' WHERE id = {probe}")
    _, _, body = admin.get(DASHBOARD)
    attention = body.split('id="dashboard-attention"')[1][:3000]
    after = ('1 directory request is waiting' if before == 1 else f'{before} directory requests are waiting') if before else None
    check('... and goes once it is dealt with', (after in attention) if after else 'directory request' not in attention, str(after))

    print('== the Setup card and the footer')
    setup = body.split('id="dashboard-setup"')[1][:4000] if 'id="dashboard-setup"' in body else ''
    check('Setup links the pages moved off the menu', all(f'view={v}' in setup for v in ('dirheaders', 'positions', 'kmls', 'feedtokens'))
          and 'com_categories' in setup, setup[:80])
    version = sql(f"SELECT JSON_UNQUOTE(JSON_EXTRACT(manifest_cache, '$.version')) FROM {t('extensions')} WHERE element = 'com_cwmconnect' AND type = 'component'")[0][0]
    check('the footer gives the version and the licence', f'CWM Connect {version}' in body and 'version 2 or later' in body, version)

    print('== the menu')
    root = one(f"SELECT id FROM {t('menu')} WHERE client_id = 1 AND link = 'index.php?option=com_cwmconnect' AND level = 1")
    items = [r[0] for r in sql(f"SELECT link FROM {t('menu')} WHERE client_id = 1 AND parent_id = {root} ORDER BY lft")]
    views = [re.search(r'view=(\w+)', link).group(1) for link in items if 'view=' in link]
    check('the admin menu holds the seven everyday pages, in order',
          views == ['cpanel', 'members', 'familyunits', 'requests', 'invitations', 'reports', 'geostatus'], str(views))
    _, status, body = admin.get(SITE + '/administrator/index.php?option=com_cwmconnect&view=info')
    check('the Info page is gone', 'Online Documentation' not in body, f'HTTP {status}')
finally:
    if probe:
        sql(f"DELETE FROM {t('cwmconnect_requests')} WHERE id = {probe}")

print(f'\n{sum(results)}/{len(results)} checks passed')
sys.exit(0 if all(results) else 1)
