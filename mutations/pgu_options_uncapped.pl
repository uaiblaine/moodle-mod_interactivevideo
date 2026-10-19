# PGU_options_uncapped: A select filter offers any number of options.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~if (count($records) > self::MAX_OPTIONS) {~;
    $to0 = q~if (false) {~;
}
s/\Q$from0\E/$to0/;
