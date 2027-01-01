# NMD_retry_only_user_not_found: A user who is only on the retry list has no context.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$instanceids = reconciler_state::instances_of($userid);~;
    $to = q~$instanceids = [];~;
}
s/\Q$from\E/$to/;
