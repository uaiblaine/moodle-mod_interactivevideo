# MLF_CEILING_IGNORED: uncached lookups have no per-caller ceiling.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        if ($ratekey !== null && !self::take_slot($ratekey, $limit)) {~;
    $to = q~        if (false) {~;
}
s/\Q$from\E/$to/;
