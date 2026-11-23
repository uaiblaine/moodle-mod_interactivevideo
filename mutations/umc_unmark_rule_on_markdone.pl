# UMC_unmark_rule_on_markdone: a mark-done re-save of a completed interaction is ruled too.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if ($ownunmark && !$markdone && $wascompleted) {~;
    $to = q~if ($ownunmark && $wascompleted) {~;
}
s/\Q$from\E/$to/;
