"""Creates a Phoromatic test schedule through the web UI, the way Dave would, containing a private test.

usage: schedule_via_ui.py private/hello-bench [--run-now-only]
Prints 'OK listed' if the add-test list offered the private test, 'OK schedule <id>' once it was added and a
run-now was requested. Needs QC_PORT, QC_USER, QC_PASS (set by run.sh).
"""
import http.cookiejar
import os
import re
import sys
import urllib.parse
import urllib.request

base = 'http://127.0.0.1:%s/' % os.environ['QC_PORT']
test = sys.argv[1]
run_now_only = '--run-now-only' in sys.argv[2:]
jar = http.cookiejar.CookieJar()
op = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar))


def get(q):
    return op.open(base + '?' + q, timeout=60).read().decode('utf-8', 'replace')


def post(q, fields):
    return op.open(base + '?' + q, data=urllib.parse.urlencode(fields, doseq=True).encode(), timeout=60).read().decode('utf-8', 'replace')


get('')
post('login', {'username': os.environ['QC_USER'], 'password': os.environ['QC_PASS']})
page = get('sched')
systems = re.findall(r'name="run_on_systems\[\]" value="(\w+)"', page)
title = 'qc-private-' + os.urandom(3).hex()
token = re.search(r'name="token_submit" value="([^"]+)"', page).group(1)
fields = {'token_submit': token, 'schedule_title': title, 'schedule_description': 'qc', 'run_on_systems[]': systems, 'schedule_hour': '3', 'schedule_minute': '0', 'run_priority': '100'}
if not run_now_only:
    fields['days_active[]'] = ['0', '1', '2', '3', '4', '5', '6']
# With every day ticked the schedule is also due by date (any time after 03:00), so a client runs it twice: once by date, once by the
# run-now trigger. --run-now-only ticks no day (ActiveOn NULL), so the run-now trigger is the only thing that runs it: one run per
# schedule, which a harness that stops the client after the first result can rely on.
post('sched', fields)
# The new schedule is found in the "Active Test Schedules" list (<a href="?schedules/ID"><li>TITLE<br />...)
m = re.search(r'\?schedules/(\d+)"[^>]*>\s*(?:<li>)?\s*' + re.escape(title), get('schedules'))
if not m:
    print('FAIL could not find the new schedule in the schedules list')
    sys.exit(1)
sid = m.group(1)
page = get('schedules/' + sid)
token = re.search(r'name="token_submit" value="([^"]+)"', page).group(1)
# A new schedule is offered no Phoronix test until a server administrator offers that engine again
post('server_settings', {'token_submit': token, 'pts_engine': 'offered'})
page = get('schedules/' + sid)
if re.search(r'<option value="%s' % re.escape(test), page):
    print('OK listed')
else:
    print('FAIL %s missing from the add-test list' % test)
post('schedules/' + sid, {'token_submit': token, 'add_to_schedule_select_test': test})
if test not in get('schedules/' + sid):
    print('FAIL test not added to schedule')
    sys.exit(1)
post('schedules/' + sid, {'token_submit': token, 'do_manual_test_run': '1'})
print('OK schedule', sid)
