# R04_relative_href_kept: href may name no host.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~const ABSOLUTE_URL_ATTRIBUTES = ['src', 'href', 'data',~;
    $to = q~const ABSOLUTE_URL_ATTRIBUTES = ['src', 'data',~;
}
s/\Q$from\E/$to/;
