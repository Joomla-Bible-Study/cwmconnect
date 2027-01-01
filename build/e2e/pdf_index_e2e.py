#!/usr/bin/env python3
"""Live check of the members' directory PDF: its index of names, back cover, paper and booklet.

Reads the made-up directory seed_directory.py leaves on the test site (and runs
it first when the site has none). At eight,
four and two families a page, with the contents page on, every person in the
seed has an index entry, each entry's page number is the one printed in the
footer of the page their family is on, and the back cover closes the book.
Then the paper: A4 pages, a booklet padded with Notes pages to a multiple of
four with its back cover last, the same booklet laid two pages a side on
landscape sheets in fold order, and phone numbers in the chosen format.
Usage: pdf_index_e2e.py <site-id>
"""
import json
import os
import re
import subprocess
import sys
import tempfile
import unicodedata
import urllib.request

here = os.path.dirname(os.path.abspath(__file__))
SITE_ARG = sys.argv[1]
sys.argv = ['smart_search_e2e.py', SITE_ARG]
ns = {'__file__': os.path.join(here, 'smart_search_e2e.py'), '__name__': 'harness'}
exec(open(ns['__file__']).read().split('plugins = sql(')[0], ns)
if ns['props'].get(f'builder.{SITE_ARG}.role', '').strip() != 'test':
    sys.exit(f'{SITE_ARG} is not a test site (builder.{SITE_ARG}.role=test); refusing to run.')
globals().update({k: ns[k] for k in ('sql', 't', 'site_login', 'SITE_ID', 'SITE', 'ADMIN_USER', 'ADMIN_PASS')})

COMPONENT = "element = 'com_cwmconnect' AND type = 'component'"
PDF = SITE + '/index.php?option=com_cwmconnect&view=members&format=pdf'
results = []


def check(label, ok, detail=''):
    results.append(ok)
    print(('  PASS ' if ok else '  FAIL ') + label + (f'  [{detail}]' if detail else ''), flush=True)


def set_params(**values):
    expr = "IF(JSON_VALID(params), params, '{}')"
    for key, value in values.items():
        expr = f"JSON_SET({expr}, '$.{key}', {json.dumps(str(value))})"
    sql(f"UPDATE {t('extensions')} SET params = {expr} WHERE {COMPONENT}")


def pages_of(client, size=None):
    """The PDF's pages, each as its text with ligatures spelt out; with size, also the first page's size in points."""
    jar = next(h.cookiejar for h in client.op.handlers if isinstance(h, urllib.request.HTTPCookieProcessor))
    with urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar)).open(PDF, timeout=300) as r:
        body = r.read()
    with tempfile.NamedTemporaryFile(suffix='.pdf', delete=False) as fh:
        fh.write(body)
        path = fh.name
    try:
        info = subprocess.run(['pdfinfo', path], capture_output=True, text=True).stdout
        count = int(re.search(r'Pages:\s+(\d+)', info).group(1))
        texts = [unicodedata.normalize('NFKC', subprocess.run(['pdftotext', '-f', str(i), '-l', str(i), '-layout', path, '-'],
                                                              capture_output=True, text=True).stdout) for i in range(1, count + 1)]
        if size:
            w, h = re.search(r'Page size:\s+([\d.]+) x ([\d.]+)', info).groups()
            return texts, (round(float(w)), round(float(h)))
        return texts
    finally:
        os.remove(path)


def footer(page):
    found = re.findall(r'Page (\d+)\s*$', page.strip())
    return int(found[-1]) if found else None


SEED = f"SELECT lname, fname FROM {t('cwmconnect_details')} WHERE alias LIKE 'seed-dir-%' AND published = 1 AND display_in_directory = 1"
if len(sql(SEED)) < 40:
    # The seed is meant to stay on the test site; put it there if it isn't yet.
    subprocess.run([sys.executable, os.path.join(here, 'seed_directory.py'), SITE_ID], check=True)
