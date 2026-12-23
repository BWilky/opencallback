<?php
namespace FreePBX\modules\Opencallback;

/**
 * Writes the module's part of the dialplan when FreePBX rebuilds its configuration.
 *
 *   opencallback,<profile>   the destination: a caller asks for a call back
 *   ocb-request              ... and is taken through confirming the number
 *   ocb-dial / ocb-answered  the two ends of a call back
 *   ocb-spy / ocb-say        the two ends that tell a waiting caller their place
 *   ocb-join                 run as a call enters a linked queue: takes up a saved place, sets its priority
 *   ocb-front,<queue>        the destination that sends a call to the front of a queue
 *   ocb-prompts,<profile>    the recordings each profile uses
 */
class Dialplan
{
    /** Built-in recordings, used when a profile does not choose its own. */
    const PROMPTS = [
        'prompt_number' => ['OCB_P_NUMBER', 'ocb-enter-number'],
        'prompt_name' => ['OCB_P_NAME', 'ocb-record-name'],
        'prompt_confirmed' => ['OCB_P_CONFIRMED', 'ocb-confirmed'],
        'prompt_callback' => ['OCB_P_CALLBACK', 'ocb-callback'],
        'prompt_accept' => ['OCB_P_ACCEPT', 'ocb-accept'],
        'announcement' => ['OCB_P_ANNOUNCE', 'ocb-please-hold'],
        'prompt_callat' => ['OCB_P_CALLAT', 'ocb-we-will-call'],
        'prompt_confirm' => ['OCB_P_CONFIRM', 'ocb-confirm-or-change'],
        'prompt_confirm_only' => ['OCB_P_CONFIRMONLY', 'ocb-confirm'],
        'prompt_invalid' => ['OCB_P_INVALID', 'ocb-invalid-number'],
        'prompt_unavailable' => ['OCB_P_UNAVAILABLE', 'ocb-unavailable'],
        'prompt_returning' => ['OCB_P_RETURNING', 'ocb-returning'],
        'prompt_welcome' => ['OCB_P_WELCOME', 'ocb-welcome-back'],
        'prompt_cancelled' => ['OCB_P_CANCELLED', 'ocb-cancelled'],
    ];

    /**
     * @param object   $ext       FreePBX's dialplan object
     * @param array    $profiles  every profile
     * @param array    $queues    queue => profile id: queues whose entry gets the "take up a saved place" step
     * @param callable $recording turns a System Recording id into its file name ('' if unknown)
     */
    public static function generate($ext, array $profiles, array $queues, callable $recording)
    {
        if (!$profiles) {
            return;
        }
        foreach ($profiles as $p) {
            $id = (string) $p['id'];
            $ext->add('opencallback', $id, '', new \ext_noop('Open Queue Callback: ' . preg_replace('/[^\w .-]/', '', $p['name'])));
            $ext->add('opencallback', $id, '', new \ext_set('OCB_ID', $id));
            $ext->add('opencallback', $id, '', new \ext_goto('1', 's', 'ocb-request'));

            foreach (self::PROMPTS as $key => $prompt) {
                $file = $p[$key] ? (string) call_user_func($recording, $p[$key]) : '';
                $ext->add('ocb-prompts', $id, '', new \ext_set($prompt[0], $file !== '' ? $file : $prompt[1]));
            }
            $ext->add('ocb-prompts', $id, '', new \ext_set('OCB_RECORD', $p['recordname'] ? '1' : '0'));
            $ext->add('ocb-prompts', $id, '', new \ext_set('OCB_OTHER', $p['forcecid'] ? '0' : '1'));
            $ext->add('ocb-prompts', $id, '', new \ext_return());
        }
        $ext->add('opencallback', 'h', '', new \ext_hangup());

        self::request($ext);
        self::callback($ext);
        self::say($ext);
        self::join($ext);
        foreach ($queues as $q => $profileId) {
            if ($ext->section_exists('ext-queues')) {
                try {
                    // Index 1: straight after the queue's first step, before it works out its join message and position.
                    $ext->splice('ext-queues', (string) $q, 1, new \ext_gosub('1', 's', 'ocb-join', $q . ',' . $profileId));
                    self::front($ext, (string) $q);
                } catch (\Exception $e) {
                    // The queue no longer exists; nothing to hook.
                }
            }
        }
    }

