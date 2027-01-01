# LCG_counted_after_accepted: deleteaftercomplete offers the clear of an interaction that still counts, before completion.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (is_array($ids) && in_array((string) $item->id, array_map('strval', $ids), true)) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
