# VS35_unticked_told_as_offered.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~'offered' => $isticked && ~;
    $to = q~'offered' => ~;
}
s/\Q$from\E/$to/;
