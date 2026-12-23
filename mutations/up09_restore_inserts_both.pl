# UP09_restore_inserts_both: a restore stores both rows of a learner.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (!isset($this->restoredprogress[$userid])) {~;
    $to = q~if (true) {~;
}
s/\Q$from\E/$to/;
