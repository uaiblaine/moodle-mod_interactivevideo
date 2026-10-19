# PGH_deep_offset_forward: A page past the middle keeps its forward offset while running backwards.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~$offset = max(0, $filtered - $start - $length);~;
    $to0 = q~$offset = $start;~;
}
s/\Q$from0\E/$to0/;