    /**
     * The Front of queue destination: the call goes into the queue ahead of everyone who was not
     * sent to the front themselves. The join step then works out its exact priority, so callers
     * sent here stay in the order they arrived; if that step cannot run they still go in at the front.
     */
    private static function front($ext, $queue)
    {
        $c = 'ocb-front';
        $ext->add($c, $queue, '', new \ext_noop('Open Queue Callback: front of queue ' . $queue));
        $ext->add($c, $queue, '', new \ext_set('QUEUE_PRIO', (string) MovePlan::FRONT));
        $ext->add($c, $queue, '', new \ext_set('OCB_PLACED', 'front'));
        $ext->add($c, $queue, '', new \ext_goto('1', $queue, 'ext-queues'));
    }

    /** A caller has asked for a call back. */
    private static function request($ext)
    {
        $c = 'ocb-request';
        $e = 's';
        $ext->add($c, $e, '', new \ext_answer());
        $ext->add($c, $e, '', new \ext_set('OCB_TRIES', '0'));
        $ext->add($c, $e, '', new \ext_gosub('1', '${OCB_ID}', 'ocb-prompts'));
        $ext->add($c, $e, '', new \ext_set('OCB_OK', '0'));
        $ext->add($c, $e, '', new \ext_agi('opencallback.agi,request-init,${OCB_ID},${QUEUENUM},${QUEUEJOINTIME}'));
        $ext->add($c, $e, '', new \ext_gotoif('$["${OCB_OK}" != "1"]', 'unavailable,1'));
        $ext->add($c, $e, '', new \ext_gotoif('$["${OCB_DIAL}" = ""]', '${IF($["${OCB_OTHER}" = "1"]?enter:unavailable)},1'));
        $ext->add($c, $e, 'confirm', new \ext_set('OCB_TRIES', '$[${OCB_TRIES} + 1]'));
        $ext->add($c, $e, '', new \ext_gotoif('$[${OCB_TRIES} > 3]', 'back,1'));
        $ext->add($c, $e, '', new \ext_playback('${OCB_P_CALLAT}'));
        $ext->add($c, $e, '', new \ext_saydigits('${OCB_DIAL}'));
        $ext->add($c, $e, '', new \ext_read('OCB_KEY', '${IF($["${OCB_OTHER}" = "1"]?${OCB_P_CONFIRM}:${OCB_P_CONFIRMONLY})}', '1', '', '1', '6'));
        $ext->add($c, $e, '', new \ext_gotoif('$["${OCB_KEY}" = "1"]', 'commit,1'));
        $ext->add($c, $e, '', new \ext_gotoif('$["${OCB_KEY}" = "2" & "${OCB_OTHER}" = "1"]', 'enter,1'));
        $ext->add($c, $e, '', new \ext_gotoif('$["${OCB_KEY}" = "*"]', 'back,1'));
        $ext->add($c, $e, '', new \ext_goto('confirm'));

        $e = 'enter';
        $ext->add($c, $e, '', new \ext_set('OCB_TRIES', '$[${OCB_TRIES} + 1]'));
        $ext->add($c, $e, '', new \ext_gotoif('$[${OCB_TRIES} > 4]', 'back,1'));
        $ext->add($c, $e, '', new \ext_read('OCB_ENTERED', '${OCB_P_NUMBER}', '20', '', '1', '8'));
        $ext->add($c, $e, '', new \ext_gotoif('$["${OCB_ENTERED}" = "" | "${OCB_ENTERED}" = "*"]', 'back,1'));
        $ext->add($c, $e, '', new \ext_set('OCB_NUMOK', '0'));
        $ext->add($c, $e, '', new \ext_agi('opencallback.agi,request-number,${OCB_SESSION},${OCB_ENTERED}'));
        $ext->add($c, $e, '', new \ext_gotoif('$["${OCB_NUMOK}" = "1"]', 's,confirm'));
        $ext->add($c, $e, '', new \ext_playback('${OCB_P_INVALID}'));
        $ext->add($c, $e, '', new \ext_goto('1'));

        // Save the place first. Whatever happens after this (a name being recorded, a hang-up), it is kept.
        $e = 'commit';
        $ext->add($c, $e, '', new \ext_set('OCB_RECFILE', ''));
        $ext->add($c, $e, '', new \ext_set('OCB_OK', '0'));
        $ext->add($c, $e, '', new \ext_agi('opencallback.agi,request-commit,${OCB_SESSION},${OCB_DIAL}'));
        $ext->add($c, $e, '', new \ext_gotoif('$["${OCB_OK}" != "1"]', 'unavailable,1'));
        $ext->add($c, $e, '', new \ext_set('OCB_SAVED', '1'));
        $ext->add($c, $e, '', new \ext_gotoif('$["${OCB_RECORD}" != "1"]', 'thanks'));
        $ext->add($c, $e, '', new \ext_playback('${OCB_P_NAME}'));
        $ext->add($c, $e, '', new \ext_set('OCB_RECFILE', '${ASTSPOOLDIR}/opencallback/${OCB_SESSION}-${EPOCH}'));
        $ext->add($c, $e, '', new \ext_record('${OCB_RECFILE}.wav,3,10,k'));
        $ext->add($c, $e, '', new \ext_agi('opencallback.agi,request-name,${OCB_SESSION},${OCB_RECFILE}'));
        $ext->add($c, $e, '', new \ext_set('OCB_RECFILE', ''));
        $ext->add($c, $e, 'thanks', new \ext_playback('${OCB_P_CONFIRMED}'));
        $ext->add($c, $e, '', new \ext_hangup());

        $e = 'unavailable';
        $ext->add($c, $e, '', new \ext_playback('${OCB_P_UNAVAILABLE}'));
        $ext->add($c, $e, '', new \ext_goto('1', 'back'));

        // Back into the queue, at the place they had.
        $e = 'back';
        $ext->add($c, $e, '', new \ext_gotoif('$["${OCB_SESSION}" = "" | "${OCB_QUEUE}" = ""]', 'plain'));
        $ext->add($c, $e, '', new \ext_set('OCB_OK', '0'));
        $ext->add($c, $e, '', new \ext_agi('opencallback.agi,return,${OCB_SESSION}'));
        $ext->add($c, $e, '', new \ext_gotoif('$["${OCB_OK}" != "1" | "${OCB_QUEUE}" = ""]', 'plain'));
        $ext->add($c, $e, '', new \ext_playback('${OCB_P_RETURNING}'));
        $ext->add($c, $e, '', new \ext_set('VQ_POSITION', '${OCB_POSITION}'));
        $ext->add($c, $e, '', self::carryPriority());
        $ext->add($c, $e, '', new \ext_set('VQ_JOINMSG', '0'));
        $ext->add($c, $e, '', new \ext_set('OCB_SKIPJOIN', '1'));
        $ext->add($c, $e, '', new \ext_set('OCB_SAVED', '1'));
        $ext->add($c, $e, '', new \ext_goto('1', '${OCB_QUEUE}', 'ext-queues'));
        // The script could not be asked (or had no answer): do not drop the caller. Without a saved
        // place they join at the back, which is still better than a dead line.
        $ext->add($c, $e, 'plain', new \ext_gotoif('$["${QUEUENUM}" = ""]', 'hang'));
        $ext->add($c, $e, '', new \ext_set('VQ_JOINMSG', '0'));
        $ext->add($c, $e, '', new \ext_set('OCB_SAVED', '1'));
        $ext->add($c, $e, '', new \ext_goto('1', '${QUEUENUM}', 'ext-queues'));
        $ext->add($c, $e, 'hang', new \ext_hangup());

        // Hung up in the menu without saving: treat it like any call lost while waiting.
        $ext->add($c, 'h', '', new \ext_execif('$["${OCB_SAVED}" != "1" & "${OCB_SESSION}" != ""]', 'AGI',
            'opencallback.agi,menu-hangup,${OCB_SESSION}'));
        // Hung up while saying their name: keep what was recorded.
        $ext->add($c, 'h', '', new \ext_execif('$["${OCB_SAVED}" = "1" & "${OCB_RECFILE}" != ""]', 'AGI',
            'opencallback.agi,request-name,${OCB_SESSION},${OCB_RECFILE}'));
    }

