#!/usr/bin/env python3
"""Makes fixtures/b10_compare_cases.json for b10_compare_unit.php: the inputs of phoromatic_compare::compare(), what the wording table says for each, and the numbers
the software-impact study's impact_calc.py (the oracle) gives for the same sessions.

    python3 b10_compare_oracle.py /path/to/impact_calc.py

The oracle is not part of this repository; the JSON it made is, so the PHP test needs only that. The numbers are made by the oracle's own functions (session_value, welch,
compare_measure, slowdown_pct, t_ppf); the grouping into sessions here is by construction (each session is written out), not by reading the input back."""
import importlib.util
import json
import math
import os
import sys

spec = importlib.util.spec_from_file_location('impact_calc', sys.argv[1])
oc = importlib.util.module_from_spec(spec)
spec.loader.exec_module(oc)

HERE = os.path.dirname(os.path.abspath(__file__))
T0 = 1800000000


def r(x):   # round half away from zero, as PHP does
    return int(math.floor(abs(x) + 0.5)) * (1 if x >= 0 else -1)


# the suite: three headline tests, a fourth, and a meter test first (it must not count among the three)
SUITE = [('benchy/quiet-window', 'Quiet window', 'LIB', True), ('benchy/t1', 'Compress', 'LIB', False), ('benchy/t2', 'Score', 'HIB', False),
         ('benchy/t3', 'Render', 'LIB', False), ('benchy/t4', 'Extra', 'LIB', False)]
PHOTO = [('benchy/photocraft', 'PhotoCraft', 'HIB', False)]
ENV = {'os_build': '26200.1234', 'power_source': 'ac', 'power_mode': 'balanced', 'office': None, 'edge': '143.0.1', 'locked': False}
STAMPS = (((0.998, 1.0, 1.002)), ((1.001, 0.999, 1.0)))


def trials_for(v, k):
    return [round(v * f, 6) for f in STAMPS[k % 2]]


def session(boot, day, values, iters=2, status=None, env=None, suite=SUITE, first_it=1, fresh=True):
    """One session: `iters` iterations after one boot, each with the test values (a dict ref -> session value) as three trials."""
    out = []
    for k in range(iters):
        tests = []
        for ref, title, better, meter in suite:
            tests.append({'ref': ref, 'title': title, 'better': better, 'meter': meter, 'trials': trials_for(values[ref], k)})
        e = dict(ENV)
        e.update(env or {})
        out.append({'iteration': first_it + k, 'status': (status or {}).get(k, 'counted'), 'reason': None, 'boot_id': boot, 'boot_on': T0 + day * 86400, 'fresh': fresh,
                    'env': e, 'tests': tests})
    return out


def loop(no, its, **over):
    l = {'no': no, 'label': 'x', 'kind': 'restart', 'system_id': 'pc1', 'machine_id': 'm1', 'tests_sha256': 'abc', 'engine': '0.19.0', 'cpu': 'cpu-a', 'gpu': 'gpu-a',
         'memory_mb': 32768, 'iterations': its}
    l.update(over)
    return l


def steady(level, noise, n, scale=1.0):
    return [level * scale * (1 + d / 100.0) for d in noise[:n]]


def values_for(t1, others=100.0):
    """The sessions' values for each test: t1 as given, the rest near `others`"""
    return t1


NOISE = [0.0, 0.4, -0.3, 0.2, -0.1, 0.3, -0.2, 0.1]


def mk(without_t1, with_t1, *, late=None, day0=0, suite=SUITE, iters=2):
    """Sides from lists of the first headline test's session values; the other tests follow it in their own units. Returns (sides, sessions spec for the oracle)."""
    spec = {'without': [], 'with': []}
    sides = {'without': [], 'with': []}
    day = day0
    n = 0
    for side, vals in (('without', without_t1), ('with', with_t1), ('without', late or [])):
        its = []
        for v in vals:
            n += 1
            day += 1
            boot = '%s-%d' % (side, n)
            values = {'benchy/quiet-window': 5.0 + v / 100.0, 'benchy/t1': v, 'benchy/t2': 1000.0 * 100.0 / v, 'benchy/t3': 50.0 + (v - 100.0) * 0.1, 'benchy/t4': v * 2.0,
                      'benchy/photocraft': 2600.0 * 100.0 / v}
            its += session(boot, day, values, iters=iters, suite=suite, first_it=len(its) + 1)
            spec[side].append({'boot': boot, 'day': day, 'values': values, 'its': iters})
        if vals:
            sides[side].append(loop(len(sides['without']) + len(sides['with']) + 1, its))
    return sides, spec


