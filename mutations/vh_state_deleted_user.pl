# VH_state_deleted_user: The state probe takes a deleted learner.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~JOIN {user} u ON u.id = c.userid AND u.deleted = 0~;
    $to = q~JOIN {user} u ON u.id = c.userid~;
}
s/\Q$from\E/$to/;
