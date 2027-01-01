# NMJ_unfinished_detail_promoted: Promotion from the log takes an interaction whose detail says unfinished.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (isset($unfinished[$logid])) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
