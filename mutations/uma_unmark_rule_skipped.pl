# UMA_unmark_rule_skipped: the browser's un-mark of a completed interaction is never ruled.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if ($ownunmark && !$markdone && $wascompleted) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
