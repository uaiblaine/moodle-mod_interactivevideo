# STL_user_erasure_keeps_retry: A learner's erasure leaves their retry entries.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        reconciler_state::forget_learners($instanceids, [$userid]);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
