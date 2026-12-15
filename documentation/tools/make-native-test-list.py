#!/usr/bin/env python3
"""Make the table of native tests for the user guide (documentation/user-guide/native-tests.md).

The table is made from the test manifests (benchy-test.toml, files.toml and PROVENANCE.toml of each test) and catalogs.toml of the
benchy-tests repository, so the guide says what the catalog says. Run it again for the next catalog and the table follows.

    python3 documentation/tools/make-native-test-list.py --tests path/to/benchy-tests/tests/benchy \\
        --catalogs path/to/benchy-tests/catalogs.toml \\
        --policy path/to/benchy-tests/legal/policy.txt \\
        --use cyberpunk-2077=path/to/older/tests/cyberpunk-2077 \\
        --write documentation/user-guide/native-tests.md

--tests        the folder that holds one folder per test (tests/benchy of the benchy-tests repository).
--catalogs     catalogs.toml: which named catalogs a test is in beyond the one its license gives it. Optional.
--policy       legal/policy.txt, the list of free licenses. Optional; only used to warn when a test says "free" with a license that is not on it.
--use ID=DIR   take one test from another folder, for a test whose published version is not the one on main.
--write FILE   replace what is between the two marker lines in FILE. Without it the table goes to standard output.

Where a test goes: a test whose license class is "free" is in the Free catalog, and any other is in the Non-free catalog. A test that
catalogs.toml puts in a named catalog (Games) is in that one, and also in its own tier only when the file lists it under also_in_tier.
Needs python 3.11 or later (tomllib). Nothing is downloaded and nothing is written except --write's file.
"""
import argparse
import os
import re
import sys
import tomllib

BEGIN = '<!-- BEGIN generated test list (documentation/tools/make-native-test-list.py) -->'
END = '<!-- END generated test list -->'

CATEGORIES = [('cpu', 'CPU'), ('memory', 'Memory'), ('storage', 'Storage'), ('graphics', 'Graphics'), ('network', 'Network'),
              ('system', 'Whole system'), ('application', 'Applications')]
PLATFORM_NAMES = {'linux': 'Linux', 'windows': 'Windows', 'macos': 'macOS'}
BUILD_COMMANDS = {'make', 'gcc', 'cc', 'g++', 'c++', 'cmake', 'meson', 'ninja', 'nasm'}
# commands that every Linux desktop has, or that only go with building; anything else a test asks for is named in its Needs cell
PLAIN_COMMANDS = BUILD_COMMANDS | {'tar', 'xz', 'unzip', 'awk', 'sed', 'bzip2', 'head', 'tr', 'perl', 'sh', 'python3', 'flex', 'bison', 'bc',
                                   'pkg-config', 'autoreconf', 'libtoolize'}
LARGE_DOWNLOAD_MB = 500
CATALOG_NAMES = {'public': 'Free', 'private': 'Non-free', 'gaming': 'Games'}


def load(path):
    with open(path, 'rb') as f:
        return tomllib.load(f)


def read_test(directory):
    t = load(os.path.join(directory, 'benchy-test.toml'))
    prov = load(os.path.join(directory, 'PROVENANCE.toml')) if os.path.exists(os.path.join(directory, 'PROVENANCE.toml')) else {}
    files = load(os.path.join(directory, 'files.toml')).get('file', []) if os.path.exists(os.path.join(directory, 'files.toml')) else []
    return t, prov, files


def first_sentence(text):
    text = ' '.join(text.split())
    m = re.search(r'(?<=[a-z0-9\)\]"])\.(?:\s|$)', text)
    sentence = text[:m.start()] if m else text.rstrip('.')
    if len(sentence) > 190:
        colon = sentence.find(': ')
        if 40 < colon < 190:
            sentence = sentence[:colon]
        else:
            comma = sentence.rfind(', ', 0, 190)
            if comma > 60:
                sentence = sentence[:comma]
    return sentence


def minutes(seconds):
    m = max(1, round(seconds / 60))
    return '%d min' % m


def length_class(seconds):
    return 'short' if seconds <= 300 else 'medium' if seconds <= 1200 else 'long'


def download_mb(files, platform):
    total = 0
    for f in files:
        plats = f.get('platforms')
        if plats is None or platform in plats:
            total += f.get('size', 0)
    return total / 1e6


def size_text(mb):
    return '%.1f GB' % (mb / 1000) if mb >= 950 else '%d MB' % (round(mb / 10) * 10 if mb >= 100 else round(mb))


def program_license(prov, manifest):
    lic = prov.get('license') or manifest.get('license', '')
    if lic.startswith('LicenseRef-'):
        if lic == 'LicenseRef-Public-Domain':
            return 'Public domain'
        if lic == 'LicenseRef-Retail':
            return 'Retail (you own the game)'
        return "Vendor's license"
    if lic.startswith('STREAM licence'):
        return 'STREAM license'
    return re.sub(r'\s*\(.*\)$', '', lic)


def builds_from_source(directory):
    """True when install.sh runs a compiler or make: a test that lists build-utilities as a dependency but only unpacks a program does not count."""
    path = os.path.join(directory, 'install.sh')
    return os.path.exists(path) and re.search(r'\b(make|gcc|cmake|cc|\./configure)\b', open(path).read()) is not None


