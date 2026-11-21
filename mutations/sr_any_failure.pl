# SR_ANY_FAILURE: every failure of the task uses up a scan, a missing ffprobe included.
BEGIN {
    $from = q~            if ($e instanceof \core\antivirus\scanner_exception) {~;
    $to = q~            if (true) {~;
}
s/\Q$from\E/$to/;
