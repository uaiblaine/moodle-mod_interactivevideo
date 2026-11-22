# STN_context_erasure_keeps_retry: An activity's erasure leaves its retry entries.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        reconciler_state::forget_learners($instanceids);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
