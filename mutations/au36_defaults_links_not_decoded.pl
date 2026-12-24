# AU36_DEFAULTS_LINKS_NOT_DECODED: links in the default end screen keep their token.
BEGIN {
    $from = q~            'interactivevideosettingrow'
~;
    $to = q~            'interactivevideosetting'
~;
}
s/\Q$from\E/$to/;
