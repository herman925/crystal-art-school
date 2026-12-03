"""Build the site-specific Account form from the exact Tutor Free 4.1.3 template."""
import argparse
import hashlib
from pathlib import Path

SOURCE = "e7108deaf2d8d182dc5476fc4f66974e8c77db95004b297cd1c131f0ee56883b"
RESULT = "4db1b09d8285e3f532e47b5306ab2a013868982f906a90c6fa05e65754f3392c"

parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument("source", type=Path, help="Tutor templates/dashboard/account/settings/account.php")
parser.add_argument("output", type=Path, help="new output file in a staging directory")
args = parser.parse_args()
original = args.source.read_bytes()
if hashlib.sha256(original).hexdigest() != SOURCE:
    parser.error("source differs from the reviewed Tutor Free 4.1.3 template")

# Line positions refer only to the pinned source. Keep its layout and final newline intact.
lines = original.decode("utf-8").split("\n")
lines[64] = lines[64].rstrip()
hint = "->placeholder( __( 'e.g. +44 20 7946 0123', 'hello-elementor-child' ) )"
validation = (
    '"register(\'phone_number\', { validate: (value) => '
    '!value || '
    '(value === " . '
    "wp_json_encode( (string) $default_values['phone_number'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . "
    '" && '
    '/^[\\\\+]?[(]?[0-9]{3}[)]?[-\\\\s\\\\.]?[0-9]{3}[-\\\\s\\\\.]?[0-9]{4,6}$/im.test(value)) || '
    '/^(?=(?:[^0-9]*[0-9]){7,15}[^0-9]*$)\\\\+?[0-9 .()-]+$/.test(value) || '
    '\'Enter 7 to 15 digits; spaces, dots, hyphens and brackets are allowed.\' } )"'
)
for index, replacement in ((314, hint), (317, validation)):
    lines[index] = lines[index][:len(lines[index]) - len(lines[index].lstrip())] + replacement

result = "\n".join(lines).encode("utf-8")
if hashlib.sha256(result).hexdigest() != RESULT:
    parser.error("generated template differs from the released Account override")
with args.output.open("xb") as target:
    target.write(result)
