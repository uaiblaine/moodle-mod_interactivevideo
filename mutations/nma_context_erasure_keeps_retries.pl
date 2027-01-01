# NMA_context_erasure_keeps_retries: Erasing an activity's data leaves its learners on the retry list.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        reconciler_state::forget_learners($instanceids);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
