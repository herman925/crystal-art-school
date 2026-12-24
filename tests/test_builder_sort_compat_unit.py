#!/usr/bin/env python3
"""PREPARED isolated negative guard cases; actual Review executes, Development syntax-checks only.
The PHP harness deliberately does NOT bootstrap WP/Tutor or override a live plugin version.
"""
import json
from pathlib import Path
import subprocess
import unittest

ROOT = Path(__file__).resolve().parents[1]
MODULE = ROOT / "wp-content/themes/hello-elementor-child/inc/cas-content-builder.php"
HARNESS = ROOT / "tests/fixtures/builder-sort-compat-harness.php"


class BuilderSortCompatibilityUnit(unittest.TestCase):
    def test_actual_version_source_pins_and_prewrite_live_validator_are_explicit(self):
        source = MODULE.read_text()
        pairs_block = source.split("function cas_builder_supported_tutor_pairs", 1)[1].split("/** Pin the implementation", 1)[0]
        compatible = source.split("function cas_builder_sort_compatible", 1)[1].split("/** Only a fully checked", 1)[0]
        self.assertIn("'4.1.3'", pairs_block)
        self.assertIn("'4.2.4'", pairs_block)
        self.assertIn("isset( $supported[ $version ] )", compatible)
        self.assertIn("$version !== $header_version", compatible)
        pins = json.loads((ROOT / "tools/vendor-patches/tutor-4.1.3-native-order-ids.json").read_text())
        for version in ("before", "after"):
            self.assertIn(f"'{pins['classes/Course.php'][version]}' => '{pins['classes/Utils.php'][version]}'", pairs_block)
        self.assertIn(
            "'71ec9f2dbb3525402d5a6adcb2426e2590c7983ffe034050d970b362bd70d4ad' => '4a7a44d7a96c3c52f55c37f534316e9b54c131459e839ce904a5c1bf53601b50'",
            pairs_block,
            "verified live Tutor 4.2.4 Course.php => Utils.php pair must be pinned",
        )
        validate = source.split("function cas_builder_validate_content_order", 1)[1].split("/** The same vendor saver", 1)[0]
        self.assertLess(validate.index("cas_builder_sort_compatible"), validate.index("->get_course_contents"))
        self.assertIn("$validator->invoke( new \\TUTOR\\Course( false )", validate)
        early = source.split("/** Resolve curriculum ownership", 1)[0]
        self.assertIn("cas_builder_assert_course_sort( $id )", early)

    def test_unsupported_version_structure_or_context_stops_before_vendor_or_caller_write(self):
        for mode in (
            "unsupported_version",
            "unsupported_future_425",
            "unsupported_header_424",
            "unsupported_hashes_424",
            "unsupported_structure",
            "unsupported_context",
        ):
            with self.subTest(mode=mode):
                result = subprocess.run(["php", str(HARNESS), str(MODULE), mode], text=True, capture_output=True, timeout=30)
                self.assertEqual(result.returncode, 0, result.stderr)
                state = json.loads(result.stdout)
                self.assertEqual(state["status"], 503)
                self.assertEqual(state["before"], state["after"])
                self.assertEqual(state["native_getter_calls"], 0, "never call an unsupported vendor getter first")
                if mode in ("unsupported_version", "unsupported_future_425"):
                    self.assertEqual(state["context_reads"], 0, "version mismatch must reject before even probing request context")
                self.assertEqual(state["scope"], [])

    def test_enable_editor_qualifies_424_and_fails_closed_on_unverified_versions(self):
        res_ok = subprocess.run(["php", str(HARNESS), str(MODULE), "enable_editor_424"], text=True, capture_output=True, timeout=30)
        self.assertEqual(res_ok.returncode, 0, res_ok.stderr)
        state_ok = json.loads(res_ok.stdout)
        self.assertEqual(state_ok["status"], 200)
        self.assertTrue(state_ok["adapter_bound"])

        res_bad = subprocess.run(["php", str(HARNESS), str(MODULE), "enable_editor_425"], text=True, capture_output=True, timeout=30)
        self.assertEqual(res_bad.returncode, 0, res_bad.stderr)
        state_bad = json.loads(res_bad.stdout)
        self.assertEqual(state_bad["status"], 409)
        self.assertFalse(state_bad["adapter_bound"])


if __name__ == "__main__":
    unittest.main(verbosity=2)
