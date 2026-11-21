# SR_LAST_IGNORED: the antivirus wrapper ignores the last scan and leaves the file to a retry.
BEGIN {
    $from = q~            if (is_file($part) && !$lastattempt) {~;
    $to = q~            if (is_file($part)) {~;
}
s/\Q$from\E/$to/;
