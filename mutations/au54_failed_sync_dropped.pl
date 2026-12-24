# AU54_FAILED_SYNC_DROPPED: a grade sync that fails is not tried again.
BEGIN {
    $from = q~return true;~;
    $to = q~return false;~;
}
s/\Q$from\E/$to/;
