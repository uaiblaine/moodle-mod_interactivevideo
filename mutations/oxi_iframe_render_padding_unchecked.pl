# OXI_IFRAME_RENDER_PADDING_UNCHECKED: Print the stored padding into the learner's style attribute without checking it again.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~? helper::clean_padding($arg["char1"]) :~;
    $to = q~? $arg["char1"] :~;
}
s/\Q$from\E/$to/;
