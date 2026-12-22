#!/usr/bin/env bash
# Fails when something that looks private is about to be published: keys and tokens, real-looking
# phone numbers, e-mail addresses, network addresses, files that should never be tracked, and any
# word on your own private list.
#
#   dev/check-private.sh              the tracked files, as they are now
#   dev/check-private.sh --history    also every commit: what was ever added, the commit messages,
#                                     and the authors' e-mail addresses
#   dev/check-private.sh --dir=PATH   the files under PATH instead (an unpacked release package)
#
# Made-up examples that look real (a sample number from a provider's documentation, say) go in
# dev/private-allow.txt. Words that must never appear (your organisation, people, servers) go in
# dev/local/private-words.txt, one per line, which Git ignores; or in the environment variable
# OCB_PRIVATE_WORDS, separated by commas or new lines.
set -u
cd "$(dirname "$0")/.."

history=0
dir=""
for arg in "$@"; do
    case "$arg" in
        --history) history=1 ;;
        --dir=*) dir="${arg#--dir=}" ;;
        *) echo "unknown option $arg" >&2; exit 2 ;;
    esac
done

failed=0

# 1. Files that must never be tracked.
if [ -z "$dir" ]; then
    names=$(git ls-files)
else
    names=$(cd "$dir" && find . -type f | sed 's|^\./||')
fi
bad=$(printf '%s\n' "$names" | grep -E '(^|/)\.env($|\.)|(^|/)dev/local/|\.(pem|key|p12|pfx)$|twilio-state|(^|/)id_(rsa|ed25519)' | grep -vE '\.example$' || true)
if [ -n "$bad" ]; then
    echo "These files should not be published:"
    printf '  %s\n' $bad
    failed=1
fi

# 2. Every line that will be published, as "where:text".
lines() {
    if [ -n "$dir" ]; then
        grep -rnI '' "$dir" || true
    else
        git grep -nI '' -- . || true
        if [ "$history" = 1 ]; then
            # Added lines of every commit (removed lines were once added), and what the commits say about themselves.
            git log --all -p --no-color --format='commit %h%nauthor %an <%ae>%ncommitter %cn <%ce>%nsubject %s%n%b' \
                | grep -vE '^(-|@@|diff --git|index |\+\+\+ )' | sed 's/^/history:/' || true
        fi
    fi
}

words_file=dev/local/private-words.txt
[ -n "$dir" ] && words_file=/dev/null
[ -f "$words_file" ] || words_file=/dev/null

lines | perl -e '
    use strict; use warnings;
    my ($allow_file, $words_file) = @ARGV;
    my %allow; my @words;
    if (open my $f, "<", $allow_file) { while (<$f>) { s/\s*#.*//; s/^\s+|\s+$//g; $allow{lc $_} = 1 if length } }
    if (open my $f, "<", $words_file) { while (<$f>) { s/^\s+|\s+$//g; push @words, $_ if length && !/^#/ } }
    push @words, grep { length } map { s/^\s+|\s+$//gr } split /[,\n]/, ($ENV{OCB_PRIVATE_WORDS} // "");
    my $words = @words ? join("|", map { quotemeta } @words) : undef;
    my %seen; my $found = 0;
    sub hit { my ($what, $value, $where) = @_;
        return if $allow{lc $value} || $seen{"$what $value"}++;
        $found++; print "  $what: $value   ($where)\n"; }
    while (my $line = <STDIN>) {
        chomp $line;
        my ($where, $text) = $line =~ /^((?:history|[^:]+:\d+)):(.*)$/ ? ($1, $2) : ("?", $line);
        next if $where =~ m{^dev/private-allow\.txt:};
        # Keys and tokens.
        hit("key", $1, $where) while $text =~ /\b((?:AC|SK)[0-9a-f]{32})\b/g;                 # Twilio account and API key ids
        hit("key", $1, $where) while $text =~ /(?<![0-9a-f])([0-9a-f]{32})(?![0-9a-f])/g;      # 32 hex characters: a token or a secret
        hit("key", $1, $where) while $text =~ /(-----BEGIN [A-Z ]*PRIVATE KEY-----)/g;
        hit("key", $1, $where) while $text =~ /\b(gh[pousr]_[A-Za-z0-9]{30,}|github_pat_\w{20,}|AKIA[0-9A-Z]{16}|xox[abprs]-[A-Za-z0-9-]{10,}|sk-[A-Za-z0-9_-]{24,})/g;
        hit("key", $1, $where) while $text =~ /(?i)\b(?:authorization|bearer)\b["\x27:= ]+(?:basic |bearer )?([A-Za-z0-9+\/_=-]{24,})/g;
        # E-mail addresses.
        while ($text =~ /([A-Za-z0-9._%+-]+@[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)*\.[A-Za-z]{2,})/g) {
            my $m = $1;
            hit("e-mail address", $m, $where) unless $m =~ /\@(users\.noreply\.github\.com|example\.(com|org|net))$/i;
        }
        # Phone numbers: North American ones outside the made-up 555 exchange, and any written with a plus.
        while ($text =~ /(?<![\w.+-])(\+?1[ .-]?)?\(?([2-9]\d{2})\)?[ .-]?([2-9]\d{2})[ .-]?(\d{4})(?![\w-])/g) {
            hit("phone number", "$2$3$4", $where) unless $3 eq "555";
        }
        while ($text =~ /(\+[1-9]\d{7,14})(?!\d)/g) {
            my $m = $1;
            hit("phone number", $m, $where) unless $m =~ /^\+1\d{3}555\d{4}$/ || $allow{substr($m, -10)};
        }
        # Network addresses, apart from "this machine", "any" and the ranges kept for examples.
        while ($text =~ /(?<![\d.])((?:\d{1,3}\.){3}\d{1,3})(?![\d.])/g) {
            my $m = $1;
            hit("network address", $m, $where) unless $m =~ /^(127\.|0\.0\.0\.0$|192\.0\.2\.|198\.51\.100\.|203\.0\.113\.|255\.)/;
        }
        # Your own list.
        if (defined $words) { hit("private word", $1, $where) while $text =~ /($words)/gi; }
    }
    exit($found ? 1 : 0);
' dev/private-allow.txt "$words_file" || failed=1

if [ "$failed" = 1 ]; then
    echo
    echo "Not clean. Remove what is private; a made-up example that only looks real goes in dev/private-allow.txt."
    exit 1
fi
echo "Nothing private found$([ "$history" = 1 ] && echo ', in the files or in any commit')."
