# CDB_future_time_kept: Store a completion time later than now as posted.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~} else if ((float) $detail->timecompleted > $now) {~;
    $to = q~} else if (false) {~;
}
s/\Q$from\E/$to/;
