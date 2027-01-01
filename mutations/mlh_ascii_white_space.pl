# MLH_ASCII_WHITE_SPACE: only ASCII white space is stripped before the kind of body is decided.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}'
            . '\x{3000}\x{FEFF}]+/u';~;
    $to = q~'
            . ']+/u';~;
}
s/\Q$from\E/$to/;
