# AV_FAILURE_REFUSED: a failed scan that left the file refuses the upload instead of retrying.
BEGIN {
    $from = q~            if (is_file($part) && !$lastattempt) {~;
    $to = q~            if (false) {~;
}
s/\Q$from\E/$to/;
