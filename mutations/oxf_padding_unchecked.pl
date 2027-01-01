# OXF_PADDING_UNCHECKED: Accept any padding as the iframe interaction's char1.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if ($value === '' || $value === self::DEFAULT_PADDING~;
    $to = q~if (true || $value === self::DEFAULT_PADDING~;
}
s/\Q$from\E/$to/;
