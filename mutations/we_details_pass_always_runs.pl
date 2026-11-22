# WE_details_pass_always_runs: The details pass runs on every run, the scheduled one included.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (!$options['details']) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
