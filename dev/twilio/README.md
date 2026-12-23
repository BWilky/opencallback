# Real-phone tests

The scenarios in `dev/pbx/` use pretend callers inside the test phone system and a practice text
provider. The ones here do the same things over the real phone network: real numbers ring the test
system, real texts are sent and answered, and call backs ring a real number.

**State:** all twelve scenarios passed against real Twilio on 2026-12-23, with module version 0.11.0
and borrowed Canadian numbers. Renting numbers was only tried against a stand-in for Twilio's API
(`fake.php`). If a run fails for you, the list at the end says where to look first.

## What it needs

- The test phone system from `dev/pbx/` running in Docker (see the main README, "Development").
- A Twilio account, with an API key or the auth token.
- Three numbers that can call and text: a **business line** and two **callers** (A and B). The rig
  rents them and releases them afterwards, or borrows numbers the account already has.

Costs are Twilio's: a monthly fee for each rented number (charged when it is rented) and a few
cents for each call minute and text. A full run is a handful of short calls and about twenty texts.
Check Twilio's price list for your country before you start.

## Private things stay in `dev/local/`

Copy `twilio.env.example` to `dev/local/twilio.env` and fill it in. Git ignores `dev/local/`, and
the release package leaves out `dev/` altogether. The scripts read the sign-in and the numbers only
from there and keep their notes (what was rented, the SIP password) in
`dev/local/phone-tests-state.json`. No number and no key is written in any tracked file.

To use numbers you already have, so that nothing is rented, name all three:

| Setting | The number |
|---|---|
| `OCB_NUMBER_BIZ` | the business line: its calls and texts go to the test system |
| `OCB_NUMBER_B` | the caller who texts and is called back: its calls and texts are taken over |
| `OCB_NUMBER_A` | the caller who only rings in and waits: only its texts are changed |
| `OCB_NEVER` | numbers that must never be touched, separated by commas |
| `OCB_MORE_CALLERS` | optional: more callers (C, D, E …) who only ring the business line, separated by commas. Nothing on these numbers is changed, and they are never rung or texted. The "five" test needs three, the "move" test two. |

- A borrowed number does its usual job again after `teardown`: its settings are saved before anything
  is changed, put back, then read again and compared.
- A number that already answers calls is refused as the business line or caller B unless you add
  `OCB_REPOINT_OK=yes`. During the test its calls do not reach whatever they reach now.
- A number on a SIP trunk is refused, except as caller A. It stays on its trunk and is never rung.
- Whatever answers the numbers' texts is switched off for the test. A new Twilio number comes with a
  demo that answers every text, and the module would read that as the caller's reply.

Every request that changes something passes a gate (`guard.php`): it lets through calls and texts
between the three numbers, calls from the extra callers to the business line, the three numbers'
settings, the SIP items the rig made and the deleting of recordings it made, and refuses the rest.
The test system takes calls only from the callers named and can dial only B. Do not borrow a line in
real use.

## Running it

Everything runs inside the test system's container, from the module's folder:

```sh
docker exec -it ocb-pbx bash
cd /var/www/html/admin/modules/opencallback

php dev/twilio/rig.php check        # is the sign-in good? (costs nothing)
php dev/twilio/rig.php provision    # rent or borrow the numbers, connect the test system
php dev/twilio/rig.php status
php dev/twilio/real.php selftest    # one short call and two texts: do the basic steps work?
php dev/twilio/real.php             # the scenarios
php dev/twilio/real.php text menu   # only those whose name contains "text" or "menu"
php dev/twilio/rig.php teardown     # release what was rented, put everything back
```

`provision` can be run again after a failure: it carries on where it stopped. **Always finish with
`teardown`**: rented numbers cost money until they are released. If teardown cannot remove something
it says so, keeps it on record and can be run again.

After teardown the test system is back on its pretend numbers and practice texts, and
`php dev/pbx/scenarios.php` should pass as before.

## The scenarios

