# UP05_busy_learner_passed_over: a learner whose lock is busy is left with two rows and the step goes on.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$merged = self::merge_rows($cmid, $userid) !== null;~;
    $to = q~$merged = self::merge_rows($cmid, $userid) !== -1;~;
}
s/\Q$from\E/$to/;
