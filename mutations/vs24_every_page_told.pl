# VS24_every_page_told: every page of the site is told of the sources.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (!preg_match('/^mod-(?:interactivevideo|flexbook)-/', (string) $page->pagetype)) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
