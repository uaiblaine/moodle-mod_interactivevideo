# VS10_any_pattern_registers: a source registers with a pattern that does not compile.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~ || @preg_match(self::regex($pattern), '') === false~;
    $to = q~~;
}
s/\Q$from\E/$to/;
