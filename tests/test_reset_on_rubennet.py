import importlib.util
import json
from pathlib import Path
import tempfile
import unittest


ROOT = Path(__file__).resolve().parents[1]
SPEC = importlib.util.spec_from_file_location(
    'reset_on_rubennet', ROOT / 'ops/network-notify/reset-on-rubennet.py'
)
reset = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(reset)
UUID = '11111111-1111-4111-8111-111111111111'


class OneTimeResetTest(unittest.TestCase):
    def setUp(self):
        self.directory = tempfile.TemporaryDirectory()
        self.addCleanup(self.directory.cleanup)
        self.path = Path(self.directory.name) / 'state.json'
        reset.write_state(self.path, {'status': 'pending', 'profile_uuid': UUID, 'ssid': 'RubenNET'})
        self.calls = 0

    def run_reset(self):
        self.calls += 1

    def status(self):
        return json.loads(self.path.read_text())['status']

    def test_other_network_and_profile_do_not_reset(self):
        for active in (None, (UUID, 'Other'), ('00000000-0000-0000-0000-000000000000', 'RubenNET')):
            self.assertEqual(reset.process(self.path, lambda: active, self.run_reset), 'pending')
        self.assertEqual(self.calls, 0)
        self.assertEqual(self.status(), 'pending')

    def test_matching_profile_resets_once(self):
        active = lambda: (UUID, 'RubenNET')
        self.assertEqual(reset.process(self.path, active, self.run_reset), 'complete')
        self.assertEqual(reset.process(self.path, active, self.run_reset), 'complete')
        self.assertEqual(self.calls, 1)
        self.assertEqual(self.status(), 'complete')

    def test_failure_is_recorded_and_not_retried(self):
        def fail():
            self.calls += 1
            raise RuntimeError('reset failed')
        active = lambda: (UUID, 'RubenNET')
        with self.assertRaises(RuntimeError):
            reset.process(self.path, active, fail)
        self.assertEqual(self.status(), 'failed')
        self.assertEqual(reset.process(self.path, active, self.run_reset), 'failed')
        self.assertEqual(self.calls, 1)

    def test_interrupted_reset_does_not_run_again(self):
        reset.write_state(self.path, {'status': 'started', 'profile_uuid': UUID, 'ssid': 'RubenNET'})
        self.assertEqual(reset.process(self.path, lambda: (UUID, 'RubenNET'), self.run_reset), 'started')
        self.assertEqual(self.calls, 0)

    def test_unsafe_state_is_rejected(self):
        self.path.chmod(0o644)
        with self.assertRaises(RuntimeError):
            reset.process(self.path, lambda: (UUID, 'RubenNET'), self.run_reset)
        self.assertEqual(self.calls, 0)


if __name__ == '__main__':
    unittest.main()
