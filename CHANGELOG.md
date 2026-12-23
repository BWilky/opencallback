# Changelog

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

Not yet tried: the spoken place on a real phone line, FreePBX 16, and queues that ring instead of
playing hold music.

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
