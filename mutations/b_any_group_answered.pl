# B_any_group_answered: Answer any group id, whatever the mode, the viewer and the course it belongs to.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        if (empty($allowed) || !array_key_exists($groupid, $allowed)) {~;
    $to = q~        if (false) {~;
}
s/\Q$from\E/$to/;
