# VY_resume_recomputes_state_bound: A resumed period computes the state pass's bound again instead of reading the cursor's.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$statesince = isset($state['statesince']) ? (int) $state['statesince'] : self::state_since($full, $since);~;
    $to = q~$statesince = self::state_since($full, $since);~;
}
s/\Q$from\E/$to/;
