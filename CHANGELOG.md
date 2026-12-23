# Changelog

## 0.11.0

- **Move callers in the line.** Another program, or the command line, can move a caller on hold or
  a saved place to the front or to any place in the line, and can put a live call that is not in
  the queue into it at a place. The caller never leaves the queue: the hold music carries on, the
  time they have waited is kept, and nothing is written to the queue's log. The module has no
  screen for this; it takes commands over the Asterisk Manager Interface and from
  `fwconsole opencallback move`, `put` and `line`. Commands are off until switched on in Settings.
- **Their old place.** Someone who was cut off and rang back after their saved place had run out
  can be put where they would be now, with one command (`old`).
- **Front of queue destination.** Each queue with a profile gets a destination that sends a call
  to the front of that queue, for an inbound route, an IVR option or a transfer.
- A caller's queue priority now travels with them when they come back into a queue (after a lost
  call, from the call back menu, or after a call back), so a caller who was moved keeps their place.
- A caller who comes back on a new call now has that call's channel in their record.
- **Security.** A message from the phone system's control link that gives a field twice is now
  read by its first value. Before, a program allowed only to send user events over that link could
  pass one off as queue news (a caller leaving, an agent answering) and so make the service text or
  close a caller. This has been so since 0.9.0; if you give other programs such access, update.

Moving a caller who is on hold needs Asterisk 18.20, 20.5, or 21 and later. On an older Asterisk
the module says so and changes nothing; the destination, putting a call in at the front or the
back, and moving a saved place to the front work on any version.

Tried on a FreePBX 17 / Asterisk 22 test system with simulated callers (twelve scenarios with real
calls between them, in `dev/pbx/moves.php`), and by its unit tests. On 2026-12-23 all twelve
real-phone scenarios in `dev/twilio/` passed with this version. The new one, "move", has four real
callers: moved to the front and to a place, cut off and back at the front, given an old place back,
and put back into the line while talking to an agent. Agents were simulated. Not yet tried: Asterisk
18 or 20, and FreePBX 16.

## 0.10.0

- **Say their place in line.** The module can tell callers on hold their true place, counting the
  saved places ahead of them, in the same words the queue uses. The queue's own announcement only
  counts callers on the line. Switch it on per profile (Spoken place tab) and switch the queue's own
  Announce Position off. The caller stays in the queue; the hold music keeps playing under the
  voice. It is held back when the queue's repeating announcement is about to play, stops when an
  agent answers, and stays out of the call history.

Tried the same way as 0.9.0: on a FreePBX 17 / Asterisk 22 test system with simulated callers, and
by its unit tests on PHP 7.4 and 8.2.

After the release, the nine real-phone scenarios in `dev/twilio/` passed with this version: real
calls and texts between Twilio numbers, covering lost calls, call backs from the queue menu and by
text reply, place-in-line texts, declined, missed and unanswered call backs, and STOP.

On 2026-12-22 the spoken place was heard on a real phone line, and five real callers at once, one
with a saved place and one cut off and back, were answered in the order they rang. Agents were
simulated. Not yet tried: FreePBX 16, queues that ring instead of playing hold music, and a phone
system in daily use.

## 0.9.0

First public release.

- Call backs from a queue: a caller keeps their place, is called when it is their turn, presses 1
  and waits at the front of the line. All the settings of the commercial Queue Callback, plus when
  to call, which agents must be there, and how long to keep trying.
- Place-in-line texts for callers on hold, and a call back by replying to one.
- Lost calls: a caller who is cut off keeps their place for a while and gets it back by ringing in
  again or by replying to a text.
- Text providers: Twilio, any service that takes an HTTP request, and a practice mode that sends
  nothing.
- A report of saved places, call backs and texts, and `fwconsole opencallback` commands.
- Every spoken prompt and every text can be replaced.

What it has been tried on:

- A FreePBX 17 / Asterisk 22 test system with simulated callers, agents and phones: installing,
  the call flows, the web pages, backup and restore.
- Its unit tests, on PHP 7.4 and PHP 8.2.

What it has not been tried on yet: a FreePBX 16 system, and real phone numbers with a real text
provider from end to end. Try it on a test queue first.
