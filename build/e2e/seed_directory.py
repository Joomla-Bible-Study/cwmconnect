#!/usr/bin/env python3
"""Fill a test site with a made-up church directory to look at and test against.

Households of two to five people (with children) and people in no household,
all invented, with drawn placeholder portraits and family pictures in a
deliberate mix: some households have a family photo, some only their adults'
photos, some none; some single people have a photo, some none. Birthdays and
anniversaries are filled in for the month-by-month pages.

The rows' aliases start with "seed-dir-", and the data is meant to stay on the
test site for later work. Running the script again replaces it.

Usage: seed_directory.py <site-id> [--remove]
  --remove  delete the seeded rows and pictures instead
"""
import os
import random
import subprocess
import sys

here = os.path.dirname(os.path.abspath(__file__))
SITE_ARG = sys.argv[1]
REMOVE = '--remove' in sys.argv
sys.argv = ['smart_search_e2e.py', SITE_ARG]
ns = {'__file__': os.path.join(here, 'smart_search_e2e.py'), '__name__': 'harness'}
exec(open(ns['__file__']).read().split('plugins = sql(')[0], ns)
if ns['props'].get(f'builder.{SITE_ARG}.role', '').strip() != 'test':
    sys.exit(f'{SITE_ARG} is not a test site (builder.{SITE_ARG}.role=test); refusing to run.')
sql, t, SITE_DIR = ns['sql'], ns['t'], ns['SITE_DIR']

PREFIX = 'seed-dir-'
PHOTOS = os.path.join(SITE_DIR, 'media/com_cwmconnect/photos')
FAMILIES = os.path.join(PHOTOS, 'households')
PC_BASE = 990000000  # far from any real Planning Center id

SURNAMES = ['Abernathy', 'Okonkwo', 'Bellweather', 'Castellanos', 'Delacroix', 'Eastwood', 'Fairbanks', 'Gallagher',
            'Haverford', 'Ingersoll', 'Jablonski', 'Kettleby', 'Lindqvist', 'Marchetti', 'Nakamura', 'Oyelaran',
            'Pemberton', 'Quintero', 'Rasmussen', 'Silvermane', 'Thornbury', 'Underwood', 'Valentin', 'Whitlock',
            'Xavier', 'Yarborough', 'Zelinski', 'Ashcombe', 'Brightwater', 'Coldridge', 'Dunmore', 'Everly',
            'Fenwick', 'Goodfellow', 'Hollister', 'Iverson', 'Juniper', 'Kingsley', 'Larkspur', 'Montague',
            'Northcott', 'Osgood', 'Prentiss', 'Quill']
ADULTS = ['Aaron', 'Beatrice', 'Calvin', 'Dorothy', 'Elijah', 'Florence', 'Gideon', 'Harriet', 'Isaac', 'Josephine',
          'Kenneth', 'Lorraine', 'Malcolm', 'Naomi', 'Oscar', 'Priscilla', 'Quentin', 'Rosalind', 'Silas', 'Theodora',
          'Ulysses', 'Vivian', 'Walter', 'Winifred', 'Abel', 'Clara', 'Desmond', 'Esther', 'Felix', 'Grace']
CHILDREN = ['Asher', 'Bella', 'Caleb', 'Daisy', 'Ezra', 'Fiona', 'Gabriel', 'Hazel', 'Jonah', 'Lydia', 'Micah', 'Nora',
            'Owen', 'Piper', 'Reuben', 'Sadie', 'Toby', 'Willa']
STREETS = ['Maple Avenue', 'Cedar Lane', 'Willow Creek Road', 'Orchard Court', 'Hillcrest Drive', 'Riverbend Way',
           'Sycamore Street', 'Meadowbrook Lane', 'Chestnut Ridge', 'Juniper Trail']
# Invented towns, so no other test's words turn up in the seeded rows.
TOWNS = [('Cedarbrook', 'TN', '37901'), ('Maple Hollow', 'TN', '37902'), ('Larkfield', 'TN', '37903'),
         ('Stonebridge', 'TN', '37904'), ('Willowmere', 'TN', '37905')]


