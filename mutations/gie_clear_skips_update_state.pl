# GIE_clear_skips_update_state: clearing an interaction leaves core's stored activity completion as it was.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~derive($cm, (int) $completion->userid, $inputs, COMPLETION_UNKNOWN);~;
    $to = q~derive($cm, (int) $completion->userid, $inputs);~;
}
s/\Q$from\E/$to/;
