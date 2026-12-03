'use strict';
// Exercise the PHP-generated registration callback with Tutor's true/string contract.
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const template = process.argv[2] || 'wp-content/themes/hello-elementor-child/inc/tutor-overrides/account-4.1.3.php';
const php = `function wp_json_encode($v,$flags=0){return json_encode($v,$flags);} $s=file_get_contents($argv[1]); $start=strpos($s,chr(34)."register(",strpos($s,"->name( 'phone_number' )")); $end=strpos($s,chr(10),$start); $line=trim(substr($s,$start,$end-$start)); $default_values=['phone_number'=>$argv[2]]; eval('$x = '.$line.';'); print $x;`;
function rule(initial) {
  const expression = execFileSync('php', ['-r', php, template, initial], {encoding:'utf8'});
  let rules;
  const register = (name, value) => { assert.equal(name, 'phone_number'); rules = value; };
  Function('register', expression)(register);
  return rules.validate;
}
const legacy = '123\t456\t7890';
const validate = rule(legacy);
for (const input of [legacy, '', '21234567', '+44 20 7946 0123', '(202) 555-0123', '123.456.7890']) assert.equal(validate(input), true, 'expected accepted');
for (const input of ['123\t456\t7891', '123', 'abcdefg', '-------', '123+4567', '1234567890123456', '1234567\n']) assert.equal(typeof validate(input), 'string', 'expected message');
assert.equal(typeof rule('abc')( 'abc'), 'string', 'previously invalid legacy is not grandfathered');
assert.equal(typeof rule("123'\t456\t7890")("123'\t456\t7890"), 'string', 'quoted values cannot escape expression');
console.log('Tutor callback contract: legacy, clear, valid and invalid cases passed.');