def q(value):
    return "'" + str(value).replace('\\', '\\\\').replace("'", "\\'") + "'"


def draw(path, width, height, figures, seed):
    """A drawn stand-in picture: a soft background with simple head-and-shoulders figures."""
    code = r'''
[$p, $w, $h, $n, $seed] = [$argv[1], (int) $argv[2], (int) $argv[3], (int) $argv[4], (int) $argv[5]];
mt_srand($seed);
$i = imagecreatetruecolor($w, $h);
$bg = [[176, 196, 222], [196, 214, 200], [222, 206, 186], [200, 196, 226], [214, 200, 206]][$seed % 5];
for ($y = 0; $y < $h; $y++) {
    $f = $y / $h;
    imageline($i, 0, $y, $w, $y, imagecolorallocate($i, (int) ($bg[0] - 40 * $f), (int) ($bg[1] - 40 * $f), (int) ($bg[2] - 30 * $f)));
}
$skins = [[241, 200, 170], [214, 164, 124], [168, 116, 80], [120, 80, 56], [232, 186, 150]];
$cloth = [[60, 90, 140], [140, 60, 70], [70, 120, 90], [110, 90, 60], [90, 70, 120], [180, 140, 60]];
$slot = $w / ($n + 0.4);
for ($k = 0; $k < $n; $k++) {
    $child = $n > 2 && $k >= 2;
    $scale = ($child ? 0.62 : 1.0) * min($h / 2.3, $slot * 0.9);
    $cx = (int) ($slot * (0.7 + $k));
    $base = $h;
    $c = $cloth[mt_rand(0, 5)];
    imagefilledellipse($i, $cx, (int) ($base - 0.05 * $scale), (int) (1.45 * $scale), (int) (1.1 * $scale), imagecolorallocate($i, $c[0], $c[1], $c[2]));
    $s = $skins[mt_rand(0, 4)];
    imagefilledellipse($i, $cx, (int) ($base - 0.95 * $scale), (int) (0.62 * $scale), (int) (0.74 * $scale), imagecolorallocate($i, $s[0], $s[1], $s[2]));
    $hair = mt_rand(30, 110);
    imagefilledarc($i, $cx, (int) ($base - 1.05 * $scale), (int) (0.66 * $scale), (int) (0.62 * $scale), 180, 360, imagecolorallocate($i, $hair, (int) ($hair * 0.8), (int) ($hair * 0.6)), IMG_ARC_PIE);
}
imagejpeg($i, $p, 86);
'''
    subprocess.run(['php', '-r', code, path, str(width), str(height), str(figures), str(seed)], check=True)


def remove():
    sql(f"DELETE FROM {t('cwmconnect_details')} WHERE alias LIKE '{PREFIX}%'; "
        f"DELETE FROM {t('cwmconnect_familyunit')} WHERE alias LIKE '{PREFIX}%'")
    for folder in (PHOTOS, FAMILIES):
        for name in os.listdir(folder) if os.path.isdir(folder) else []:
            if name.startswith(PREFIX):
                os.remove(os.path.join(folder, name))
    thumbs = os.path.join(PHOTOS, 'thumb')
    for name in os.listdir(thumbs) if os.path.isdir(thumbs) else []:
        if PREFIX in name:
            os.remove(os.path.join(thumbs, name))


def dt(value):
    # The date columns hold a zero date, not NULL, when there is none.
    return q(value) if value else "'0000-00-00 00:00:00'"


