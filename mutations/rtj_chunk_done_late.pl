# RTJ_chunk_done_late: the chunk holding the last learner does not say it is the last.
BEGIN {
    $from = q~$done = count($records) <= $size;~;
    $to = q~$done = count($records) < $size;~;
}
s/\Q$from\E/$to/;