    /** The two ends of a call back. */
    private static function callback($ext)
    {
        // The far end: out through the normal outbound routes, showing the profile's caller ID.
        $c = 'ocb-dial';
        $e = '_X!';
        $ext->add($c, $e, '', new \ext_noop('Open Queue Callback: dialling ${OCB_DIAL} for call ${EXTEN}'));
        $ext->add($c, $e, '', new \ext_gotoif('$["${OCB_CIDNUM}" = ""]', 'dial'));
        $ext->add($c, $e, '', new \ext_set('CALLERID(num)', '${OCB_CIDNUM}'));
        $ext->add($c, $e, '', new \ext_set('CALLERID(name)', '${OCB_CIDNAME}'));
        $ext->add($c, $e, '', new \ext_set('__REALCALLERIDNUM', '${OCB_CIDNUM}'));
        $ext->add($c, $e, '', new \ext_set('__KEEPCID', 'TRUE'));
        $ext->add($c, $e, 'dial', new \ext_goto('1', '${OCB_DIAL}', '${OCB_CONTEXT}'));

        // Our end, once the caller has picked up.
        $c = 'ocb-answered';
        $ext->add($c, $e, '', new \ext_noop('Open Queue Callback: call ${EXTEN} picked up'));
        $ext->add($c, $e, '', new \ext_set('OCB_SESSION', '${EXTEN}'));
        $ext->add($c, $e, '', new \ext_set('OCB_HANDLED', '0'));
        $ext->add($c, $e, '', new \ext_set('OCB_OK', '0'));
        $ext->add($c, $e, '', new \ext_agi('opencallback.agi,answered,${OCB_SESSION}'));
        $ext->add($c, $e, '', new \ext_gotoif('$["${OCB_OK}" != "1"]', 'handled'));
        $ext->add($c, $e, '', new \ext_gosub('1', '${OCB_CBID}', 'ocb-prompts'));
        $ext->add($c, $e, '', new \ext_set('OCB_LOOPS', '0'));
        $ext->add($c, $e, 'again', new \ext_set('OCB_LOOPS', '$[${OCB_LOOPS} + 1]'));
        $ext->add($c, $e, '', new \ext_gotoif('$[${OCB_LOOPS} > 3]', 'done'));
        $ext->add($c, $e, '', new \ext_read('OCB_KEY',
            '${OCB_P_CALLBACK}${IF($["${OCB_RECNAME}" != ""]?&${OCB_RECNAME})}&${OCB_P_ACCEPT}', '1', '', '1', '5'));
        $ext->add($c, $e, '', new \ext_gotoif('$["${OCB_KEY}" = "1"]', 'accept'));
        $ext->add($c, $e, '', new \ext_gotoif('$["${OCB_KEY}" = "2"]', 'decline'));
        $ext->add($c, $e, '', new \ext_goto('again'));
        $ext->add($c, $e, 'accept', new \ext_set('OCB_OK', '0'));
        $ext->add($c, $e, '', new \ext_agi('opencallback.agi,accept,${OCB_SESSION}'));
        $ext->add($c, $e, '', new \ext_gotoif('$["${OCB_OK}" != "1"]', 'handled'));
        $ext->add($c, $e, '', new \ext_set('OCB_HANDLED', '1'));
        $ext->add($c, $e, '', new \ext_set('CALLERID(num)', '${OCB_CNUM}'));
        $ext->add($c, $e, '', new \ext_set('CALLERID(name)', '${OCB_CNAME}'));
        $ext->add($c, $e, '', new \ext_playback('${OCB_P_ANNOUNCE}'));
        $ext->add($c, $e, '', new \ext_set('VQ_POSITION', '${OCB_POSITION}'));
        $ext->add($c, $e, '', self::carryPriority());
        $ext->add($c, $e, '', new \ext_set('VQ_JOINMSG', '0'));
        $ext->add($c, $e, '', new \ext_set('OCB_SKIPJOIN', '1'));
        $ext->add($c, $e, '', new \ext_goto('1', '${OCB_QUEUE}', 'ext-queues'));
        $ext->add($c, $e, 'decline', new \ext_agi('opencallback.agi,decline,${OCB_SESSION}'));
        $ext->add($c, $e, '', new \ext_set('OCB_HANDLED', '1'));
        $ext->add($c, $e, '', new \ext_playback('${OCB_P_CANCELLED}'));
        $ext->add($c, $e, '', new \ext_hangup());
        $ext->add($c, $e, 'handled', new \ext_set('OCB_HANDLED', '1'));
        $ext->add($c, $e, 'done', new \ext_hangup());
        // Picked up but never pressed a key (voicemail, pocket): counts as a failed try.
        $ext->add($c, 'h', '', new \ext_execif('$["${OCB_HANDLED}" = "0" & "${OCB_SESSION}" != ""]', 'AGI',
            'opencallback.agi,hangup,${OCB_SESSION}'));
    }

