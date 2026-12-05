# R01_referrer_kept_as_given: a provider's referrerpolicy survives whatever it is.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            in_array($policy, self::ALLOWED_REFERRER_POLICIES, true) ? $policy : self::DEFAULT_REFERRER_POLICY~;
    $to = q~            $policy !== '' ? $iframe->getAttribute('referrerpolicy') : self::DEFAULT_REFERRER_POLICY~;
}
s/\Q$from\E/$to/;
