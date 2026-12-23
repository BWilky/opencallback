# Open Queue Callback: guide

This guide takes you from nothing to a queue that offers call backs, with texts if you want them.
The [README](../README.md) is the reference: every setting, every command.

- [What your callers get](#what-your-callers-get)
- [Install](#install)
- [Set up call backs](#set-up-call-backs)
- [Add texts](#add-texts)
- [Lost calls](#lost-calls)
- [Say their place in line](#say-their-place-in-line)
- [Move callers in the line](#move-callers-in-the-line)
- [Try it before your callers do](#try-it-before-your-callers-do)
- [Day to day](#day-to-day)
- [Questions](#questions)
- [Updating and removing](#updating-and-removing)

## What your callers get

**A call back.** A caller hears "to keep your place in line and have us call you back, press 1".
They press 1, hear their number read back, press 1 to confirm it (or key in another), and hang up.
Their place in line is kept. When it is their turn their phone rings; they press 1 and are at the
front of the queue, waiting for the next agent like anyone at the front.

**Texts while they wait.** A caller who stays on the line gets a text after a few minutes:
"you're number 6 in line". More follow as they move up, then one asking them back to the phone near
the front. They can reply **1**, hang up, and be called back instead.

**A second chance after a lost call.** A caller who is cut off, or hangs up by mistake, gets a text:
"we lost your call. Your place (number 4) is kept until 2:45". If they ring in again in time they
are back at number 4. If they reply **1** they are called at their turn; **2** calls them right
away.

Call backs work on their own. Texts need an account with a text provider.

## Install

You need FreePBX 16 or 17 with the Queues module. (It is tested on FreePBX 17.)

**From the web pages.** Admin > Module Admin > Module Updates > **Upload modules**. Leave the type
on *Download (From Web)*, paste this address into **Download Remote Module** and press
*Download (From Web)*:

```
https://github.com/BWilky/opencallback/releases/latest/download/opencallback.tar.gz
```

Then press **Manage local modules**, find **Open Queue Callback** under Applications, click it,
choose *Install*, press *Process* and then *Confirm*. Finish with **Apply Config**.

**From the command line.**

```sh
fwconsole ma downloadinstall https://github.com/BWilky/opencallback/releases/latest/download/opencallback.tar.gz
fwconsole reload
```

Either way, the module's small service starts within a minute, and from then on starts with
FreePBX. Applications > Open Queue Callback shows a green line when it is running, and a button to
start it when it is not.

FreePBX marks the module as **unsigned**, because only Sangoma can sign modules for its own
repository. You will see a notice about it on the dashboard. It is information, not an error.

## Set up call backs

### 1. Make a profile

Applications > Open Queue Callback > **Add profile**.

- **Name**: anything; it is what you will pick as a destination later.
- **Queues**: tick the queues that use this profile.
- **Country**: your callers' country, so a number without a country code is read correctly.
- **Caller ID** (Call back tab): what the caller's phone shows when you call back. Use your main
  number, so they recognise it.

Everything else can stay as it is for now. **Submit**.

### 2. Offer it to callers who are waiting

A profile is a *destination*, like a ring group or a voicemail box. The usual way to offer it:

1. Admin > System Recordings: add the recording **ocb-offer** that came with the module ("To keep
   your place in line and have us call you back, press 1"), or record your own.
2. Applications > IVR > Add IVR. Name it "Queue break-out". Set its **Announcement** to that
   recording and give it one entry: digit **1**, destination **Open Queue Callback** > your profile.
3. Applications > Queues > your queue > Caller Announcements. Set **Break Out Type** to *IVR Break
   Out Menu*, choose that IVR as the **IVR Break Out Menu**, and set the **Repeat Frequency** to,
   say, one minute. The queue plays the IVR's announcement that often, and listens for the 1.
4. **Apply Config.**

Other ways to offer it: as the queue's **Fail Over Destination** (callers are offered a call back
after waiting the queue's longest time), or as an entry in any IVR. From an IVR that is not a
queue's break-out menu, set the profile's **Callback Queue** so the module knows which line to hold
a place in.

### 3. Decide which numbers you will call

A call back makes your phone system dial a number a caller gave it. Two settings on the Call back
tab keep that in hand:

- **Force CID**: always call the number they rang from, and never ask for another.
- **Dial Matches**: the patterns of numbers that may be called, for example `NXXNXXXXXX`. Left
  empty, only numbers in the profile's own country are called.

### 4. When a call back is made

By default a saved place is called when it reaches the front of the line and at least one agent is
logged in to the queue. On the Call back tab you can change that:

- **Call back at place**: 2 calls them when one caller is still ahead, so they are ready sooner.
- **Agents needed**: *logged in* (the default), *free*, or *none*.
- **Enable Callback Timings**: only call between a start and an end time. A place saved outside
  those hours waits for them.
- **Timeout**, **Retries**, **Retry Delay**: how long to ring, how many more tries, how long between.
- **Give up after**: a call back that still could not be made after this long is closed.

## Add texts

### 1. Choose the provider

Open Queue Callback > **Settings**.

- **Twilio**: enter the **Twilio Account SID** and either an API key (**Twilio API key SID** and
  its secret in **Twilio secret**) or, with the key field left empty, the account's auth token in
  **Twilio secret**. In **Send texts from** put one of your Twilio numbers, or a Messaging Service
  SID (it starts with `MG`).
- **Another service**: choose the HTTP provider and give the **Address to send to**. The module
  sends a JSON request with `from`, `to` and `body`, with your **Authorization header** if you set
  one.
- **Practice**: nothing is sent. Every text is written to the report, so you can see what would
  have gone out. Good for a first try.

Press **Submit**, then **Send a test text** to your own mobile.

### 2. Replies

Callers answer the texts, so the module has to see their replies (Settings > **Replies**):

- **Fetch them** (the default, Twilio only): while someone is waiting, the service asks Twilio for
  new messages every few seconds. Nothing to set up at Twilio, and your phone system does not need
  to be reachable from the internet.
- **Webhook**: have your provider call the **Webhook address** shown on the page for each incoming
  text. Your phone system's web pages must then be reachable by the provider.

| Reply | Meaning |
|---|---|
| `1` (or C, CALL, YES) | Call me back when it is my turn |
| `2` (or NOW) | Call me now and put me back in my place |
| `X` (or 0, NO) | Cancel my call back |
| `?` | What is my place in line? |
| `STOP`, `START` | No more texts, and texts again. Your provider handles these; the module follows. |

### 3. Switch them on

In the profile, Texts tab: **Send texts**. Then choose what to send:

- **Text their place in line**: for callers who stay on the phone. **First text after** (5 minutes
  to begin with), **Then at least** (15 minutes apart), **Only if they have moved up** (2 places),
  **"Come back" text at place** (3), **No more than** (10 per call).
- **Call back by text**: lets a caller reply 1 and hang up.
- **Numbers to text**: leave empty to text any number of your country, or give patterns to narrow it.

The words of every text are on the **Messages** tab. `{place}`, `{brand}`, `{number}`, `{until}` and
`{minutes}` are filled in when the text is sent. **Name in texts** on the General tab is `{brand}`.

### A word on permission

These texts answer a call the person has just made to you, and each first text says how to stop
them. Rules on texting differ by country and by carrier; in some places a number has to be
registered with the carriers before it may send texts at all. Check what applies to you. The module
never texts a number that has opted out.

## Lost calls

Profile > Lost calls tab > **Keep the place of lost calls**.

- **Only after waiting**: a caller who gives up in the first half minute did not lose much; their
  place is not kept.
- **Keep the place for**: 10 minutes to begin with.
- **Text them after**: a few seconds, so a caller who is already redialling is not texted for nothing.
- **Ringing in again takes up the place**: works even without texts, as long as they call from the
  same number.
- **At most**: how many times one call's place may be kept.

A kept place that nobody takes up is simply dropped when its time is up.

## Say their place in line

If your queue tells callers "you are caller number 3", that number comes from the queue itself, and
the queue only counts callers who are on the line. Someone with two saved places ahead of them is
told they are first when they are really third.

The module can say the true place instead:

1. Profile > **Spoken place** tab > **Say their place in line**: Yes.
2. **First time after**: how long a caller waits before they are first told (30 seconds to begin
   with). **Then every**: how often after that (90 seconds).
3. In the queue: Applications > Queues > your queue > Caller Announcements > **Announce Position**:
   No. Otherwise callers hear two different numbers. The profile shows a warning while a queue of
   its own still has this on.

Callers hear the same words as before ("you are currently caller number 3..."), and they never
leave the queue. The one thing that is different: the hold music keeps playing under the voice
instead of pausing for it. Ring your queue once and listen, and if the music drowns the voice,
choose a quieter music class for the queue.

It keeps out of the way of the queue's own repeating announcement (the call back offer), and it
stops the moment an agent answers.

## Move callers in the line

Sometimes the line needs a hand. Someone was cut off and rang back too late to get their place.
A caller should not have to wait at all. A supervisor wants one caller answered next.

The module can move a caller without taking them out of the queue: their hold music carries on and
the time they have waited is kept. It has no screen for this. It gives you two things: a destination
you can route calls to, and commands that another program (a screen for supervisors, say) or
the command line can send.

### Send some calls straight to the front

Every queue that has a profile gets a destination of its own: **Open Queue Callback: front of the
queue** > **Front of queue 400**. A call sent there joins the queue ahead of everyone who was not
sent there too. Calls sent there stay in the order they came.

Point anything at it that takes a destination:

- An **inbound route** that matches certain caller IDs, for numbers that should never wait. The
  module keeps no list of numbers. Your routes are the list.
- An **IVR** option, such as "press 9 if you were cut off".
- A **Misc Application** with a feature code, so staff can transfer a caller to the front.

### Let another program move callers

Settings > **Other programs** > **Take commands from other programs**: Yes.

It is off until you switch it on. With it on, any program that is signed in to the Asterisk Manager
Interface can reorder your queues, so leave it off unless you use such a program. Who may press the
button is for that program to decide; the module does what it is told.

A program can then:

- **Move** a caller on hold, or a saved place, to the front or to a numbered place.
- **Put** a live call that is not in any queue, such as one an agent is talking to, into it at the
  front or at a numbered place. A call that is waiting in another queue is left there: taking it
  out would count as a hang-up in that queue.
- **List** the line as it truly is, saved places included.

A place is one of three things:

- `front`: ahead of everyone, but behind callers who were sent to the front before.
- A number: that exact place. Places count saved places, so it is the same number the caller hears
  and is texted. `1` is the very first place, ahead even of callers sent to the front.
- `old`: where this caller would be now if they had never left the line. It is for someone who hung
  up or was cut off, rang back after their saved place had run out, and so joined at the back. The
  module finds their earlier call to the queue, if it ended in the last four hours and no agent has
  spoken to them since, and works out where it would stand today.

The same commands work from the command line, which is a good way to try them:

```sh
fwconsole opencallback hello                 # is it switched on, and can this phone system do it?
fwconsole opencallback line 400              # the line, with each call's ID
fwconsole opencallback move 212 front Dana   # call 212 to the front; "Dana" goes into its history
fwconsole opencallback move 212 3            # ... or to place 3
fwconsole opencallback move 212 old          # ... or back to where they would be
fwconsole opencallback put PJSIP/trunk-0000002a 400 front Dana
```

The messages a program sends and gets back are in the README, under
[Commands from other programs](../README.md#commands-from-other-programs).

### Good to know

- Moving a caller who is on hold needs Asterisk 18.20, 20.5, or 21 and later;
  `fwconsole opencallback hello` tells you whether yours can. On an older Asterisk the destination
  still works, a call can still be put in at the front or at the back, and a saved place can still
  be moved wherever no caller on hold has to make room for it (to the front, for one).
- The caller is not told they were moved. Their next spoken place or text gives the new place.
- A call that is put in hears the queue's join message, if it has one, like any call entering the
  queue, unless it takes up a place that was being kept for that caller.
- Every move is in the call's history (`fwconsole opencallback trace <id>`), with the name the
  program gave.
- A call that was sent to the front, or put in, keeps its queue priority for the rest of the call.
  If an agent later transfers it into another queue, it goes in ahead of that queue's ordinary
  callers too.
- If the queue also uses FreePBX's own Queue Priorities: sending a caller to a numbered place other
  than `1` raises the callers ahead of that place a little. A priority caller who joins afterwards
  goes in behind them, where before they would have gone ahead. `front` and place `1` do not have
  this effect.
- Only a queue that is linked to a profile, or is a profile's Callback Queue, can be used.

## Try it before your callers do

1. Set the text provider to **Practice** and make a test queue with one agent: you.
2. Ring the queue from a mobile, do not answer as the agent, and press 1 when you hear the offer.
   Confirm the number, hang up. Reports > Open Queue Callback Report shows your saved place.
3. Wait. Your mobile rings; press 1. Now answer as the agent. The agent's phone shows the caller's
   name with `CB:` in front.
4. Ring again, wait a minute, hang up. The report shows a kept place and the text that would have
   gone out. Ring in again: you are back at your place.
5. Switch to your real provider, **Send a test text**, and repeat step 4 with a real text. Reply 1.
6. Read `fwconsole opencallback trace <id>` for one of those calls: it lists every step.

## Day to day

- **Reports > Open Queue Callback Report**: places waiting, call backs that reached an agent, those
  that did not, and every text with its result. From the waiting list you can call someone now or
  cancel their call back.
- **Agents** need to know one thing: a caller marked `CB:` asked for a call back and has already
  waited their turn.
- **The service**: `fwconsole opencallback status`. If it ever stops, callers simply stay in the
  queue as if the module were not there, and a job restarts it within a minute.
- **The log**: `/var/log/asterisk/opencallback.log`.

## Questions

**Does the caller lose their place by asking for a call back?** No. Their place is held where they
were, and they move up as the callers ahead of them are answered.

**Who is called first, the caller or the agent?** The caller. They press 1 and wait at the front of
the line for the next free agent. Agents never sit waiting for someone to pick up.

**What if the caller does not answer?** It is tried again after the **Retry Delay**, as often as
**Retries** says. After the last try their place is kept a while longer for them to ring in, if
lost calls are kept (see above); otherwise the call back is closed. Either way they are told by
text if texts are on.

**What do the queue's own "you are caller number 3" announcements say?** They count only callers
on the line. To have the true place said, counting saved places, switch on **Say their place in
line** (see above). The texts always give the true place.

**Can I use my own recordings, or another language?** Yes: every prompt can be replaced on the
profile's Recordings tab and every text on the Messages tab.

**Does it need the commercial Queues Pro module?** No. If you have that module's call back switched
on for a queue, use one or the other for that queue, not both.

**Will it text landlines?** It cannot tell a landline from a mobile by its number, so the first
text is tried. Once the provider says a number cannot receive texts, that number is not texted
again.

## Updating and removing

To update, install the newest release the same way as the first time, over the old one. Profiles,
settings and saved places stay.

To remove it, first take the profile out of your IVRs and queues, then:

```sh
fwconsole ma uninstall opencallback
fwconsole ma delete opencallback
```

FreePBX's Backup & Restore keeps the profiles, their queues and the settings, the text provider's
sign-in included.