    /**
     * The two ends of the short-lived channel pair that tells a waiting caller their place
     * (Daemon::say). ocb-spy,<call id> whispers to the caller named in OCB_SPY and ends with them;
     * ocb-say,<place> speaks, with the queue's own recordings and in the caller's language.
     */
    private static function say($ext)
    {
        $e = '_X!';
        $c = 'ocb-spy';
        $ext->add($c, $e, '', new \ext_noop('Open Queue Callback: telling the caller of call ${EXTEN} their place'));
        $ext->add($c, $e, '', new \ext_set('CDR_PROP(disable)', '1'));
        $ext->add($c, $e, '', new \ext_answer());
        $ext->add($c, $e, '', new \ext_chanspy('${OCB_SPY}', 'qWES'));
        $ext->add($c, $e, '', new \ext_hangup());

        $c = 'ocb-say';
        $ext->add($c, $e, '', new \ext_set('CDR_PROP(disable)', '1'));
        $ext->add($c, $e, '', new \ext_set('OCB_LANG', '${IMPORT(${OCB_SPY},CHANNEL(language))}'));
        $ext->add($c, $e, '', new \ext_execif('$["${OCB_LANG}" != ""]', 'Set', 'CHANNEL(language)=${OCB_LANG}'));
        $ext->add($c, $e, '', new \ext_wait('0.5'));
        $ext->add($c, $e, '', new \ext_gotoif('$[${EXTEN} = 1]', 'first'));
        $ext->add($c, $e, '', new \ext_playback('queue-thereare'));
        $ext->add($c, $e, '', new \ext_saynumber('${EXTEN}'));
        $ext->add($c, $e, '', new \ext_playback('queue-callswaiting'));
        $ext->add($c, $e, '', new \ext_goto('thanks'));
        $ext->add($c, $e, 'first', new \ext_playback('queue-youarenext'));
        $ext->add($c, $e, 'thanks', new \ext_playback('queue-thankyou'));
        $ext->add($c, $e, '', new \ext_hangup());
    }

