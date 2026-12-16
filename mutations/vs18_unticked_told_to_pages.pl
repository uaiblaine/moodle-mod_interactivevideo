# VS18_unticked_told_to_pages: a page is told of a source nobody ticked.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (!in_array($type, $ticked, true)) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
