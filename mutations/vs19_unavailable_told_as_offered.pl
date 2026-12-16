# VS19_unavailable_told_as_offered: a page is told that a source is offered while its service is off.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~'offered' => self::available($source, $context),~;
    $to = q~'offered' => true,~;
}
s/\Q$from\E/$to/;
