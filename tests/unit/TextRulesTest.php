<?php
use FreePBX\modules\Opencallback\TextRules;

function rules(array $over = [])
{
    return $over + ['first_after' => 300, 'min_gap' => 900, 'min_places' => 2, 'comeback_place' => 3, 'max_texts' => 10];
}

function waiter(array $over = [])
{
    return $over + ['joined_at' => 1000, 'texts_sent' => 0, 'last_text_at' => null, 'last_text_place' => null,
        'first_text_sent' => 0, 'comeback_sent' => 0];
}

test('no text before the first wait has passed', function () {
    eq(null, TextRules::onHold(waiter(), 13, rules(), 1000 + 299));
});

test('the first text goes out once the wait has passed', function () {
    eq('first', TextRules::onHold(waiter(), 13, rules(), 1000 + 300));
});

test('no first text for someone already near the front', function () {
    eq(null, TextRules::onHold(waiter(), 3, rules(), 1000 + 900));
});

test('a moving-up text needs the gap and enough places', function () {
    $s = waiter(['first_text_sent' => 1, 'texts_sent' => 1, 'last_text_at' => 2000, 'last_text_place' => 13]);
    eq(null, TextRules::onHold($s, 9, rules(), 2000 + 899), 'gap not passed');
    eq(null, TextRules::onHold($s, 12, rules(), 2000 + 900), 'moved one place only');
    eq('moving', TextRules::onHold($s, 11, rules(), 2000 + 900));
});

test('no moving-up text once the per-call limit is used', function () {
    $s = waiter(['first_text_sent' => 1, 'texts_sent' => 10, 'last_text_at' => 2000, 'last_text_place' => 13]);
    eq(null, TextRules::onHold($s, 9, rules(), 9999));
});

test('the come-back text ignores the gap and the limit', function () {
    $s = waiter(['first_text_sent' => 1, 'texts_sent' => 10, 'last_text_at' => 2000, 'last_text_place' => 5]);
    eq('comeback', TextRules::onHold($s, 3, rules(), 2001));
});

test('the come-back text goes out once', function () {
    $s = waiter(['first_text_sent' => 1, 'texts_sent' => 3, 'last_text_at' => 2000, 'last_text_place' => 3,
        'comeback_sent' => 1]);
    eq(null, TextRules::onHold($s, 2, rules(), 9999));
});

test('no come-back text for someone who never got a first text', function () {
    eq(null, TextRules::onHold(waiter(), 2, rules(), 9999));
});

test('a saved place gets a moving-up text by the same gap and places', function () {
    $s = waiter(['first_text_sent' => 1, 'texts_sent' => 1, 'last_text_at' => 2000, 'last_text_place' => 8]);
    eq(null, TextRules::saved($s, 7, rules(), 2000 + 900));
    eq(null, TextRules::saved($s, 5, rules(), 2000 + 100));
    eq('cb_moving', TextRules::saved($s, 6, rules(), 2000 + 900));
});

test('a saved place gets no moving-up text before its first text or past the limit', function () {
    eq(null, TextRules::saved(waiter(), 2, rules(), 9999));
    $s = waiter(['first_text_sent' => 1, 'texts_sent' => 10, 'last_text_at' => 2000, 'last_text_place' => 8]);
    eq(null, TextRules::saved($s, 2, rules(), 9999));
});
