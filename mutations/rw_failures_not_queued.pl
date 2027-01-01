# RW_failures_not_queued: A run's failures never reach the retry list.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        $note($summary['retry']);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
