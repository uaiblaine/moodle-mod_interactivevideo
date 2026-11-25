# FS_REASON_NOT_DESCRIBED: the debug information leaves out the recorded error of a failed version check.
BEGIN {
    $from = q~($reason !== '' ? ': ' . $reason : '')~;
    $to = q~''~;
}
s/\Q$from\E/$to/;
