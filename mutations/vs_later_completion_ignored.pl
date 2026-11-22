# VS_later_completion_ignored: A clear wins over a completion made after it.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~return is_numeric($completed) && (float) $completed > $time;~;
    $to = q~return false;~;
}
s/\Q$from\E/$to/;
