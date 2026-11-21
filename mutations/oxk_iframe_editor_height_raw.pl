# OXK_IFRAME_EDITOR_HEIGHT_RAW: The iframe editor reads the provider's height into the padding unchecked.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~const height = measure(data.height);~;
    $to = q~const height = data.height;~;
}
s/\Q$from\E/$to/;
