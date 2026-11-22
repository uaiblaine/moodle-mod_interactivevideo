# old_commit_ignores_writelog: The completion commit writes the log block whatever its caller asked.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if ($writelog && $completion->hasDetails) {~;
    $to = q~if ($completion->hasDetails) {~;
}
s/\Q$from\E/$to/;
