# TP04_name_kept: a name attribute stays, so the answer can clobber a page global.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~'class', 'style', 'id', 'name', 'action', 'formaction',~;
    $to = q~'class', 'style', 'id', 'action', 'formaction',~;
}
s/\Q$from\E/$to/;
