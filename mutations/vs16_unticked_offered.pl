# VS16_unticked_offered: a source nobody ticked is offered.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~in_array($type, $ticked, true) && self::available($source, $context),~;
    $to = q~self::available($source, $context),~;
}
s/\Q$from\E/$to/;
