# VS34_stored_type_not_told.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~(!$isticked && self::stored_type($context) !== $type)~;
    $to = q~!$isticked~;
}
s/\Q$from\E/$to/;
