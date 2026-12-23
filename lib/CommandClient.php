<?php
namespace FreePBX\modules\Opencallback;

/**
 * Sends one command to the service the way any other program would: as a user event over the
 * Asterisk Manager Interface. Used by "fwconsole opencallback line | move | put | hello" and by
 * the test scenarios, so the command line goes through the same door as everyone else.
 */
class CommandClient
{
    /** The events a link has to let through to hear the answers. */
    const FILTERS = ['UserEvent: OpenCallback'];

    /**
     * Send one command and wait for its answer.
     *
     * @param object $link   an Ami that is signed in (anything with send(array) and read(float))
     * @param array  $fields Do, Queue, Call, Channel, Place, By ...; a Ref is added when there is none
     * @return array result (the answer's fields; null when none came in time) and entries (the
     *               lines of a "line" answer, in order)
     */
    public static function ask($link, array $fields, $timeout = 6.0)
    {
        if (!isset($fields['Ref']) || (string) $fields['Ref'] === '') {
            $fields['Ref'] = 'cli-' . bin2hex(random_bytes(4));
        }
        $entries = [];
        if ($link->send(['Action' => 'UserEvent', 'UserEvent' => 'OpenCallback'] + $fields) === null) {
            return ['result' => null, 'entries' => []];
        }
        $until = microtime(true) + $timeout;
        while (microtime(true) < $until) {
            foreach ($link->read(0.2) as $m) {
                if (($m['Event'] ?? '') !== 'UserEvent' || ($m['Ref'] ?? '') !== $fields['Ref']) {
                    continue;
                }
                if (($m['UserEvent'] ?? '') === 'OpenCallbackEntry') {
                    $entries[] = $m;
                } elseif (($m['UserEvent'] ?? '') === 'OpenCallbackResult') {
                    return ['result' => $m, 'entries' => $entries];
                }
            }
        }
        return ['result' => null, 'entries' => $entries];
    }

    /** Plain words for an answer's error code. */
    public static function explain($error)
    {
        $words = [
            'off' => _('Commands are switched off. Turn on "Take commands from other programs" in the module\'s settings.'),
            'bad_request' => _('The command was not understood: something is missing or misspelled.'),
            'queue_not_watched' => _('That queue has no call back profile, so its callers cannot be moved.'),
            'no_queue' => _('The phone system has no such queue.'),
            'no_such_call' => _('There is no such call in that queue.'),
            'gone' => _('That caller is no longer in the line: answered, or hung up.'),
            'bad_place' => _('The place must be "front", "old" or a number from 1 up.'),
            'no_old_place' => _('No earlier call from this caller was found, so there is no old place to give back.'),
            'unsupported' => _('This version of Asterisk cannot move a waiting caller. It takes 18.20, 20.5, or 21 and later.'),
            'no_channel' => _('There is no such call on the phone system.'),
            'in_other_queue' => _('That call is waiting in another queue. Calls are not moved from one queue to another.'),
            'error' => _('Something went wrong inside the service. Its log says what.'),
            'refused' => _('The phone system did not make the change.'),
            'busy' => _('Too many commands are waiting. Try again in a moment.'),
            'timeout' => _('The phone system did not answer in time.'),
        ];
        return $words[$error] ?? sprintf(_('It did not work (%s).'), $error);
    }
}
