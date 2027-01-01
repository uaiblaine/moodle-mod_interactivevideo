# LCF_unmarked_after_refused: deleteaftercomplete no longer offers the clear of an interaction that stopped counting.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (!$completed && $offers('deleteaftercomplete')) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
