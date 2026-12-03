"""Exercise the same on-disk inspection with tiny synthetic files in CI."""
from hashlib import sha256
from pathlib import Path
from tempfile import TemporaryDirectory
import unittest

from preflight import check, PLUGINS


class PreflightTest(unittest.TestCase):
    def test_patched_pair_then_mixed_pair_and_old_core(self):
        with TemporaryDirectory() as tmp:
            root = Path(tmp)

            def put(path, data):
                path = root / path
                path.parent.mkdir(parents=True, exist_ok=True)
                path.write_text(data)
                return sha256(data.encode()).hexdigest()

            core = "wp-includes/version.php"
            put(core, "$wp_version = '7.1.5';")
            for plugin in ("tutor", "tutor-pro"):
                put(PLUGINS / plugin / f"{plugin}.php", " * Version: 4.1.3\n")
            baseline = {"wordpress": "7.1.5", "tutor": "4.1.3", "tutor-pro": "4.1.3",
                        "order_ids": "after", "sha256": {}}
            pins = {}
            for name in ("Course", "Utils"):
                path = f"classes/{name}.php"
                target = PLUGINS / "tutor" / path
                pins[path] = {"before": put(target, "stock " + name), "after": put(target, "patched " + name)}

            self.assertEqual([], check(baseline, pins, root, []))
            put(core, "$wp_version = '7.1.3';")
            utils = "classes/Utils.php"
            actual = put(PLUGINS / "tutor" / utils, "stock Utils")
            self.assertEqual(check(baseline, pins, root, []), [
                "wordpress: expected 7.1.5, found 7.1.3",
                f"tutor/{utils}: expected {pins[utils]['after']}, found {actual}",
            ])


if __name__ == "__main__":
    unittest.main()
