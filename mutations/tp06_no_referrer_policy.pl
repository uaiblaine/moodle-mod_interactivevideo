# TP06_no_referrer_policy: An iframe without a policy of its own sends the full page address.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            $iframe->setAttribute('referrerpolicy', self::DEFAULT_REFERRER_POLICY);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
