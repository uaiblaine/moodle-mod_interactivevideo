# TP06_no_referrer_policy: an iframe without a policy of its own sends the full page address.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~self::restrict_referrer_policy($iframe);~;
    $to = q~~;
}
s/\Q$from\E/$to/;
