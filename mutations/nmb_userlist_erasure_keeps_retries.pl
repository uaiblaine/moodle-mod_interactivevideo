# NMB_userlist_erasure_keeps_retries: Erasing listed users leaves them on the retry list.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        reconciler_state::forget_learners($instanceids, $userlist->get_userids());
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
