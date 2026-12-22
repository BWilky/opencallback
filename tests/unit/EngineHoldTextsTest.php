<?php
/* Texts to callers who are waiting on the line. */

function fiveWaiting(Harness $h)
{
    $u = [];
    foreach ([1, 2, 3, 4, 5] as $i) {
        $u[$i] = $h->join('604555000' . $i);
    }
    return $u;
}

test('a caller far back gets a first text with their place once they have waited long enough', function () {
    $h = new Harness();
    fiveWaiting($h);
    $h->tick(299);
    eq([], $h->texts());
    $h->tick(1);
    $t = $h->texts('+16045550005');
    eq(1, count($t));
    contains('number 5', $t[0]);
    contains('Acme', $t[0]);
});

test('callers at or ahead of the come-back place get no first text', function () {
    $h = new Harness();
    fiveWaiting($h);
    $h->tick(400);
    eq([], $h->texts('+16045550001'));
    eq([], $h->texts('+16045550003'));
    eq(1, count($h->texts('+16045550004')));
});

test('texts are sent from the number in the settings', function () {
    $h = new Harness();
    fiveWaiting($h);
    $h->tick(300);
    eq('+16045550100', $h->sms->sent[0]['from']);
});

test('a moving-up text waits for the gap and for enough places', function () {
    $h = new Harness(['comeback_place' => 1]);
    $u = fiveWaiting($h);
    $h->tick(300);
    $h->answer($u[1]);
    $h->tick(900);
    eq(1, count($h->texts('+16045550005')), 'moved one place only');
    $h->answer($u[2]);
    $h->tick(1);
    $t = $h->texts('+16045550005');
    eq(2, count($t));
    contains('number 3', $t[1]);
});

test('the come-back text goes out when a texted caller nears the front', function () {
    $h = new Harness();
    $u = fiveWaiting($h);
    $h->tick(300);
    $h->answer($u[1]);
    $h->tick(1);
    $t = $h->texts('+16045550004');
    eq(2, count($t));
    contains('number 3', $t[1]);
    contains('come back', strtolower($t[1]));
    $h->answer($u[2]);
    $h->tick(1);
    eq(2, count($h->texts('+16045550004')), 'only one come-back text');
});

test('no texts when the profile has texts switched off', function () {
    $h = new Harness(['texts' => 0]);
    fiveWaiting($h);
    $h->tick(600);
    eq([], $h->texts());
});

test('no texts when on-the-line texts are switched off', function () {
    $h = new Harness(['hold_texts' => 0]);
    fiveWaiting($h);
    $h->tick(600);
    eq([], $h->texts());
});

test('no texts for a queue that has no profile', function () {
    $h = new Harness();
    foreach ([1, 2, 3, 4, 5] as $i) {
        $h->join('604555000' . $i, null, null, '500');
    }
    $h->tick(600);
    eq([], $h->texts());
});

test('numbers from other countries are not texted unless the profile allows them', function () {
    $h = new Harness();
    fiveWaiting($h);
    $h->join('+442079460958');
    $h->tick(600);
    eq([], $h->texts('+442079460958'));

    $h = new Harness(['text_patterns' => "+1NXXNXXXXXX\n+44."]);
    fiveWaiting($h);
    $h->join('+442079460958');
    $h->tick(600);
    eq(1, count($h->texts('+442079460958')));
});

test('hidden numbers are not texted', function () {
    $h = new Harness();
    fiveWaiting($h);
    $h->join('anonymous');
    $h->tick(600);
    eq(2, count($h->texts()), 'only callers 4 and 5');
});

test('the place in a text counts saved places ahead', function () {
    $h = new Harness(['comeback_place' => 1, 'agents' => 'none', 'call_at_place' => 1]);
    $a = $h->join('6045550001');
    $b = $h->join('6045550002');
    $c = $h->join('6045550003');
    $h->tick(60);
    $h->requestCallback($b);
    $h->tick(240);
    contains('number 3', $h->lastText('+16045550003'));
});

test('a caller who is answered gets no more texts', function () {
    $h = new Harness(['comeback_place' => 1]);
    $u = fiveWaiting($h);
    $h->tick(300);
    $h->answer($u[5]);
    $h->answer($u[1]);
    $h->answer($u[2]);
    $h->tick(2000);
    eq(1, count($h->texts('+16045550005')));
});

test('a number that the provider says opted out is not texted again', function () {
    $h = new Harness(['comeback_place' => 1, 'min_gap' => 10, 'min_places' => 1]);
    $u = fiveWaiting($h);
    $h->sms->failFor['+16045550005'] = 'optout';
    $h->tick(300);
    unset($h->sms->failFor['+16045550005']);
    $h->answer($u[1]);
    $h->tick(60);
    eq([], $h->texts('+16045550005'));
    eq('optout', $h->store->numberStatus('+16045550005'));
});

test('a landline is remembered and skipped on the next call', function () {
    $h = new Harness();
    fiveWaiting($h);
    $h->sms->failFor['+16045550005'] = 'landline';
    $h->tick(300);
    eq('landline', $h->store->numberStatus('+16045550005'));
    unset($h->sms->failFor['+16045550005']);
    $again = $h->join('6045550005');
    $h->tick(600);
    eq([], $h->texts('+16045550005'));
});

test('sent texts are kept in the log with the call they belong to', function () {
    $h = new Harness();
    $u = fiveWaiting($h);
    $h->tick(300);
    $rows = $h->store->textsForCall($h->call($u[5])['id']);
    eq(1, count($rows));
    eq('out', $rows[0]['direction']);
    eq('first', $rows[0]['kind']);
    eq('sent', $rows[0]['status']);
});

test('when one number is in line twice, only the call nearer the front is texted', function () {
    $h = new Harness(['comeback_place' => 1]);
    $h->join('6045550001');
    $h->join('6045550009');
    $h->join('6045550003');
    $h->join('6045550009');
    $h->tick(300);
    $t = $h->texts('+16045550009');
    eq(1, count($t));
    contains('number 2', $t[0]);
});

test('someone who rings again soon is not texted again until the gap has passed', function () {
    $h = new Harness(['comeback_place' => 1, 'first_after' => 60, 'min_gap' => 900, 'rescue' => 0]);
    $h->join('6045550001');
    $first = $h->join('6045550002');
    $h->tick(60);
    eq(1, count($h->texts('+16045550002')));
    $h->hangup($first);
    $h->join('6045550002');
    $h->tick(120);
    eq(1, count($h->texts('+16045550002')), 'the wait has passed but the gap has not');
    $h->tick(800);
    eq(2, count($h->texts('+16045550002')));
});
