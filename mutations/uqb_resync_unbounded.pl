# UQB_RESYNC_UNBOUNDED: range corrections in a row never stop the run.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~                if (resyncs > MAX_RESYNCS) {~;
    $to = q~                if (false) {~;
}
s/\Q$from\E/$to/;
