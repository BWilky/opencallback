<?php
use FreePBX\modules\Opencallback\Phone;

test('a ten-digit North American number becomes +1', function () {
    eq('+16045551234', Phone::e164('604-555-1234', 'CA'));
    eq('+16045551234', Phone::e164('(604) 555 1234', 'US'));
});

test('an eleven-digit North American number keeps its 1', function () {
    eq('+16045551234', Phone::e164('16045551234', 'US'));
});

test('a number that already has a plus is kept', function () {
    eq('+442079460958', Phone::e164('+44 20 7946 0958', 'US'));
});

test('the international dialling prefix is dropped', function () {
    eq('+442079460958', Phone::e164('011442079460958', 'US'));
    eq('+16045551234', Phone::e164('0016045551234', 'GB'));
});

test('a national number loses its leading zero outside North America', function () {
    eq('+442079460958', Phone::e164('02079460958', 'GB'));
    eq('+61491570156', Phone::e164('0491570156', 'AU'));
});

test('a number already carrying its country code is recognised', function () {
    eq('+442079460958', Phone::e164('442079460958', 'GB'));
});

test('hidden, internal and incomplete numbers give nothing', function () {
    eq('', Phone::e164('anonymous', 'US'));
    eq('', Phone::e164('', 'US'));
    eq('', Phone::e164('101', 'US'));
    eq('', Phone::e164('5551234', 'US'));
    eq('', Phone::e164('0045551234', 'US'));
    eq('', Phone::e164('+1604555', 'US'));
});

test('an unknown country falls back to the United States', function () {
    eq('+16045551234', Phone::e164('6045551234', 'ZZ'));
});

test('digits strips everything but digits', function () {
    eq('16045551234', Phone::digits('+1 (604) 555-1234'));
});

test('dial patterns follow Asterisk letters', function () {
    ok(Phone::matches('6045551234', 'NXXNXXXXXX'));
    ok(!Phone::matches('0045551234', 'NXXNXXXXXX'));
    ok(!Phone::matches('604555123', 'NXXNXXXXXX'));
    ok(!Phone::matches('60455512345', 'NXXNXXXXXX'));
    ok(Phone::matches('16045551234', '_1NXXNXXXXXX'));
    ok(Phone::matches('1045', 'Z0XX'));
    ok(!Phone::matches('0045', 'Z0XX'));
});

test('dial patterns support sets and wildcards', function () {
    ok(Phone::matches('7045', '[1-37]XXX'));
    ok(!Phone::matches('4045', '[1-37]XXX'));
    ok(Phone::matches('0111234', '011.'));
    ok(!Phone::matches('011', '011.'));
    ok(Phone::matches('011', '011!'));
    ok(Phone::matches('+16045551234', '+1NXXNXXXXXX'));
});

test('a list of patterns matches when any line matches', function () {
    $list = "NXXNXXXXXX\n 1NXXNXXXXXX \n\n";
    ok(Phone::matchesAny('16045551234', $list));
    ok(Phone::matchesAny('6045551234', $list));
    ok(!Phone::matchesAny('911', $list));
});

test('an empty list of patterns allows any number', function () {
    ok(Phone::matchesAny('911', ''));
    ok(Phone::matchesAny('911', " \n "));
});

test('the calling code of a country can be looked up', function () {
    eq('1', Phone::callingCode('CA'));
    eq('44', Phone::callingCode('GB'));
    eq('1', Phone::callingCode('nowhere'));
});

test('a number can be written the way it is dialled inside its own country', function () {
    eq('6045551234', Phone::national('+16045551234', 'CA'));
    eq('02079460958', Phone::national('+442079460958', 'GB'));
    eq('0491570156', Phone::national('+61491570156', 'AU'));
});

test('a number from another country is written with the international prefix', function () {
    eq('011442079460958', Phone::national('+442079460958', 'US'));
    eq('0016045551234', Phone::national('+16045551234', 'GB'));
});

test('the number to dial follows the format the profile asks for', function () {
    eq('16045551234', Phone::dialString('16045551234', 'asis', 'CA'));
    eq('6045551234', Phone::dialString('16045551234', 'national', 'CA'));
    eq('+16045551234', Phone::dialString('6045551234', 'e164', 'CA'));
    eq('16045551234', Phone::dialString('6045551234', 'digits', 'CA'));
    eq('101', Phone::dialString('101', 'e164', 'CA'), 'something that is not a full number is left as it is');
});
