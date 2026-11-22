# VU_clear_unstamped: The clear writes its tombstone without a time.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~                        'timedeleted' => $timedeleted,
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
