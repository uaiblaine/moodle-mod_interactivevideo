# VS22_claims_case_sensitive: patterns are matched case-sensitively.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~return "\x01" . $pattern . "\x01i";~;
    $to = q~return "\x01" . $pattern . "\x01";~;
}
s/\Q$from\E/$to/;
