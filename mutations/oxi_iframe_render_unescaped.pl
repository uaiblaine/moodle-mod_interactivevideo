# OXI_IFRAME_RENDER_UNESCAPED: Print the stored padding into the learner's style attribute unescaped.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~' . s($padding) . '~;
    $to = q~' . $padding . '~;
}
s/\Q$from\E/$to/;
