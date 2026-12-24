# AU56_WHOLE_ACTIVITY_AT_ONCE: the grades of a whole activity are read at once.
BEGIN {
    $from = q~array_chunk($learners, INTERACTIVEVIDEO_GRADE_BATCH)~;
    $to = q~[$learners]~;
}
s/\Q$from\E/$to/;
