# VZ_state_pass_takes_since: The state pass walks from the other passes' bound, ignoring its own.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$statesince = $options['statesince'] === null ? $since : (int) $options['statesince'];~;
    $to = q~$statesince = $since;~;
}
s/\Q$from\E/$to/;
