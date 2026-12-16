# VS17_unavailable_offered: a source whose service is off is offered.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~in_array($type, $ticked, true) && self::available($source, $context),~;
    $to = q~in_array($type, $ticked, true),~;
}
s/\Q$from\E/$to/;
