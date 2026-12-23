# LR03_busy_lock_drops_work: a results lock that does not arrive leaves the grade unwritten.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            return $work();~;
    $to = q~            return $lock ? $work() : (object) ['progress' => null, 'graded' => null];~;
}
s/\Q$from\E/$to/;
