# NME_retry_only_context_empty: A context's users leave out those only on the retry list.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$userlist->add_users(reconciler_state::learners_of((int) $instanceid));~;
    $to = q~~;
}
s/\Q$from\E/$to/;
