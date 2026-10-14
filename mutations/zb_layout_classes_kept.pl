# ZB_layout_classes_kept: Keep every class token a cell carries.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~!LAYOUT_CLASS.test(token)~;
    $to = q~true~;
}
s/\Q$from\E/$to/;
