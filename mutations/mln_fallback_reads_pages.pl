# MLN_FALLBACK_READS_PAGES: a viewer of a module that lists no videos may fetch a page from a page host.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            if ($expected === null && self::page_allowed($url)) {~;
    $to = q~            if (false) {~;
}
s/\Q$from\E/$to/;
