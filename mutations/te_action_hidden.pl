# TE_action_hidden: The action is hidden until hover, so focus can never reach it.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~    display: block;
    opacity: 0;~;
    $to = q~    display: none;
    opacity: 0;~;
}
s/\Q$from\E/$to/;
