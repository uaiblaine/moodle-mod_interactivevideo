# SB_leading_space_formula: A formula after leading whitespace is no longer quoted.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~const FORMULA_START = /^[\t\r]|^\s*[=+\-@]/;~;
    $to = q~const FORMULA_START = /^[\t\r]|^[=+\-@]/;~;
}
s/\Q$from\E/$to/;
