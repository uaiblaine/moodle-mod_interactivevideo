# VS08_any_type_registers: a source registers with a type that is not a plain name.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (!preg_match(self::TYPE, $source->type())) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