def oracle(spec, suite, better_of, refs=None):
    """The oracle's numbers for each test from the session spec"""
    out = {}
    for ref, title, better, meter in suite:
        a, b = [], []
        for side, lst in (('without', a), ('with', b)):
            for s in spec[side]:
                its = [oc.session_value(trials_for(s['values'][ref], k)) for k in range(s['its'])]
                lst.append((s['day'], oc.mean(its)))
        row = {'na': len(a), 'nb': len(b), 'without_value': math.exp(oc.mean([v for _d, v in a])), 'with_value': math.exp(oc.mean([v for _d, v in b]))}
        if len(a) >= 2 and len(b) >= 2:
            av, bv = [v for _d, v in a], [v for _d, v in b]
            m = oc.compare_measure(ref, av, bv, better, 2)
            w = oc.welch(av, bv)
            row.update({'slower_pct': m['point'], 'low_pct': m['lo'], 'high_pct': m['hi'], 'se': w['se'], 'df': w['df']})
        elif len(a) >= 1 and len(b) >= 1:
            row['slower_pct'] = oc.slowdown_pct(oc.mean([v for _d, v in b]) - oc.mean([v for _d, v in a]), better)
        out[ref] = row
    return out


CASES = []


def add(name, sides, spec, suite=SUITE, **expect):
    better = {s[0]: s[2] for s in suite}
    CASES.append({'name': name, 'sides': sides, 'oracle': oracle(spec, suite, better) if spec else {}, 'expect': expect})


def pct(a, b, better):
    return oc.slowdown_pct(math.log(b / a), better)


# ---- the wording: "Slower by X% (a to b)" or "Faster by ..." and nothing else (headline test = benchy/t1, lower is better) ----
RANGE = '\\([0-9\u2212]+(\\.[0-9])? to [0-9\u2212]+(\\.[0-9])?\\)$'
BASE = steady(100.0, NOISE, 5)

s, sp = mk(BASE, steady(107.0, NOISE, 5))
add('slower', s, sp, state='compared', ref='benchy/t1', case='slower', headline_re=r'^Slower by [0-9]+(\.[0-9])?% ' + RANGE, meter=['benchy/quiet-window'],
    headlines=['benchy/t1', 'benchy/t2', 'benchy/t3'], more=['benchy/t4'], sessions={'without': 5, 'with': 5})

s, sp = mk(BASE, steady(96.0, NOISE, 5))
add('faster', s, sp, state='compared', ref='benchy/t1', case='faster', headline_re=r'^Faster by [0-9]+(\.[0-9])?% ' + RANGE)

s, sp = mk(BASE, steady(100.0, NOISE[::-1], 5))
add('no change reads as a percentage too', s, sp, state='compared', ref='benchy/t1', headline_re=r'^(Slower|Faster) by 0\.[0-9]% ' + RANGE)

s, sp = mk([100, 112, 91, 105, 96], [101, 110, 93, 104, 97])
add('a noisy PC still shows only the percentage', s, sp, state='compared', ref='benchy/t1', headline_re=r'^(Slower|Faster) by [0-9]+(\.[0-9])?% ' + RANGE)

s, sp = mk(steady(100.0, [0.0, 0.05, -0.05, 0.02, -0.02], 5), steady(100.4, [0.0, 0.02, -0.02, 0.01, -0.01], 5))
add('a point that rounds to 0% shows a decimal', s, sp, state='compared', ref='benchy/t1', case='slower', headline_re=r'^Slower by 0\.[0-9]% \(0\.[0-9] to 0\.[0-9]\)$')

s, sp = mk(steady(100.0, [0.0, 0.01, -0.01, 0.005, -0.005], 5), steady(102.0, [0.0, 0.01, -0.01, 0.005, -0.005], 5))
add('a range whose ends round to the same number shows a decimal', s, sp, state='compared', ref='benchy/t1', case='slower', headline_re=r'^Slower by [0-9]\.[0-9]% \([0-9]\.[0-9] to [0-9]\.[0-9]\)$')