| Name | What happens |
|---|---|
| text | B waits behind A and is cut off. A lost-call text really arrives at B's number, and Twilio reports it delivered. B rings in again and is back at place 2. |
| reply | B is cut off, replies **1** by text, and is called back on the real number when it is their turn. The call shows the business line as the caller. B's phone presses 1 and an agent answers. |
| menu | B presses 1 in the queue over a real call, confirms their number with 1, hangs up, is called back and reaches an agent. This is the test of key presses in both directions. |
| place | B gets a place-in-line text while waiting, asks **?**, switches to a call back with **C**, hangs up, and cancels with **X**. |
| decline | B asks for a call back, then presses 2 when called: it is cancelled. |
| missed | B does not answer the call back. It is tried again, then B's place is kept and ringing in takes it up. |
| silent | The call back is picked up but no key is pressed, as by voicemail: it counts as a failed try. |
| hangup | B hangs up in the call back menu. Their place is kept and a text says so. |
| stop | B sends **STOP**, gets no more texts, then sends **START**. Runs only when named (`php real.php stop`), and only when B's number texts nobody outside the test. |
| spoken | B's saved place is ahead of A, who is alone on hold. The module tells A "there are 2 calls waiting", twice. A's call is recorded, and the voice must be in the recording as often, as long and at the time the module says. Runs only when named (`php real.php spoken`). |
| five | C, D, B, A and E ring in, in that order, and wait together. B saves their place from the phone menu, D is cut off and rings in again. The places must stay 1 to 5 throughout, Asterisk's own queue must agree, B must be called back between D and A, and all five must be answered in the order they rang, the last two by two agents at once. Runs only when named (`php real.php five`); needs `OCB_MORE_CALLERS`. |
| move | C, D, A and B wait. B is moved to the front and C to place 3. B is cut off and rings in again: still first. D comes back too late, joins at the back and is given their old place. An agent answers B, and the call is put back into the line at place 2 while they talk. Then all are answered in the order the line has. Runs only when named (`php real.php move`); needs two numbers in `OCB_MORE_CALLERS`. |

The "spoken" test records caller A's call at Twilio: silence (the hold music is switched off for it)
and the queue's own prompts. The recording is fetched, measured and deleted at both ends straight away.
If the run is cut short, `teardown` deletes it. Twilio keeps a note that it existed for some weeks.

The STOP test is kept apart on purpose. The phone companies remember STOP for a pair of numbers, so
on a number that also gets other texts from the same sender it would end those too.

## How it is wired

- **Calls in.** The test system has no public address, so it signs in (registers) to a Twilio SIP
  domain. The business line's call instructions are one line of TwiML, served by Twilio's "echo"
  twimlet, that rings that sign-in. The call lands in queue 400.
- **Calls out.** Call backs leave through the same domain. Its instructions ring caller B, showing the
  business line, whatever number was dialled: nobody else can be called. (A SIP trunk would be closer
  to real use, but Twilio sends a trunk's sound to the address the phone system gives, which leads
  nowhere from behind a home router. The setting that cures it, symmetric RTP, cannot be switched on
  by a script.) The number and caller ID the module dialled with are checked on the test system.
- **Callers.** A caller's call is placed through Twilio's API from that caller's number, with TwiML
  saying what the caller does (wait, press keys, hang up). When caller B's number is rung, its own
  TwiML answers and presses 1 or 2.
- **Texts.** The module sends through Twilio as it would in real use, and fetches replies by asking
  Twilio every few seconds. The callers' replies are sent through the API from their numbers.
- **Agents** are still the test system's pretend ones.

## Dry run, without Twilio

```sh
php -S 127.0.0.1:8099 dev/twilio/fake.php >/dev/null 2>&1 &
export OCB_TWILIO_API=http://127.0.0.1:8099
php dev/twilio/rig.php provision
php dev/twilio/real.php selftest
php dev/twilio/rig.php teardown
curl -s http://127.0.0.1:8099/_made     # [] when teardown removed everything
```

The stand-in answers the way these scripts expect Twilio to. It proves the scripts' own steps and
bookkeeping, and that Asterisk accepts the settings. It says nothing about Twilio itself.

## If a run fails, look here first

1. **The test system does not sign in** (`asterisk -rx 'pjsip show registrations'`). Twilio wants a
   sign-in to last at least 600 seconds, which is what is asked for. Try `OCB_SIP_TRANSPORT=udp` in
   `twilio.env`, then `provision` again.
2. **Calls to the business line never reach the queue.** Open the address in the number's Voice URL
   in a browser: it must show the `<Dial><Sip>` line. If twimlets.com is gone, any place that can
   serve that one line of TwiML will do. In Asterisk's log, "No matching endpoint found" means the
   call was not matched to the sign-in: add a `type=identify` section for Twilio's signalling
   addresses to `pjsip_custom_post.conf`.
3. **One-way or no sound, or key presses not heard.** The test system sits behind Docker's and the
   router's address translation. Key presses are expected as RFC 4733 events; if they arrive as
   tones instead, set `dtmf_mode=inband` on the `ocbtw-in` and `ocbtw-out` endpoints.
4. **Call backs are refused by Twilio.** The SIP domain needs the sign-in under its "Calls" as well as
   its "Registrations". Both are set by `provision`; check `fwconsole opencallback trace <id>` and
   Twilio's call log.
5. **Texts fail.** In some countries a new number may not text until it is registered with the
   carriers (in the US, "A2P 10DLC"). The error number is in the module's report and in Twilio's
   message log.
6. **A number cannot be rented** because it needs an address on file: the rig skips those; pick
   another country or area code in `twilio.env`.
