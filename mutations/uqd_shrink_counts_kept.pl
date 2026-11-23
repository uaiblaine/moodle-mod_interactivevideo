# UQD_SHRINK_COUNTS_KEPT: a written chunk leaves the counts of refusals as they were.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~                shrinks = 0;
                resyncs = 0;
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
