# NMC_user_erasure_keeps_retries: Erasing one user leaves them on the retry list.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        reconciler_state::forget_learners($instanceids, [$userid]);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
