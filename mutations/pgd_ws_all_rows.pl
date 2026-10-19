# PGD_ws_all_rows: The page service answers All (-1) and an empty page.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~if ($params['length'] < 1) {~;
    $to0 = q~if (false) {~;
}
s/\Q$from0\E/$to0/;
