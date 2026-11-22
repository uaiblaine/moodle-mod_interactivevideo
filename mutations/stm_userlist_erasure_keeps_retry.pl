# STM_userlist_erasure_keeps_retry: An erasure of a list of learners leaves their retry entries.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        reconciler_state::forget_learners($instanceids, $userids);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
