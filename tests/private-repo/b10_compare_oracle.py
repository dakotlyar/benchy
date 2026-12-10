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
        # sessions that are 'later without' belong to a later group: the spec marks them by day order; the check is made by the caller
        if len(a) >= 3 and len(b) >= 3:
            av, bv = [v for _d, v in a], [v for _d, v in b]
            m = oc.compare_measure(ref, av, bv, better)
            w = oc.welch(av, bv)
            row.update({'slower_pct': m['point'], 'low_pct': m['lo'], 'high_pct': m['hi'], 'noticed_raw': m['noticed'], 'se': w['se'], 'df': w['df'], 't975': w['t975'], 't80': w['t80']})
            last_with = max(d for d, _v in b)
            early = [v for d, v in a if d < last_with]
            late = [v for d, v in a if d > last_with]
            if len(early) >= 3 and len(late) >= 3:
                row['confirm_pct'] = oc.slowdown_pct(oc.welch(early, late)['diff'], better)
        out[ref] = row
    return out


CASES = []


def add(name, sides, spec, suite=SUITE, **expect):
    better = {s[0]: s[2] for s in suite}
    CASES.append({'name': name, 'sides': sides, 'oracle': oracle(spec, suite, better) if spec else {}, 'expect': expect})


def pct(a, b, better):
    return oc.slowdown_pct(math.log(b / a), better)


# ---- the wording table, one case per row (headline test = benchy/t1, lower is better) ----
BASE = steady(100.0, NOISE, 5)

s, sp = mk(BASE, steady(107.0, NOISE, 5))
add('slower, not confirmed yet', s, sp, state='compared', ref='benchy/t1', case='slower_unconfirmed', second_line='Not confirmed yet',
    headline_re=r'^Slower by [0-9]+(\.[0-9])?% \([0-9]+(\.[0-9])? to [0-9]+(\.[0-9])?\)$', meter=['benchy/quiet-window'], headlines=['benchy/t1', 'benchy/t2', 'benchy/t3'], more=['benchy/t4'], sessions={'without': 5, 'with': 5})

s, sp = mk(BASE, steady(107.0, NOISE, 5), late=steady(100.0, NOISE[::-1], 3))
add('slower, confirmed by the later without sessions', s, sp, state='compared', ref='benchy/t1', case='slower_confirmed', second_line=None,
    headline_re=r'^Slower by [0-9]+(\.[0-9])?% \([0-9]+(\.[0-9])? to [0-9]+(\.[0-9])?\)$', sessions={'without': 8, 'with': 5})

s, sp = mk(BASE, steady(111.0, NOISE, 5), late=steady(111.0, NOISE[::-1], 3))
add('the confirming check fails: this PC changed by itself', s, sp, state='compared', ref='benchy/t1', case='changed_by_itself',
    headline='Can\'t tell: this PC changed by itself', second_line_re=r'^The two "without" sides differ by 1[01]%, so the software isn\'t the only thing that changed\.$')

s, sp = mk(BASE, steady(101.8, [0.0, 0.05, -0.05, 0.02, -0.02], 5))
add('slower under 3%', s, sp, state='compared', ref='benchy/t1', case='slower_small', headline_re=r'^Slower by [0-9]+(\.[0-9])?% \([0-9]+(\.[0-9])? to [0-9]+(\.[0-9])?\), but it could be the night$',
    second_line='Two nights can differ by this much with nothing installed.')

s, sp = mk(BASE, steady(100.0, NOISE[::-1], 5))
add('no measurable difference', s, sp, state='compared', ref='benchy/t1', case='no_difference', headline_re='^No measurable difference \\((\u2212[0-9]+|[0-9]+|\\+[0-9]+) to (\u2212[0-9]+|[0-9]+|\\+[0-9]+)\\)$',
    second_line='We would have noticed about 3% or more.')

