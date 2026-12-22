<?php
/* Finding out, after a text was sent, whether it arrived. */
use FreePBX\modules\Opencallback\Texter;

class StatusSms extends FakeSms
{
    /** sid => [state, class] */
    public $states = [];
    public $asked = [];

    public function status($sid)
    {
        $this->asked[] = $sid;
        return $this->states[$sid] ?? ['state' => 'pending', 'class' => ''];
    }
}

function deliveryRig()
{
    $h = new Harness();
    $sms = new StatusSms();
    $texter = new Texter($h->store, $sms, $h->clock);
    return [$h, $sms, $texter];
}

test('a text that arrived is marked delivered', function () {
    list($h, $sms, $texter) = deliveryRig();
    $p = $h->store->profile($h->profileId);
    $texter->send($p, null, '+16045550001', 'status', ['place' => 2]);
    $sms->states['SM1'] = ['state' => 'delivered', 'class' => ''];
    $h->clock->t += 15;
    $texter->checkDeliveries();
    eq('delivered', $h->store->recentTexts()[0]['status']);
});

test('a text to a landline marks the number so it is not tried again', function () {
    list($h, $sms, $texter) = deliveryRig();
    $p = $h->store->profile($h->profileId);
    $texter->send($p, null, '+16045550001', 'status', ['place' => 2]);
    $sms->states['SM1'] = ['state' => 'failed', 'class' => 'landline'];
    $h->clock->t += 15;
    $texter->checkDeliveries();
    eq('undelivered', $h->store->recentTexts()[0]['status']);
    eq('landline', $h->store->numberStatus('+16045550001'));
    ok(!$texter->canText($p, '+16045550001'));
});

test('a number that has had a text delivered is not written off after one failure', function () {
    list($h, $sms, $texter) = deliveryRig();
    $p = $h->store->profile($h->profileId);
    $texter->send($p, null, '+16045550001', 'status', ['place' => 2]);
    $sms->states['SM1'] = ['state' => 'delivered', 'class' => ''];
    $h->clock->t += 15;
    $texter->checkDeliveries();
    $texter->send($p, null, '+16045550001', 'status', ['place' => 1]);
    $sms->states['SM2'] = ['state' => 'failed', 'class' => 'landline'];
    $h->clock->t += 15;
    $texter->checkDeliveries();
    eq('', $h->store->numberStatus('+16045550001'));
});

test('a text still on its way is asked about again later, but not for ever', function () {
    list($h, $sms, $texter) = deliveryRig();
    $p = $h->store->profile($h->profileId);
    $texter->send($p, null, '+16045550001', 'status', ['place' => 2]);
    $texter->checkDeliveries();
    eq([], $sms->asked, 'too soon to ask');
    $h->clock->t += 15;
    $texter->checkDeliveries();
    $texter->checkDeliveries();
    eq(1, count($sms->asked), 'not asked twice in a row');
    $h->clock->t += 30;
    $texter->checkDeliveries();
    eq(2, count($sms->asked));
    $h->clock->t += 3600;
    $texter->checkDeliveries();
    eq(2, count($sms->asked), 'given up');
});

test('a provider that cannot say what happened is left alone', function () {
    $h = new Harness();
    $texter = new Texter($h->store, $h->sms, $h->clock);
    $p = $h->store->profile($h->profileId);
    $texter->send($p, null, '+16045550001', 'status', ['place' => 2]);
    $h->clock->t += 15;
    $texter->checkDeliveries();
    eq('sent', $h->store->recentTexts()[0]['status']);
});

test('the count of texts tells those that went out from those that did not', function () {
    list($h, $sms, $texter) = deliveryRig();
    $p = $h->store->profile($h->profileId);
    $start = $h->clock->now();
    $texter->send($p, null, '+16045550001', 'status', ['place' => 2]);
    $texter->send($p, null, '+16045550002', 'status', ['place' => 3]);
    $texter->send($p, null, '+16045550003', 'status', ['place' => 4]);
    $sms->failFor['+16045550004'] = 'error';
    $texter->send($p, null, '+16045550004', 'status', ['place' => 5]);
    $sms->states['SM1'] = ['state' => 'delivered', 'class' => ''];
    $sms->states['SM2'] = ['state' => 'failed', 'class' => 'error'];
    $h->clock->t += 15;
    $texter->checkDeliveries();
    eq(['sent' => 2, 'failed' => 2], $h->store->textCounts($start));
});

test('with no text provider set up, nothing is tried and nothing is logged as failed', function () {
    $h = new Harness();
    $texter = new Texter($h->store, null, $h->clock);
    $p = $h->store->profile($h->profileId);
    ok(!$texter->canText($p, '+16045550001'));
    ok(!$texter->send($p, null, '+16045550001', 'status', ['place' => 2]));
    eq([], $h->store->recentTexts());
});

test('with no number to send from, nothing is tried', function () {
    $h = new Harness();
    $h->store->setSetting('sms_from', '');
    $texter = new Texter($h->store, $h->sms, $h->clock);
    ok(!$texter->canText($h->store->profile($h->profileId), '+16045550001'));
});