s, sp = mk(steady(100.0, [0.0, 0.05, -0.05, 0.02, -0.02], 5), steady(98.5, [0.0, 0.05, -0.05, 0.02, -0.02], 5))
add('faster under 3%', s, sp, state='compared', ref='benchy/t1', case='faster', headline_re=r'^Faster by [0-9]+(\.[0-9])?% ' + RANGE)

# higher is better (benchy/t2 is a score): the same 7% on the timing is a 7% drop in the score, slower for both
s, sp = mk(BASE, steady(107.0, NOISE, 5))
add('a score that fell reads slower', s, sp, state='compared', ref='benchy/t2', case='slower', headline_re=r'^Slower by [0-9]+(\.[0-9])?% ' + RANGE)

# a "More scores" test has the same wording
add('more scores read the same way', s, sp, state='compared', more_ref='benchy/t4', more_re=r'^Slower by [0-9]+(\.[0-9])?% ' + RANGE)

# fewer than 2 sessions on a side: the percentage, no range; no verdict about restarts
s, sp = mk(BASE[:1], steady(107.0, NOISE, 3))
add('one restart without, three with: no range', s, sp, state='compared', ref='benchy/t1', case='slower', headline_re=r'^Slower by [0-9]+(\.[0-9])?%$', sessions={'without': 1, 'with': 3})
s, sp = mk(BASE[:2], steady(107.0, NOISE, 2))
add('two on each side: a range', s, sp, state='compared', ref='benchy/t1', case='slower', headline_re=r'^Slower by [0-9]+(\.[0-9])?% ' + RANGE)

# the 11% case: three runs a side, one restart a side: one session each, so the percentage alone (it is the same restart, not three)
photo_without = [{'iteration': 1 + k, 'status': 'counted', 'reason': None, 'boot_id': 'a', 'boot_on': T0, 'fresh': True, 'env': dict(ENV),
                  'tests': [{'ref': 'benchy/photocraft', 'title': 'PhotoCraft', 'better': 'HIB', 'meter': False, 'trials': [v]}]} for k, v in enumerate([2608.0, 2601.0, 2596.0])]
photo_with = [{'iteration': 1 + k, 'status': 'counted', 'reason': None, 'boot_id': 'b', 'boot_on': T0 + 3600, 'fresh': True, 'env': dict(ENV),
               'tests': [{'ref': 'benchy/photocraft', 'title': 'PhotoCraft', 'better': 'HIB', 'meter': False, 'trials': [v]}]} for k, v in enumerate([2293.0, 2342.0, 2281.0])]
add('3 runs a side after one restart each: one session, no range', {'without': [loop(1, photo_without)], 'with': [loop(2, photo_with)]},
    None,
    suite=PHOTO, state='compared', ref='benchy/photocraft', sessions={'without': 1, 'with': 1}, headline_re=r'^Slower by 1[0-3]%$')

# the same three against three, but each on its own restart: now there is a range
sides = {'without': [], 'with': []}
spec = {'without': [], 'with': []}
n = 0
for side, vals in (('without', [2608.0, 2601.0, 2596.0]), ('with', [2293.0, 2342.0, 2281.0])):
    its = []
    for v in vals:
        n += 1
        its += session('%s-%d' % (side, n), n, {'benchy/photocraft': v}, suite=PHOTO, first_it=len(its) + 1)
        spec[side].append({'boot': '%s-%d' % (side, n), 'day': n, 'values': {'benchy/photocraft': v}, 'its': 2})
    sides[side].append(loop(len(sides['without']) + len(sides['with']) + 1, its))
add('PhotoCraft 11% with a restart for each run', sides, spec, suite=PHOTO, state='compared', ref='benchy/photocraft', case='slower', headline_re=r'^Slower by 1[0-3]% \(')

# two loops after one restart are one session; the iterations of both are in its value
s, sp = mk(BASE, steady(107.0, NOISE, 5))
extra = session('without-1', 1, {'benchy/quiet-window': 5.0, 'benchy/t1': 100.0, 'benchy/t2': 1000.0, 'benchy/t3': 50.0, 'benchy/t4': 200.0}, first_it=1)
s['without'].append(loop(9, extra))
add('two loops after one restart are one session', s, None, state='compared', sessions={'without': 5, 'with': 5})

