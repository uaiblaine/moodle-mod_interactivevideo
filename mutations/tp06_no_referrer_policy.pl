# TP06_no_referrer_policy: An iframe without a policy of its own keeps none.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~self::restrict_referrer_policy($iframe);~;
    $to = q~if ($iframe->hasAttribute('referrerpolicy')) { self::restrict_referrer_policy($iframe); }~;
}
s/\Q$from\E/$to/;