s, sp = mk([100, 112, 91, 105, 96], [101, 110, 93, 104, 97])
add('this PC varies too much', s, sp, state='compared', ref='benchy/t1', case='varies', headline='Can\'t tell: this PC varies too much', second_line_re=r'^Its speed changed by up to [0-9]+% from one restart to the next\.$')

s, sp = mk(BASE, steady(96.0, NOISE, 5))
add('faster by 3% or more, not confirmed yet', s, sp, state='compared', ref='benchy/t1', case='faster_unconfirmed', headline_re=r'^Faster by [0-9]+(\.[0-9])?% \([0-9]+(\.[0-9])? to [0-9]+(\.[0-9])?\)$', second_line='Not confirmed yet')

s, sp = mk(BASE, steady(96.0, NOISE, 5), late=steady(100.0, NOISE[::-1], 3))
add('faster, confirmed', s, sp, state='compared', ref='benchy/t1', case='faster_confirmed', headline_re=r'^Faster by [0-9]+(\.[0-9])?% \([0-9]+(\.[0-9])? to [0-9]+(\.[0-9])?\)$', second_line='Check this: new software rarely speeds a PC up.')

s, sp = mk(BASE, steady(90.0, NOISE, 5), late=steady(90.0, NOISE[::-1], 3))
add('faster, the confirming check fails', s, sp, state='compared', ref='benchy/t1', case='changed_by_itself', headline='Can\'t tell: this PC changed by itself')

s, sp = mk(steady(100.0, [0.0, 0.05, -0.05, 0.02, -0.02], 5), steady(100.4, [0.0, 0.02, -0.02, 0.01, -0.01], 5))
add('a point that rounds to 0% shows a decimal', s, sp, state='compared', ref='benchy/t1', case='slower_small', headline_re=r'^Slower by 0\.[0-9]% \(0\.[0-9] to 0\.[0-9]\), but it could be the night$')

s, sp = mk(steady(100.0, [0.0, 0.01, -0.01, 0.005, -0.005], 5), steady(102.0, [0.0, 0.01, -0.01, 0.005, -0.005], 5))
add('a range whose ends round to the same number shows a decimal', s, sp, state='compared', ref='benchy/t1', case='slower_small', headline_re=r'^Slower by [0-9]\.[0-9]% \([0-9]\.[0-9] to [0-9]\.[0-9]\), but it could be the night$')

s, sp = mk(steady(100.0, [0.0, 0.05, -0.05, 0.02, -0.02], 5), steady(98.5, [0.0, 0.05, -0.05, 0.02, -0.02], 5))
add('faster under 3%', s, sp, state='compared', ref='benchy/t1', case='faster_small', headline_re=r'^Faster by [0-9]+(\.[0-9])?% \([0-9]+(\.[0-9])? to [0-9]+(\.[0-9])?\), but it could be the night$',
    second_line='Two nights can differ by this much with nothing installed.')

# higher is better (benchy/t2 is a score): the same 7% on the timing is a 7% drop in the score, slower for both
s, sp = mk(BASE, steady(107.0, NOISE, 5))
add('a score that fell reads slower', s, sp, state='compared', ref='benchy/t2', case='slower_unconfirmed', headline_re=r'^Slower by [0-9]+(\.[0-9])?% \([0-9]+(\.[0-9])? to [0-9]+(\.[0-9])?\)$')

# fewer than 3 sessions on a side
s, sp = mk(BASE[:1], steady(107.0, NOISE, 3))
add('one restart without, three with', s, sp, state='not_enough', headline='Not enough restarts: 1 of 3 without, 3 of 3 with', sessions={'without': 1, 'with': 3})
s, sp = mk(BASE[:2], steady(107.0, NOISE, 2))
add('two on each side', s, sp, state='not_enough', headline='Not enough restarts: 2 of 3 on each side')

# the 11% case: three runs a side, one restart a side
photo_without = [{'iteration': 1 + k, 'status': 'counted', 'reason': None, 'boot_id': 'a', 'boot_on': T0, 'fresh': True, 'env': dict(ENV),
                  'tests': [{'ref': 'benchy/photocraft', 'title': 'PhotoCraft', 'better': 'HIB', 'meter': False, 'trials': [v]}]} for k, v in enumerate([2608.0, 2601.0, 2596.0])]
