# OXA_OEMBED_COMMENTS_KEPT: Keep the comments and processing instructions of an oEmbed answer.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~foreach (iterator_to_array($xpath->query('.//comment() | .//processing-instruction()', $wrapper)) as $node) {~;
    $to = q~foreach ([] as $node) {~;
}
s/\Q$from\E/$to/;
