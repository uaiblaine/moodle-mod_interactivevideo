# AV_FAILURE_REFUSED: a failed scan that left the file refuses the upload instead of retrying.
BEGIN {
    $from = q~            if (is_file($part)) {~;
    $to = q~            if (false) {~;
}
s/\Q$from\E/$to/;