photo_with = [{'iteration': 1 + k, 'status': 'counted', 'reason': None, 'boot_id': 'b', 'boot_on': T0 + 3600, 'fresh': True, 'env': dict(ENV),
               'tests': [{'ref': 'benchy/photocraft', 'title': 'PhotoCraft', 'better': 'HIB', 'meter': False, 'trials': [v]}]} for k, v in enumerate([2293.0, 2342.0, 2281.0])]
CASES.append({'name': 'the 11% case: 3 runs a side, one restart a side', 'sides': {'without': [loop(1, photo_without)], 'with': [loop(2, photo_with)]}, 'oracle': {},
              'expect': {'state': 'not_enough', 'headline': 'Not enough restarts: 1 of 3 on each side', 'sessions': {'without': 1, 'with': 1}, 'no_verdicts': True,
                         'by_trials_wrong': 'Slower by 11% (8 to 14)'}})

# the same three against three, but each on its own restart: now it is a comparison, and 11% is what it says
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
add('PhotoCraft 11% with a restart for each run', sides, spec, suite=PHOTO, state='compared', ref='benchy/photocraft', case='slower_unconfirmed', headline_re=r'^Slower by 1[0-3]% \(')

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

# refused: the sides as a whole differ
for fact, val, end in (('power_mode', 'performance', 'the power mode changed'), ('os_build', '26200.9999', 'the Windows build changed'), ('power_source', 'battery', 'the power source changed'),
                       ('edge', '144.0.0', 'Edge changed'), ('locked', True, 'the PC was locked on one side only')):
    s, sp = mk(BASE, steady(107.0, NOISE, 5))
    for it in s['with'][0]['iterations']:
        it['env'][fact] = val
    add('refused: ' + fact, s, None, state='refused', headline='Can\'t compare: ' + end, refusal=fact)

# refused outright
for field, val, end in (('machine_id', 'm2', 'these are different PCs'), ('tests_sha256', 'zzz', 'the test list changed'), ('kind', 'session', 'one side restarted the PC and the other did not'),
                        ('engine', '0.20.0', 'Benchy was updated'), ('cpu', 'cpu-b', 'the processor changed'), ('gpu', 'gpu-b', 'the graphics changed'), ('memory_mb', 16384, 'the memory size changed')):
    s, sp = mk(BASE, steady(107.0, NOISE, 5))
    s['with'][0][field] = val
    add('refused outright: ' + field, s, None, state='refused', headline='Can\'t compare: ' + end, refusal=field)

# a refused difference wins over too few restarts (more restarts would not help)
s, sp = mk(BASE[:1], steady(107.0, NOISE, 3))
for it in s['with'][0]['iterations']:
    it['env']['power_mode'] = 'performance'
add('refused before not enough', s, None, state='refused', headline='Can\'t compare: the power mode changed', refusal='power_mode')

# a side with nothing usable
s, sp = mk(BASE, steady(107.0, NOISE, 5))
for it in s['with'][0]['iterations']:
    it['status'] = 'failed'
add('a side with every run failed', s, None, state='not_enough', headline='Not enough restarts: 3 of 3 without, 0 of 3 with', sessions={'without': 5, 'with': 0})

TPPF = [[p, df, oc.t_ppf(p, df)] for p in (0.975, 0.80, 0.6, 0.9995) for df in (2.0, 3.7, 4.0, 7.3, 12.0, 29.5, 120.0)]
json.dump({'tppf': TPPF, 'note': 'made by b10_compare_oracle.py from impact_calc.py; see that script', 'cases': CASES}, open(os.path.join(HERE, 'fixtures', 'b10_compare_cases.json'), 'w'), separators=(',', ':'), sort_keys=True)
print(len(CASES), 'cases')
