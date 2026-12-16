# VS11_empty_pattern_registers: a source registers with a pattern that matches every URL.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$pattern === '' || ~;
    $to = q~~;
}
s/\Q$from\E/$to/;
