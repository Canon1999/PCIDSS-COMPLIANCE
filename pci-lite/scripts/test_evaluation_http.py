"""Test the harness without starting Laravel. No real credentials or network."""
import base64
import unittest
from evaluation_http import TokenParser, totp, require

class HarnessTest(unittest.TestCase):
    def test_rfc6238_sha1_vector_reduced_to_six_digits(self):
        # Public RFC test vector (not a credential).
        seed = base64.b32encode(b"12345678901234567890").decode()
        self.assertEqual(totp(seed, 59 // 30), "287082")

    def test_csrf_parser(self):
        parser = TokenParser()
        parser.feed('<input type="hidden" name="_token" value="synthetic">')
        self.assertEqual(parser.token, "synthetic")

    def test_guard_fails_closed(self):
        with self.assertRaises(RuntimeError):
            require(False, "synthetic error")

if __name__ == "__main__":
    unittest.main()
