# VS14_type_taken_twice: a later source takes a type already provided.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if ($problem === null && isset($sources[$type])) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
