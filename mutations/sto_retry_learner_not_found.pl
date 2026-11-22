# STO_retry_learner_not_found: A learner who is only on the retry list is not found.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~                JOIN {interactivevideo_reconcile} r ON r.instanceid = iv.id
~;
    $to = q~                JOIN {interactivevideo_reconcile} r ON r.instanceid = -1
~;
}
s/\Q$from\E/$to/;
