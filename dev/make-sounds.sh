#!/bin/bash
# Makes the built-in spoken prompts (sounds/en/ocb-*.wav and .wav16) with Piper, an open-source
# text-to-speech program, and the voice en_US-ljspeech (trained on the public-domain LJ Speech
# recordings). Needs: piper (python -m piper), sox. Run inside the test container:
#   bash dev/make-sounds.sh
# To use another voice or language, change VOICE or the texts below; prompts can also be replaced
# one by one with System Recordings in each profile.
set -euo pipefail
cd "$(dirname "$0")/.."
PIPER="${PIPER:-/opt/piper/bin/python -m piper}"
VOICE="${VOICE:-en_US-ljspeech-high}"
VOICES="${VOICES:-/opt/piper/voices}"
OUT=sounds/en
mkdir -p "$OUT"

say() {
    local name="$1" text="$2" tmp
    tmp="$(mktemp --suffix=.wav)"
    echo "$text" | $PIPER -m "$VOICE" --data-dir "$VOICES" -f "$tmp" >/dev/null 2>&1
    sox "$tmp" -r 8000 -c 1 -b 16 "$OUT/$name.wav" norm -3 pad 0.15 0.25
    sox "$tmp" -r 16000 -c 1 -b 16 -t wav "$OUT/$name.wav16" norm -3 pad 0.15 0.25
    rm -f "$tmp"
    echo "$name: $text"
}

say ocb-offer            "To keep your place in line and have us call you back, press 1."
say ocb-we-will-call     "We will call you back at"
say ocb-confirm          "To confirm, press 1. To go back to waiting on the line, press star."
say ocb-confirm-or-change "To confirm, press 1. To enter a different number, press 2. To go back to waiting on the line, press star."
say ocb-enter-number     "Please enter the phone number we should call, including the area code, then press pound."
say ocb-invalid-number   "Sorry, we can't call back that number."
say ocb-record-name      "After the tone, please say your name, then press pound."
say ocb-confirmed        "Thank you. Your place in line is saved, and we will call you back when it is your turn. Goodbye."
say ocb-callback         "Hello. This is the call back you asked for."
say ocb-accept           "To speak with the next available agent, press 1. If you no longer need this call, press 2."
say ocb-please-hold      "Thank you. Please hold for the next available agent."
say ocb-unavailable      "Sorry, call backs are not available right now."
say ocb-returning        "Returning you to the line."
say ocb-welcome-back     "Welcome back. We kept your place in line."
say ocb-cancelled        "Okay. Your call back is cancelled. Goodbye."
