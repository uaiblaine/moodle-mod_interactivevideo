# XN_disabled_format_offered: a disabled dataformat is still offered.
BEGIN {
    $from = q~fn($format) => isset($enabled[$format])~;
    $to = q~fn($format) => true~;
}
s/\Q$from\E/$to/;
