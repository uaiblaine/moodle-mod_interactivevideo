# bp05_address_not_cleaned: Send the companion's address to the Location header without the external-URL check.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (!is_string($url) || external_url::clean($url) !== $url) {~;
    $to = q~if (!is_string($url)) {~;
}
s/\Q$from\E/$to/;
