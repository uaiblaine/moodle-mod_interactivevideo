# PGE_ws_negative_start: The page service answers a negative offset.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~if ($params['start'] < 0) {~;
    $to0 = q~if (false) {~;
}
s/\Q$from0\E/$to0/;
