# SK01_external_url_any_scheme: Keep an address of any scheme that has a host.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        if (!in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)) {
            return '';
        }
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
