# GID_clear_keeps_timecompleted: clearing an interaction keeps the completion instant of a completion now lost.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            if (!$iscomplete) {
                $completion->timecompleted = 0;
            } else if~;
    $to = q~            if (!$iscomplete) {
            } else if~;
}
s/\Q$from\E/$to/;