seed = sql(SEED)
surnames = {row[0] for row in seed}
original = sql(f"SELECT params FROM {t('extensions')} WHERE {COMPONENT}")[0][0]
try:
    print(f'== {SITE_ID}: the index and back cover of the members PDF')
    admin = site_login(ADMIN_USER, ADMIN_PASS)
    for per_page in (8, 4, 2):
        set_params(pdf_layout='family', pdf_families_per_page=per_page, pdf_contents=1, pdf_index=1, pdf_back_cover=1, pdf_cover=1,
                   pdf_append_roster=0, pdf_birthdays=0, pdf_anniversaries=0, pdf_page_size='letter', pdf_phone_format='parens')
        pages = pages_of(admin)
        start = max(i for i, p in enumerate(pages) if 'Index of Names' in p)
        listing = pages[:start]
        # Where each seeded household's entry is, by the number in its page's footer.
        where = {}
        for page in listing:
            number = footer(page)
            for surname in surnames:
                if re.search(r'\b' + re.escape(surname.upper()) + r'\b', page):
                    where.setdefault(surname, set()).add(number)
        entries = {}
        for page in pages[start:-1]:
            for cell in (c.strip() for line in page.splitlines() for c in re.split(r'\s{3,}', line)):
                m = re.match(r'(.+?), (.+?)\s+([\d, -]+)$', cell)
                if m and m.group(1) in surnames:
                    entries[(m.group(1), m.group(2))] = {int(n) for n in re.findall(r'\d+', m.group(3))}
        missing = [f'{s}, {g}' for s, g in seed if (s, g) not in entries]
        check(f'{per_page} a page: everyone in the seed is in the index', missing == [], str(missing[:5]))
        wrong = [f'{s}, {g}: {sorted(n)} not {sorted(where.get(s, set()))}' for (s, g), n in entries.items() if not n <= where.get(s, set())]
        check(f'{per_page} a page: each index number is the footer number of the page the family is on', wrong == [] and entries != {}, str(wrong[:3]))
        contents = next((p for p in pages if 'Contents' in p and 'Index of Names' in p and footer(p) is None), '')
        listed = re.search(r'Index of Names\s*\.+\s*(\d+)', contents)
        check(f'{per_page} a page: the contents page gives the index the number its footer prints',
              listed is not None and int(listed.group(1)) == footer(pages[start]), f'{listed.group(1) if listed else None} vs {footer(pages[start])}')
        check(f'{per_page} a page: the back cover closes the book, with no footer', 'Printed ' in pages[-1] and footer(pages[-1]) is None,
              pages[-1].strip()[-80:])
    print('== paper, booklets and phone numbers')
    set_params(pdf_families_per_page=8, pdf_page_size='a4', pdf_phone_format='dashes')
    pages, size = pages_of(admin, size=True)
    check('A4 pages', size == (595, 842), str(size))
    check('phone numbers in the chosen format', any(re.search(r'\b615-555-\d{4}\b', p) for p in pages)
          and not any(re.search(r'\(615\) 555-\d{4}', p) for p in pages))
    set_params(pdf_page_size='booklet', pdf_booklet_sheets=0)
    book, size = pages_of(admin, size=True)
    check('single booklet pages: half-letter, a multiple of four', size == (396, 612) and len(book) % 4 == 0, f'{size}, {len(book)} pages')
    check('... with the back cover last and any Notes pages just before it', 'Printed ' in book[-1]
          and all('Notes' in p for p in book[len(book) - 1 - sum(1 for p in book if p.strip().startswith('Notes')):-1]))
    set_params(pdf_booklet_sheets=1)
    sheets, size = pages_of(admin, size=True)
    check('folded: landscape Letter sheets, two pages a side', size == (792, 612) and len(sheets) == len(book) // 2,
          f'{size}, {len(sheets)} sides for {len(book)} pages')
    outside = ' '.join(sheets[0].split())
    check('... the outside of the first sheet is the back cover beside the front cover', 'Printed ' in outside
          and 'CHURCH DIRECTORY' in outside.upper(), outside[:120])
finally:
    sql(f"UPDATE {t('extensions')} SET params = '" + original.replace('\\', '\\\\').replace("'", "\\'") + f"' WHERE {COMPONENT}")

print(f'\n{sum(results)}/{len(results)} checks passed')
sys.exit(0 if all(results) else 1)
