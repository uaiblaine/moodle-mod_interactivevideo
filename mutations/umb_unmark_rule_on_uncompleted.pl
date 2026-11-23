# UMB_unmark_rule_on_uncompleted: an un-mark of an interaction that is not completed is ruled too.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if ($ownunmark && !$markdone && $wascompleted) {~;
    $to = q~if ($ownunmark && !$markdone) {~;
}
s/\Q$from\E/$to/;
