"""B10 checkpoint 2.1: phoromatic_compare, the comparison math and wording. Runs b10_compare_unit.php in the server container (the class alone: no database, no
network); the numbers it is held to were made by the study's impact_calc.py (see b10_compare_oracle.py)."""
import unittest

from v2_helpers import srv_sh


class TestCompareMath(unittest.TestCase):
    def test_unit_checks(self):
        out = srv_sh('php /bench/tests/private-repo/b10_compare_unit.php 2>&1 | head -c 60000')
        fails = [l for l in out.splitlines() if 'FAIL' in l or l.startswith('        |') or 'Fatal' in l or 'Warning' in l or 'Deprecated' in l]
        self.assertEqual(fails, [], '\n'.join(fails[:30]))
        self.assertIn(' passed, 0 failed', out)


if __name__ == '__main__':
    unittest.main()
