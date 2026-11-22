# WD_details_pass_never_runs: The details pass never runs, whatever the caller asks.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (!$options['details']) {~;
    $to = q~if (true) {~;
}
s/\Q$from\E/$to/;
