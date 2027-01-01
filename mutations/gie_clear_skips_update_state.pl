# GIE_clear_skips_update_state: clearing an interaction leaves core's stored activity completion as it was.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            $completioninfo->update_state($cm, COMPLETION_UNKNOWN, (int) $completion->userid);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
