# VS17_unavailable_offered: a source whose service is off is offered.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~&& self::available($source, $context),~;
    $to = q~,~;
}
s/\Q$from\E/$to/;
