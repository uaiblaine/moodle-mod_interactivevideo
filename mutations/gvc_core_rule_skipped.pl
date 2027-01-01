# GVC_core_rule_skipped: The separate-groups rule answers true instead of asking core.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~return groups_user_groups_visible($course, $userid, $cm);~;
    $to = q~return true;~;
}
s/\Q$from\E/$to/;
