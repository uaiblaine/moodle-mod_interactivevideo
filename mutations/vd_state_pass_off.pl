# VD_state_pass_off: The state pass never runs, whatever the caller asks.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (!$options['state']) {~;
    $to = q~if (true) {~;
}
s/\Q$from\E/$to/;
