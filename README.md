# Open Queue Callback

A free FreePBX module that lets callers leave a queue without losing their place.

- **Call back.** A caller presses a key while waiting, confirms their number and hangs up. When it is
  their turn they are called back, press 1, and go to the front of the queue.
- **Place-in-line texts.** Callers waiting on the phone get texts as they move up ("You're now
  number 4"), and one telling them to come back to the phone near the front.
- **Lost calls.** A caller who hangs up or is cut off while waiting keeps their place for a few
  minutes. They get a text saying so. Ringing in again puts them back where they were; replying
  **1** gets them a call back when it is their turn; replying **2** gets them a call right away.
- **Call back by text.** A caller on the line can reply **1** to a place-in-line text, hang up, and
  be called back.
- **The true place, spoken.** Callers on hold can be told their place in line counting the saved
  places ahead of them, which the queue's own announcement leaves out.
- **Move callers.** Another program or the command line can move a caller to the front or to any place
  in the line, put a live call into the queue at a place, or give a late returner their old place
  back. The caller never leaves the queue. A "Front of queue" destination sends chosen calls
  straight to the front.

It does what the commercial Queue Callback (part of Queues Pro) does, with the same settings under
the same names, and adds the texts, the lost-call saving and a few more settings. It is not based on
that module's code, and it is not made or endorsed by Sangoma.

Tested on a FreePBX 17 test system with Asterisk 22 and simulated callers. Written to also run on
FreePBX 16: its unit tests pass on PHP 7.4, but it has not been installed on a FreePBX 16 system
yet. See [the changelog](CHANGELOG.md) for what each release was tried on.

## What you need

- FreePBX 16 or 17 with the Queues module.
- For texts: an account with a text provider. Twilio is built in; any other service that takes an
  HTTP request can be used too. Call backs and ringing-in-again work without texts.
- An outbound route that can dial your callers' numbers.

## Install

In FreePBX, go to Admin > Module Admin > Module Updates > Upload modules, and give *Download (From
Web)* this address:

```
https://github.com/BWilky/opencallback/releases/latest/download/opencallback.tar.gz
```

Then press *Manage local modules*, install **Open Queue Callback** from the list and Apply Config.
Or on the command line:

```sh
fwconsole ma downloadinstall https://github.com/BWilky/opencallback/releases/latest/download/opencallback.tar.gz
fwconsole reload
```

The module's service starts within a minute (or at once with `fwconsole opencallback start`), starts
with FreePBX from then on, and a job checks every minute that it is running.

**New to it? The [guide](docs/GUIDE.md) walks through the whole set-up**, from the first profile to
trying it with your own phone. In FreePBX, the module's **Help** button shows the short version.

## Set up

1. **Make a profile.** Applications > Open Queue Callback > Add profile. Give it a name. On the
   General tab tick the queues that should use it, and pick your country.
2. **Offer the call back.** A profile is a *destination*. Send callers to it the way you like:
   - *While they wait:* make an IVR (Applications > IVR) with one entry, digit **1**, destination
     *Open Queue Callback: your profile*, and an announcement that tells callers about it. The
     recording `ocb-offer` ("To keep your place in line and have us call you back, press 1") comes
     with the module: add it under Admin > System Recordings to use it. In the queue, under Caller
     Announcements, choose that IVR as the **IVR Break Out Menu** and set its **Repeat Frequency**:
     the queue plays the IVR's announcement that often.
   - *After a long wait:* set the queue's **Fail Over Destination** to the profile.
   - *From any IVR:* point an entry at the profile and set the profile's **Callback Queue**.
3. **Apply Config.**
4. **Texts (optional).** Open Queue Callback > Settings. Choose the provider, enter its sign-in and
   the number to send from, save, and use *Send a test text*. Then switch **Send texts** on in the
   profile (Texts tab).

To try texts without a provider, choose **Practice**: nothing is sent, and every text shows in the
report.

### Replies from callers

Replies reach the module in one of two ways (Settings > Replies):

- **Fetch them from the provider** (the default, Twilio only). While callers are waiting, the service
  asks Twilio for new messages every few seconds. Nothing has to be set up at Twilio, the phone
  system does not have to be reachable from the internet, and whatever the number already does with
  incoming texts keeps working.
- **The provider calls the webhook.** Give the provider the address shown in Settings. Texts sent as
  form fields (`From`, `Body`) or JSON (`from`, `body`) are understood. The address carries a secret
  token; with Twilio you can also enter the auth token to have each request's signature checked.

What callers can reply:

| Reply | Meaning |
|---|---|
| `1` (or C, CALL, YES) | Call me back when it is my turn |
| `2` (or NOW) | Call me now and put me back in my place |
| `X` (or 0, NO) | Cancel my call back |
| `?` | What is my place in line? |

STOP and START are handled by the provider; the module follows along and stops texting a number
that opted out.

### Saying the true place in line

The queue's own "you are caller number 3" counts only the callers on the line. With saved places
ahead, that number is too low. The module can say the true place instead:

1. In the profile, on the **Spoken place** tab, switch **Say their place in line** on and choose
   when it is first said and how often after that.
2. In each of the profile's queues, under Caller Announcements, set **Announce Position** to *No*,
   or callers hear two different numbers. The profile warns you if a queue still has it on.

Callers hear the same words as before, from the queue's own recordings and in their language. They
stay in the queue the whole time. Things to know:

- The hold music keeps playing under the voice; it does not pause as it does for the queue's own
  announcement.
- It is held back for a moment when the queue's repeating announcement (the call back offer) is
  about to play, and cut short the moment an agent answers.
- Each time, a short-lived pair of internal channels (`Local/...@ocb-spy`) does the speaking. They
  are kept out of the call history (CDR). They do appear in channel event logging (CEL) and in
  anything that lists live channels.
- The queue has to play something to its callers for the voice to ride on. Hold music does, and so
  does a silent music class. Queues set to ring instead of playing music have not been tried.

## Settings

### The same as the commercial module

| Setting | What it does |
|---|---|
| Name | The profile's name, shown as a destination |
| Caller ID | Shown to the caller when they are called back |
| Number Prepend | Digits put in front of the number dialled |
| Dial Matches | Patterns of numbers that may be called back |
| Force CID | Always call the number they rang from; do not offer another |
| Country | For reading numbers without a country code |
| Allow caller to record a name | Played back when they are called |
| Number / Caller Message / Confirmed / Callback / Accept prompts, Announcement | Your own recordings in place of the built-in ones |
| Callback Queue | The queue the caller joins after answering. Their place is still the one they had in the queue they left |
| Timeout, Retries, Retry Delay | How long to ring, how often to retry, how long between tries |
| Most call backs waiting | Above this, callers are not offered another |
| Callback Timings (start, end) | Only call back between these times |

### More

| Setting | What it does |
|---|---|
| Call back at place | Call a little before their turn (2 = when one caller is still ahead) |
| Agents needed | Call back only if an agent is logged in (default), only if one is free, or regardless |
| Give up after | Close a call back that could not be made in this time, and say so by text |
| Name prefix for agents | Marks returned callers on the agent's phone, like `CB:` |
| Time zone | For call back hours and times in texts |
| Number format | How the number is written when dialled: as it arrived, national, or with the country code |
| Dial through | The dialplan context call backs are dialled in |
| More recordings | Every other prompt the menus speak, so they can be in your own words or language |
| Spoken place tab | Whether callers on the line are told their true place, when first, and how often |
| Texts tab | Who may be texted, when the first text goes, how far apart, the "come back" place, the most per call |
| Lost calls tab | Whether to keep the place, for how long, after how much waiting, and how often |
| Messages tab | The wording of every text |

Two things work differently from the commercial module:

- It has *Handle Queue Announcements*, where its service reads out positions itself so that they
  count callers waiting for a call back. Here that is **Say their place in line**: the module says
  the true place into the caller's ear while they stay in the queue, so the hold music carries on
  under the voice instead of pausing. The queue's own hold-time announcement is untouched.
- Its call back hours follow the time zone of the number being called. Here they follow the time
  zone you set (the profile's, or the one in Settings).

## Keeping call backs safe

A call back makes your phone system dial a number a caller gave it. To keep that from being abused:

- With **Dial Matches** empty, only numbers of the profile's own country are called back, never
  international ones. In North America that still means any +1 number (900 and 976 excepted), so
  set **Dial Matches** to the numbers you are willing to call (for example `NXXNXXXXXX` and
  `1NXXNXXXXXX` narrowed to your area codes), or switch **Force CID** on so only the number the
  caller rang from is used. The same rule applies to call backs asked for by text.
- Call backs go out through your normal outbound routes, so numbers those routes refuse stay
  refused. Routes that ask for a PIN cannot be used for call backs.
- **Most call backs waiting** caps how many can pile up.

FreePBX shows an "unsigned module" notice for modules that Sangoma has not signed, this one
included. It is information, not an error.

## Other languages

The built-in prompts are in English. Each one can be replaced with one of your System Recordings on
the profile's Recordings tab, and every text can be rewritten on its Messages tab.

## How a caller's place is kept

Asterisk only knows the callers who are on the line. The service keeps the full line: those callers,
in Asterisk's order, plus every saved place slotted in where that caller would be had they stayed.
A saved place is called back when it reaches the front (or the place you set) and an agent is there
to take it. When the caller answers and presses 1, they join the queue ahead of everyone who joined
after them. If several agents are free, several call backs go out at once.

The caller is called first and then waits for an agent like anyone at the front of the line. Agents
never wait for a caller to pick up.

## Report and commands

Reports > Open Queue Callback Report lists saved places that are waiting, call backs that reached an
agent, those that did not, and every text. From the waiting list a call back can be made now or
cancelled.

```sh
fwconsole opencallback status           # is the service running, and connected to Asterisk?
fwconsole opencallback start|stop|restart
fwconsole opencallback list [--all] [--queue=400]
fwconsole opencallback trace <id>       # everything that happened to one call
fwconsole opencallback callnow <id>
fwconsole opencallback cancel <id>
fwconsole opencallback text <number>    # send a test text
fwconsole opencallback hello            # are commands on, and can this Asterisk move a waiting caller?
fwconsole opencallback line <queue>     # the true line, saved places included
fwconsole opencallback move <id> <front|old|place> [name]
fwconsole opencallback put <channel> <queue> <front|old|place> [name]
```

The service writes to `/var/log/asterisk/opencallback.log`. The dashboard's status list shows whether
it is running.

## Commands from other programs

With **Take commands from other programs** switched on (Settings; it is off to begin with), a
program signed in to the Asterisk Manager Interface can move callers. It needs the `user`
permission to read and to write. The [guide](docs/GUIDE.md#move-callers-in-the-line) explains what
the commands are for; this is the exact form.

The program sends a user event:

```
Action: UserEvent
UserEvent: OpenCallback
Do: move
Ref: 7f3a
Queue: 400
Call: 212
Place: front
By: Dana
```

and the service answers with one, which every listener sees:

```
Event: UserEvent
UserEvent: OpenCallbackResult
Ref: 7f3a
Do: move
Queue: 400
Ok: 1
Call: 212
Uniqueid: 1798009394.240
From: 4
Place: 1
By: Dana
```

`Ref` is anything you like; it comes back unchanged, so you can tell your answer from others.
Field names may be in any letter case. An answer normally comes within a second; a `put` can take
up to four, and commands are worked on one at a time. If nothing has come after ten seconds, the
service is not running.

| `Do` | You send | The answer adds |
|---|---|---|
| `hello` | nothing more | `Version`, `Commands` (1 on, 0 off), `Moves` (1 if this Asterisk can move a waiting caller), `Asterisk`, `Queues` (the queues that can be used). Answered even when commands are off. |
| `line` | `Queue` | First one `OpenCallbackEntry` event for each entry, front to back, then the answer with `Count`. |
| `move` | `Queue`; `Call` (the module's call ID) or `Uniqueid`; `Place`; `By` | `Call`, `Uniqueid`, `From` and `Place` (the places before and after), `By`; `Old` (the earlier call's ID) when the place was `old`. |
| `put` | `Queue`; `Channel`; `Place`; `By` | `Channel`, `Call`, `Place`, `Joined`, `By`; `Old` when the place was `old`. `Joined` is 0 when the call was sent on its way but was not in the queue after four seconds (a join message may be playing); `Place` is then the place planned for it. A call that was already waiting in that queue is moved instead, and the answer has `Uniqueid` and `From` as well. |

`Place` is `front`, `old` or a number from 1. `By` is a name for the call's history: letters,
digits, spaces and `_ . @ -`, at most 40 characters; anything else is dropped.

An `OpenCallbackEntry` has: `Ref`, `Queue`, `Place`, `Call`, `Uniqueid` and `Channel` (callers on
the line only), `State` (`waiting` on the line, `returning` on their way back in, `saved`,
`calling`, `lost`), `Number`, `Name`, `Joined` (when they first joined, in seconds since 1970),
`Priority`, and `OldPlace` (set when `old` would move this caller forward).

When `Ok` is 0, `Error` says why:

| `Error` | Meaning |
|---|---|
| `off` | Commands are switched off. |
| `bad_request` | The command is unknown, or a field is missing. |
| `queue_not_watched` | The queue has no profile. |
| `no_queue` | The phone system has no such queue. |
| `no_such_call` | There is no such call in that queue. |
| `gone` | The caller was answered or hung up meanwhile. |
| `bad_place` | `Place` is not `front`, `old` or a number from 1. |
| `no_old_place` | No earlier call was found to take a place from. |
| `unsupported` | This Asterisk cannot move a waiting caller (it takes 18.20, 20.5, or 21 and later). Nothing was changed. |
| `no_channel` | There is no such call on the phone system. |
| `in_other_queue` | The call is waiting in another queue. It is left there. |
| `refused` | The phone system did not make the change. `Place` is where the caller really is. |
| `busy` | More than twenty commands are waiting. |
| `timeout` | The phone system gave no picture of the queue within four seconds. If the changes had already been asked for, they may have been made: ask for the line. |
| `error` | Something went wrong inside the service; its log says what. |

Asterisk sends no event of its own when a caller's place changes. A program that shows the line
should ask for it again when an answer arrives.

Callers are moved by changing their queue priority (Asterisk's `QueueChangePriorityCaller` with
`Immediate`), so they never leave the queue and nothing is written to the queue's log. Callers sent
to the front get priorities from 100000 down, one less for each; a numbered place uses small
priorities, raising the callers ahead only when there is no room between two neighbours. Neighbours
are always given different priorities, so the order holds when one of them hangs up and keeps a
saved place.

## If something is wrong

- **Callers who press the key are sent back to the queue** with "call backs are not available right
  now": the service is not running (`fwconsole opencallback status`), or the profile's most call
  backs waiting is reached.
- **Nobody is called back:** look at the waiting list. The usual reasons are no agent logged in to
  the queue, call back hours, or an outbound route that cannot dial the number. `trace` shows each try.
- **No texts:** check Settings > *Send a test text*, that **Send texts** is on in the profile, and
  that the caller's number is from the profile's country (or is covered by *Numbers to text*).
- If the service stops, calls carry on as if the module were not there: callers stay in the queue.

## Uninstall

```sh
fwconsole ma uninstall opencallback
```

This stops the service and removes its tables. Take the profile out of your IVRs and queues first.

FreePBX's Backup & Restore keeps the profiles, their queues and the settings (the text provider's
sign-in included). Call history is not backed up.

## Development

The logic lives in `lib/` and has no need of FreePBX, so most of it is covered by plain tests:

```sh
php tests/run.php            # needs PHP and a MariaDB database "ocb_test" (see tests/Harness.php)
```

`dev/pbx/` holds a test phone system (Docker: Debian, Asterisk 22, FreePBX 17) with pretend callers,
agents and phones, and end-to-end scenarios that place real calls through it:

```sh
docker build -t ocb-pbx dev/pbx
docker run -d --name ocb-pbx -p 127.0.0.1:8089:80 -v "$PWD":/var/www/html/admin/modules/opencallback ocb-pbx
docker exec ocb-pbx fwconsole ma install opencallback
docker exec ocb-pbx php /var/www/html/admin/modules/opencallback/dev/pbx/setup.php
docker exec ocb-pbx fwconsole reload
docker exec ocb-pbx fwconsole opencallback start
docker exec ocb-pbx php /var/www/html/admin/modules/opencallback/dev/pbx/scenarios.php
```

`dev/twilio/` holds the same kind of scenarios over the real phone network, between Twilio numbers.
See [its README](dev/twilio/README.md).

### Keeping private things out

Sign-ins, real phone numbers and anything else of your own belong in `dev/local/`, which Git ignores.
Before every push, and again before a release is published, a check looks through the files and
every commit for keys, real-looking phone numbers, e-mail and network addresses:

```sh
dev/check-private.sh --history
```

Put words that must never appear (your organisation, people, servers) in
`dev/local/private-words.txt` and the check looks for those too.

### Making a release

Set the version in `module.xml`, add a section for it to `CHANGELOG.md`, commit, and push a tag
named `v` plus the version (`v0.9.1`). GitHub runs every check and, if they pass, builds the package
and publishes the release. `dev/package.sh` builds the same package locally.

The spoken prompts in `sounds/en` were made with Piper, an open-source text-to-speech program, and
its `en_US-ljspeech` voice (`dev/make-sounds.sh`). You may use and share them freely.

## License

GPL version 3 or later. See `LICENSE`.
