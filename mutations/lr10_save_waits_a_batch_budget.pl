# LR10_save_waits_a_batch_budget: a learner's save waits for the results lock as long as a batch.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            self::SAVE_LOCK_TIMEOUT
        )->graded;~;
    $to = q~            self::COMPLETION_LOCK_TIMEOUT
        )->graded;~;
}
s/\Q$from\E/$to/;
