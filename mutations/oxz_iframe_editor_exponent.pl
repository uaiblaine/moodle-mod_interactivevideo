# OXZ_IFRAME_EDITOR_EXPONENT: The iframe editor writes the ratio with whatever notation a number stringifies to.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~ratio = toLength(height / width * 100, '%') || ratio;~;
    $to = q~ratio = (height / width * 100) + '%';~;
}
s/\Q$from\E/$to/;
