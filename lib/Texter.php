<?php
namespace FreePBX\modules\Opencallback;

use FreePBX\modules\Opencallback\Sms\ProviderInterface;

/**
 * Sends texts: decides whether a number may be texted, fills in the message, keeps the log, and
 * remembers numbers that opted out or turned out to be landlines.
 */
class Texter
{
    /** After the text service fails to answer, no text is tried for this long. */
    const DOWN_SECONDS = 60;

    private $store;
    private $provider;
    private $clock;
    private $downUntil = 0;

    public function __construct(Store $store, ?ProviderInterface $provider = null, ?ClockInterface $clock = null)
    {
        $this->store = $store;
        $this->provider = $provider;
        $this->clock = $clock ?: new SystemClock();
    }

    public function setProvider(?ProviderInterface $provider = null)
    {
        $this->provider = $provider;
    }

    /** May this profile text this number at all? */
    public function canText(array $profile, $number)
    {
        if (empty($profile['texts']) || $number === '' || $number === null) {
            return false;
        }
        if (!$this->provider || $this->store->setting('sms_from', '') === '') {
            return false;
        }
        if (trim($profile['text_patterns']) === '') {
            if (strpos($number, '+' . Phone::callingCode($profile['country'])) !== 0) {
                return false;
            }
        } elseif (!Phone::matchesAny($number, $profile['text_patterns'])) {
            return false;
        }
        return $this->store->numberStatus($number) === '';
    }

    /**
     * Send one of the profile's messages (msg_<kind>).
     *
     * @return bool true when the provider took the text
     */
    public function send(array $profile, $callId, $number, $kind, array $values = [])
    {
        if (!$this->canText($profile, $number)) {
            return false;
        }
        $values += ['brand' => $profile['brand'], 'number' => $profile['public_number']];
        $body = trim(ltrim(Template::render($profile['msg_' . $kind] ?? '', $values), ': '));
        if ($body === '') {
            return false;
        }
        $r = $this->sendRaw($number, $body);
        if (!empty($r['skipped'])) {
            return false;
        }
        $this->store->logText($callId, 'out', $number, $kind, $body, $r['ok'] ? 'sent' : 'failed', $r['sid'], $r['error']);
        if (!$r['ok'] && ($r['class'] === 'optout' || $r['class'] === 'landline')) {
            $this->store->setNumberStatus($number, $r['class']);
        }
        return $r['ok'];
    }

    /** call back text id => [times asked, when last asked] */
    private $asked = [];

    /**
     * Ask the provider what became of recent texts. A text that never arrived because the number
     * cannot get texts marks the number, unless a text has reached it before.
     */
    public function checkDeliveries()
    {
        if (!$this->provider || !method_exists($this->provider, 'status')) {
            return;
        }
        $now = $this->clock->now();
        foreach ($this->store->textsAwaitingDelivery($now - 600) as $t) {
            list($times, $last) = $this->asked[$t['id']] ?? [0, 0];
            $wait = $times === 0 ? 10 : 30;
            if ($times >= 6 || $now - max($last, $t['at']) < $wait) {
                continue;
            }
            $this->asked[$t['id']] = [$times + 1, $now];
            try {
                $r = $this->provider->status($t['sid']);
            } catch (\Exception $e) {
                continue;
            }
            if ($r['state'] === 'delivered') {
                $this->store->setTextStatus($t['id'], 'delivered');
                $this->store->markDelivered($t['number']);
                unset($this->asked[$t['id']]);
            } elseif ($r['state'] === 'failed') {
                $this->store->setTextStatus($t['id'], 'undelivered');
                if ($r['class'] === 'landline' && !$this->store->everDelivered($t['number'])) {
                    $this->store->setNumberStatus($t['number'], 'landline');
                } elseif ($r['class'] === 'optout') {
                    $this->store->setNumberStatus($t['number'], 'optout');
                }
                unset($this->asked[$t['id']]);
            }
        }
        foreach ($this->asked as $id => $a) {
            if ($now - $a[1] > 900) {
                unset($this->asked[$id]);
            }
        }
    }

    /** Send a text as it is, with no checks and no log. */
    public function sendRaw($number, $body)
    {
        $from = $this->store->setting('sms_from', '');
        if (!$this->provider || $from === '') {
            return ['ok' => false, 'sid' => '', 'error' => 'texts are not set up', 'class' => 'error'];
        }
        $now = $this->clock->now();
        if ($now < $this->downUntil) {
            return ['ok' => false, 'sid' => '', 'error' => 'held back: the text service did not answer', 'class' => 'down',
                'skipped' => true];
        }
        try {
            $r = $this->provider->send($from, $number, $body);
        } catch (\Exception $e) {
            $r = ['ok' => false, 'error' => $e->getMessage(), 'class' => 'down'];
        }
        $r += ['ok' => false, 'sid' => '', 'error' => '', 'class' => empty($r['ok']) ? 'error' : ''];
        if (!$r['ok'] && $r['class'] === 'down') {
            // Each try can take seconds. Do not make everyone else wait on a service that is not answering.
            $this->downUntil = $now + self::DOWN_SECONDS;
        }
        return $r;
    }
}
