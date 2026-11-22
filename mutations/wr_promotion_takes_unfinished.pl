# WR_promotion_takes_unfinished: Promotion from logs takes an interaction whose live detail is unfinished.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            if (isset($unfinished[$logid])) {
                continue;
            }~;
    $to = q~            if (false) {
                continue;
            }~;
}
s/\Q$from\E/$to/;
