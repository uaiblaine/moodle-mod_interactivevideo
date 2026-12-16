# VS12_claims_not_validated: only the URL patterns are validated.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~array_merge(array_values($source->url_patterns()), array_values($source->claim_patterns()))~;
    $to = q~array_values($source->url_patterns())~;
}
s/\Q$from\E/$to/;
