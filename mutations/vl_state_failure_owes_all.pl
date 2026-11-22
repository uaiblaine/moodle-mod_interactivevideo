# VL_state_failure_owes_all: A state learner whose work failed is queued as owing the whole repair.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~// The row is right; only the work that follows it is owed.
                    self::note_failure($summary, $sweep->report, $cmid, $userid, $e, true);~;
    $to = q~// The row is right; only the work that follows it is owed.
                    self::note_failure($summary, $sweep->report, $cmid, $userid, $e, false);~;
}
s/\Q$from\E/$to/;
