# OXB_OEMBED_IFRAME_CHILDREN_KEPT: Keep an iframe's children in an oEmbed answer.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~while ($iframe->firstChild) {~;
    $to = q~while (false) {~;
}
s/\Q$from\E/$to/;
