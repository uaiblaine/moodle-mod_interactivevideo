# TD_action_not_focusable: The default report renderer draws an unfocusable icon again.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~res += `<a href="#" role="button" class=~;
    $to = q~res += `<i class=~;
}
s/\Q$from\E/$to/;