def needs(t, files, prov, directory):
    out = []
    req = t.get('requires', {})
    cmds = set(req.get('commands', [])) | set(req.get('linux', {}).get('commands', []))
    plats = t['platforms']
    if cmds & BUILD_COMMANDS or ('build-utilities' in t.get('dependencies', []) and builds_from_source(directory)):
        out.append('build tools' + (' (Linux)' if 'windows' in plats else ''))
    extra = sorted(cmds - PLAIN_COMMANDS)
    for c in extra:
        out.append('`%s`' % c if c != 'steam' else 'Steam')
    if req.get('steam_apps'):
        if 'Steam' not in out:
            out.append('Steam')
        out.append('the game, which you own')
    gpu = t['category'] == 'graphics'
    if gpu:
        out.append('a real graphics card and a desktop session')
    elif req.get('display'):
        out.append('a desktop session')
    desc = t.get('description', '')
    if 'Microsoft 365 or Office' in desc:
        out.append('Microsoft 365 or Office and Edge, installed by you')
    if 'machine_install' in t:
        msg = t['machine_install'].get('message', '')
        out.append('administrator approval to install' if 'administrator approval' in msg else 'an install for all users')
        if 'must hold' in msg:
            out.append('a license you hold yourself')
    if 'elevated_run' in t:
        out.append('runs as administrator')
    big = max([download_mb(files, p) for p in plats] or [0])
    if big >= LARGE_DOWNLOAD_MB:
        out.append('large download (about %s)' % size_text(big))
    if t['id'] == 'benchy/cinebench':
        out.append("accepts Maxon's license terms for you")
    seen, uniq = set(), []
    for o in out:
        if o not in seen:
            seen.add(o)
            uniq.append(o)
    return uniq


def license_note(t):
    desc = t.get('description', '') + ' ' + t.get('machine_install', {}).get('message', '')
    return ' (educational and evaluation use only)' if 'educational and evaluation use only' in desc.lower() else ''


def tiers(test_id, prov, catalogs):
    base = 'public' if prov.get('license_class') == 'free' else 'private'
    out = [base]
    for name, spec in catalogs.get('catalog', {}).items():
        if test_id in spec.get('tests', []):
            if test_id not in spec.get('also_in_tier', []):
                out.remove(base)
            out.append(name)
    return out


def build(args):
    catalogs = load(args.catalogs) if args.catalogs else {}
    free = set()
    if args.policy:
        free = {l.strip() for l in open(args.policy) if l.strip() and not l.startswith('#')}
    use = dict(u.split('=', 1) for u in args.use or [])
    rows, warnings = [], []
    for name in sorted(os.listdir(args.tests)):
        directory = os.path.expanduser(use.get(name, os.path.join(args.tests, name)))
        if not os.path.exists(os.path.join(directory, 'benchy-test.toml')):
            continue
        t, prov, files = read_test(directory)
        if prov.get('license_class') == 'free' and free and not t.get('lineage'):
            spdx = [s for s in re.split(r'\s+(?:AND|OR|WITH)\s+', prov.get('license', '')) if s]
            if spdx and not all(s in free for s in spdx):
                warnings.append('%s says free but %s is not on the free list' % (name, prov.get('license')))
        rows.append({'id': t['id'], 'version': t['version'], 'title': t['title'], 'category': t['category'], 'platforms': t['platforms'],
                     'measures': first_sentence(t['description']), 'seconds': t['estimated_run_s'], 'license': program_license(prov, t) + license_note(t),
                     'tiers': tiers(t['id'], prov, catalogs), 'needs': needs(t, files, prov, directory), 'from': 'another folder' if name in use else ''})
    return rows, warnings


def render(rows):
    lines = []
    for key, label in CATEGORIES:
        part = sorted((r for r in rows if r['category'] == key), key=lambda r: r['title'].lower())
        if not part:
            continue
        lines += ['### %s' % label, '', '| Test | What it measures | Platforms | About how long | License | Catalog | It needs |', '|---|---|---|---|---|---|---|']
        for r in part:
            cats = ', '.join(CATALOG_NAMES.get(t, t) for t in r['tiers'])
            plats = ', '.join(PLATFORM_NAMES.get(p, p) for p in r['platforms'])
            lines.append('| **%s**<br>`%s` %s | %s | %s | %s (%s) | %s | %s | %s |' % (
                r['title'], r['id'], r['version'], r['measures'].replace('|', '/'), plats, minutes(r['seconds']), length_class(r['seconds']),
                r['license'], cats, '; '.join(r['needs']) if r['needs'] else 'nothing special'))
        lines.append('')
    return '\n'.join(lines).rstrip() + '\n'


def counts(rows):
    c = {}
    for r in rows:
        for t in r['tiers']:
            c[t] = c.get(t, 0) + 1
    return c


def main():
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument('--tests', required=True)
    ap.add_argument('--catalogs')
    ap.add_argument('--policy')
    ap.add_argument('--use', action='append')
    ap.add_argument('--write')
    args = ap.parse_args()
    rows, warnings = build(args)
    table = render(rows)
    for w in warnings:
        print('warning:', w, file=sys.stderr)
    c = counts(rows)
    print('%d tests: %s' % (len(rows), ', '.join('%s %d' % (CATALOG_NAMES.get(k, k), v) for k, v in sorted(c.items()))), file=sys.stderr)
    if not args.write:
        sys.stdout.write(table)
        return
    text = open(args.write).read()
    a, b = text.find(BEGIN), text.find(END)
    if a < 0 or b < a:
        sys.exit('%s has no pair of marker lines:\n%s\n%s' % (args.write, BEGIN, END))
    with open(args.write, 'w') as f:
        f.write(text[:a + len(BEGIN)] + '\n\n' + table + '\n' + text[b:])


if __name__ == '__main__':
    main()
