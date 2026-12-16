# VS36_told_where_it_does_not_play.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~ || !self::plays($source, $context)) {~;
    $to = q~) {~;
}
s/\Q$from\E/$to/;
