# AU76_PARTIAL_SCORE_READS_AS_FULL: A partial score counts for all of a lowered worth.
BEGIN {
    $from = q~$counted = $share * (float)~;
    $to = q~$counted = (float)~;
}
s/\Q$from\E/$to/;
