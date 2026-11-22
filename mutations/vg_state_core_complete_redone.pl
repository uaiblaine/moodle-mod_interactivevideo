# VG_state_core_complete_redone: The state probe takes a learner whatever core holds.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~(cmc.id IS NULL OR (cmc.completionstate = :incomplete AND cmc.overrideby IS NULL))~;
    $to = q~(cmc.id IS NULL OR cmc.completionstate >= :incomplete)~;
}
s/\Q$from\E/$to/;