def member(alias, given, surname, funit, pc, image='', child=0, born='', married='', town=None, street=''):
    phone = '' if child else f'(615) 555-{random.randint(1000, 9999)}'
    email = '' if child else f'{given.lower()}.{surname.lower()}@example.com'
    city, state, zip_code = town or ('', '', '')
    sql(f"INSERT INTO {t('cwmconnect_details')} (name, fname, lname, surname, alias, email_to, telephone, mobile, address, suburb, state, "
        f"postcode, image, params, sortname1, sortname2, sortname3, created_by_alias, metakey, metadesc, metadata, xreference, lat, lng, "
        f"attribs, published, access, display_in_directory, funitid, pc_person_id, is_child, hidden_fields, birthdate, anniversary, created, "
        f"modified) VALUES ({q(given + ' ' + surname)}, {q(given)}, {q(surname)}, {q(surname)}, {q(alias)}, {q(email)}, {q(phone)}, '', "
        f"{q(street)}, {q(city)}, {q(state)}, {q(zip_code)}, {q(image)}, '{{}}', '', '', '', '', '', '', '{{}}', '', 0, 0, '', 1, 2, 1, "
        f"{funit}, {pc}, {child}, '', {dt(born)}, {dt(married)}, UTC_TIMESTAMP(), UTC_TIMESTAMP())")


def date(year_from, year_to):
    return f'{random.randint(year_from, year_to)}-{random.randint(1, 12):02d}-{random.randint(1, 28):02d}'


remove()
if REMOVE:
    print(f'{SITE_ARG}: seeded directory removed')
    sys.exit(0)

random.seed(20261231)
os.makedirs(FAMILIES, exist_ok=True)
surnames = SURNAMES[:]
random.shuffle(surnames)
pc = PC_BASE
households = photos = 0

for h in range(28):
    surname = surnames.pop()
    town, street = random.choice(TOWNS), f'{random.randint(100, 9999)} {random.choice(STREETS)}'
    adults = random.sample(ADULTS, 2 if random.random() < 0.8 else 1)
    kids = random.sample(CHILDREN, random.choice([0, 0, 1, 2, 3]))
    mix = h % 3  # 0: family photo, 1: adults' photos only, 2: no photos
    alias = f'{PREFIX}hh-{h}'
    image = ''
    if mix == 0:
        image = f'{PREFIX}family-{h}.jpg'
        draw(os.path.join(FAMILIES, image), 900, 640, len(adults) + len(kids), h)
        photos += 1
    head = pc + 1
    sql(f"INSERT INTO {t('cwmconnect_familyunit')} (name, alias, description, image, published, metakey, metadesc, metadata, params, "
        f"checked_out_time, modified, created, publish_up, publish_down, pc_primary_contact_id) VALUES ({q(surname)}, {q(alias)}, '', "
        f"{q(image)}, 1, '', '', '', '{{}}', UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP(), '2099-01-01 00:00:00', {head})")
    funit = int(sql(f"SELECT id FROM {t('cwmconnect_familyunit')} WHERE alias = {q(alias)}")[0][0])
    married = date(1975, 2018) if len(adults) == 2 else ''
    for n, given in enumerate(adults):
        pc += 1
        portrait = ''
        if mix == 1:
            portrait = f'{PREFIX}{pc}.jpg'
            draw(os.path.join(PHOTOS, portrait), 600, 800, 1, pc)
            photos += 1
        member(f'{PREFIX}{pc}', given, surname, funit, pc, portrait, 0, date(1948, 1995), married, town, street)
    for given in kids:
        pc += 1
        member(f'{PREFIX}{pc}', given, surname, funit, pc, '', 1, date(2008, 2022), '', town, street)
    households += 1

for s in range(16):
    surname = surnames.pop()
    given = random.choice(ADULTS)
    pc += 1
    portrait = ''
    if s % 2 == 0:
        portrait = f'{PREFIX}{pc}.jpg'
        draw(os.path.join(PHOTOS, portrait), 600, 800, 1, pc)
        photos += 1
    member(f'{PREFIX}{pc}', given, surname, 0, pc, portrait, 0, date(1940, 2000), '', random.choice(TOWNS),
           f'{random.randint(100, 9999)} {random.choice(STREETS)}')

# The web server reads the pictures through DDEV's file sync.
subprocess.run(['ddev', 'mutagen', 'sync'], cwd=SITE_DIR, capture_output=True)
count = sql(f"SELECT COUNT(*) FROM {t('cwmconnect_details')} WHERE alias LIKE '{PREFIX}%'")[0][0]
print(f'{SITE_ARG}: seeded {households} households and 16 single members ({count} people, {photos} pictures)')
