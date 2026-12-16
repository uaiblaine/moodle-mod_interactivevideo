# TP04_name_kept: A name attribute stays.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~'id', 'name', 'action'~;
    $to = q~'id', 'action'~;
}
s/\Q$from\E/$to/;