    /**
     * The queue honours a position only as far as priority allows, so a caller going (back) in
     * takes their priority with them. Nothing is set when the script gave none.
     */
    private static function carryPriority()
    {
        return new \ext_execif('$["${OCB_PRIO}" != ""]', 'Set', 'QUEUE_PRIO=${OCB_PRIO}');
    }

    /** Run (as a Gosub) when a call enters a linked queue. */
    private static function join($ext)
    {
        $c = 'ocb-join';
        $e = 's';
        $ext->add($c, $e, '', new \ext_gotoif('$["${OCB_SKIPJOIN}" = "1"]', 'skip'));
        $ext->add($c, $e, '', new \ext_set('OCB_PRIO', ''));
        $ext->add($c, $e, '', new \ext_set('OCB_FOUND', '0'));
        $ext->add($c, $e, '', new \ext_agi('opencallback.agi,join,${ARG1},${QUEUE_PRIO},${OCB_PLACED},${OCB_BY}'));
        // A placed call is placed once: if it comes this way again it is an ordinary caller.
        $ext->add($c, $e, '', new \ext_set('OCB_PLACED', ''));
        $ext->add($c, $e, '', self::carryPriority());
        $ext->add($c, $e, '', new \ext_gotoif('$["${OCB_FOUND}" != "1"]', 'out'));
        $ext->add($c, $e, '', new \ext_set('VQ_POSITION', '${OCB_POSITION}'));
        $ext->add($c, $e, '', new \ext_set('VQ_JOINMSG', '0'));
        $ext->add($c, $e, '', new \ext_gotoif('$["${OCB_WELCOME}" != "1"]', 'out'));
        $ext->add($c, $e, '', new \ext_gosub('1', '${ARG2}', 'ocb-prompts'));
        $ext->add($c, $e, '', new \ext_playback('${OCB_P_WELCOME}'));
        $ext->add($c, $e, '', new \ext_return());
        $ext->add($c, $e, 'skip', new \ext_set('OCB_SKIPJOIN', ''));
        $ext->add($c, $e, 'out', new \ext_return());
    }
}
