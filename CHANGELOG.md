# Changelog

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
