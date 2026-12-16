# VS09_type_newline: the type pattern accepts a trailing newline.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~private const TYPE = '/^[a-z][a-z0-9_]*$/D';~;
    $to = q~private const TYPE = '/^[a-z][a-z0-9_]*$/';~;
}
s/\Q$from\E/$to/;