# left out: practice, failed, not fresh, no boot, a deleted result, one iteration on another power mode, an interrupted one with the PC's own reason
s, sp = mk(BASE, steady(107.0, NOISE, 5), iters=3)
w = s['without'][0]['iterations']
w[0]['status'] = 'practice'
w[3]['status'] = 'failed'
w[6]['fresh'] = False
w[9]['boot_id'] = ''
w[12]['status'] = 'result_deleted'
w[1]['status'] = 'left_out'
w[1]['reason'] = 'wake_during_test'
h = s['with'][0]['iterations']
h[4]['env']['power_mode'] = 'performance'
add('what is left out and why', s, None, state='compared', sessions={'without': 5, 'with': 5},
    left_out={'practice': 1, 'failed': 1, 'not_fresh': 1, 'no_boot': 1, 'result_deleted': 1, 'left_out': 1, 'setup_power_mode': 1})

# one by one: a single iteration on another setup is left out and the comparison goes on
s, sp = mk(BASE, steady(107.0, NOISE, 5))
for it in s['with'][0]['iterations'][-2:]:
    it['env']['power_source'] = 'battery'
add('a different iteration is left out, not refused', s, None, state='compared', sessions={'without': 5, 'with': 4}, left_out={'setup_power_source': 2})

# the sides as a whole differ: said as a fact, the percentages are still there
for fact, val, say in (('power_mode', 'best_performance', ['Power plan changed: Balanced to Best performance']), ('os_build', '26200.9999', ['Windows build changed: 26200.1234 to 26200.9999']),
                       ('power_source', 'battery', ['AC adapter unplugged']), ('edge', '144.0.0', ['Edge changed: 143.0.1 to 144.0.0']), ('locked', True, ['Screen locked']),
                       ('office', '16.0.1', ['Office changed: Not installed to 16.0.1'])):
    s, sp = mk(BASE, steady(107.0, NOISE, 5))
    for it in s['with'][0]['iterations']:
        it['env'][fact] = val
    add('differs: ' + fact, s, None, state='compared', differences=say, ref='benchy/t1', headline_re=r'^Slower by ')

# what differs outright
for field, val, say in (('machine_id', 'm2', ['These are different PCs']), ('tests_sha256', 'zzz', ['The test list changed']), ('kind', 'session', ['One side restarted the PC and the other did not']),
                        ('engine', '0.20.0', ['Engine changed: 0.19.0 to 0.20.0']), ('cpu', 'cpu-b', ['CPU changed']), ('gpu', 'gpu-b', ['Graphics changed']), ('memory_mb', 16384, ['Memory changed: 32 GB to 16 GB'])):
    s, sp = mk(BASE, steady(107.0, NOISE, 5))
    s['with'][0][field] = val
    add('differs outright: ' + field, s, None, state='compared', differences=say)

# an iteration on another setup is left out with a fact for its reason
s, sp = mk(BASE, steady(107.0, NOISE, 5))
for it in s['with'][0]['iterations'][-2:]:
    it['env']['power_source'] = 'battery'
add('left out: AC adapter unplugged during this run', s, None, state='compared', differences=[], left_reason='AC adapter unplugged during this run.')

# a side with nothing usable
s, sp = mk(BASE, steady(107.0, NOISE, 5))
for it in s['with'][0]['iterations']:
    it['status'] = 'failed'
add('a side with every run failed: no percentage', s, None, state='compared', no_headline=True, differences=[], sessions={'without': 5, 'with': 0})

TPPF = [[p, df, oc.t_ppf(p, df)] for p in (0.975, 0.80, 0.6, 0.9995) for df in (2.0, 3.7, 4.0, 7.3, 12.0, 29.5, 120.0)]
json.dump({'tppf': TPPF, 'note': 'made by b10_compare_oracle.py from impact_calc.py; see that script', 'cases': CASES}, open(os.path.join(HERE, 'fixtures', 'b10_compare_cases.json'), 'w'), separators=(',', ':'), sort_keys=True)
print(len(CASES), 'cases')
