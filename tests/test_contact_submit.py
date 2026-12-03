"""Contact delivery logic with a stubbed wp_mail; never loads WordPress or sends email."""
import json
from pathlib import Path
import subprocess
import unittest

ROOT = Path(__file__).resolve().parents[1]
INC = ROOT / "wp-content/themes/hello-elementor-child/inc"


class ContactSubmitTests(unittest.TestCase):
    def request(self, posts=None, **options):
        payload = {"cas_contact_nonce": "valid", "name": "Visitor", "email": "visitor@example.test",
                   "message": "A course question.\nThank you!", "website": ""}
        changes = options.pop("changes", {})
        payload.update(changes)
        requests = options.pop("requests", [{"post": payload}])
        if posts is not None:
            requests = [{"post": post} for post in posts]
        result = subprocess.run(
            ["php", str(ROOT / "tests/fixtures/contact_harness.php"), str(INC / "cas-contact.php")],
            input=json.dumps({"requests": requests, **options}), text=True, capture_output=True,
            timeout=10, check=True,
        )
        self.assertEqual(result.stderr, "")
        data = json.loads(result.stdout)
        self.assertTrue(data["no_cache"])
        return data

    def test_sends_to_shared_setting_with_visitor_reply_to(self):
        data = self.request(changes={"name": "O'Brien & 李", "message": "First line\nC:\\paint & sketch",
                                     "to": "attacker@example.test"}, recipient="studio@example.test")
        self.assertTrue(data["responses"][0]["success"])
        self.assertEqual(data["mails"], [{"to": "studio@example.test",
            "subject": "Message from O'Brien & 李 via the website",
            "body": "Name: O'Brien & 李\nEmail: visitor@example.test\n\nFirst line\nC:\\paint & sketch",
            "headers": ["Content-Type: text/plain; charset=UTF-8", "Reply-To: visitor@example.test"]}])
        self.assertEqual(set(data["hooks"]), {"wp_ajax_cas_contact_submit", "wp_ajax_nopriv_cas_contact_submit"})
        self.assertEqual(data["writes"][0]["ttl"], 3600)
        self.assertNotIn("192.0.2.1", data["writes"][0]["key"])

    def test_mail_failure_does_not_claim_success(self):
        data = self.request(mail_result=False)
        self.assertEqual(data["responses"][0]["status"], 503)
        self.assertFalse(data["responses"][0]["success"])
        self.assertIn("could not be sent", data["responses"][0]["data"]["message"])

    def test_invalid_fields_and_header_injection_never_reach_mail(self):
        cases = [{"name": " "}, {"message": "\n "}, {"email": "bad"},
                 {"email": "visitor@example.test\r\nBcc: attacker@example.test"},
                 {"name": ["Visitor"]}, {"email": ["visitor@example.test"]},
                 {"message": ["hello"]}, {"website": [""]}, {"website": "https://spam.test"},
                 {"name": "n" * 201}, {"email": "x" * 255}, {"message": "x" * 10001}]
        for changes in cases:
            with self.subTest(changes=str(changes)[:90]):
                data = self.request(changes=changes)
                self.assertEqual(data["responses"][0]["status"], 400)
                self.assertEqual(data["mails"], [])
                self.assertEqual(data["writes"], [])

    def test_nonce_and_method_are_required(self):
        for nonce in ("", "expired", ["valid"]):
            data = self.request(changes={"cas_contact_nonce": nonce})
            self.assertEqual(data["responses"][0]["status"], 403)
            self.assertEqual(data["mails"], [])
        for method in ("GET", "PUT", "HEAD"):
            data = self.request(requests=[{"method": method, "post": {}}])
            self.assertEqual(data["responses"][0]["status"], 405)
            self.assertEqual(data["mails"], [])

    def test_rate_limit_counts_failures_and_ignores_forwarded_header(self):
        post = {"cas_contact_nonce": "valid", "name": "Visitor", "email": "visitor@example.test", "message": "Question"}
        requests = [{"post": post, "forwarded": f"198.51.100.{i}"} for i in range(6)]
        requests.append({"post": post, "ip": "192.0.2.2"})
        for mail_result in (True, False):
            with self.subTest(mail_result=mail_result):
                data = self.request(requests=requests, mail_result=mail_result)
                self.assertEqual(data["responses"][5]["status"], 429)
                self.assertEqual(len(data["mails"]), 6)
                self.assertNotEqual(data["responses"][6]["status"], 429)

    def test_invalid_destination_never_falls_back_to_another_address(self):
        for address in ("", "bad", "a@example.test\r\nBcc: b@example.test", ["a@example.test"]):
            with self.subTest(address=address):
                data = self.request(recipient=address)
                self.assertEqual(data["responses"][0]["status"], 503)
                self.assertEqual(data["mails"], [])


if __name__ == "__main__":
    unittest.main()
