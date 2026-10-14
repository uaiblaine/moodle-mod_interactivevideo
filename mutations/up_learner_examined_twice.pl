# UP_learner_examined_twice: A learner whose logs span windows is examined in each.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$learners = array_diff_key(self::window_learners($window), $handled);~;
    $to = q~$learners = self::window_learners($window);~;
}
s/\Q$from\E/$to/;
