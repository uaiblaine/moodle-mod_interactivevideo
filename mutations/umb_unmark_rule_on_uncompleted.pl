# UMB_unmark_rule_on_uncompleted: an un-mark of an interaction that is not completed is ruled too.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (is_array($before) && in_array($toggledid, array_map('strval', $before), true)) {~;
    $to = q~if (true) {~;
}
s/\Q$from\E/$to/;
