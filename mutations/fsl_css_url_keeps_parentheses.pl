# FSL_css_url_keeps_parentheses: A CSS url keeps its parentheses.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~'/[()\'~;
    $to = q~'/[\'~;
}
s/\Q$from\E/$to/;
