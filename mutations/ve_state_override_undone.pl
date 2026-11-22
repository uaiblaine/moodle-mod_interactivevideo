# VE_state_override_undone: The state probe takes a learner a teacher overrode to incomplete.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~(cmc.completionstate = :incomplete AND cmc.overrideby IS NULL)~;
    $to = q~cmc.completionstate = :incomplete~;
}
s/\Q$from\E/$to/;
