# R11_referrer_on_iframes_only: a policy on an image or a link is kept as the provider wrote it.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            self::restrict_referrer_policy($element);~;
    $to = q~            continue;~;
}
s/\Q$from\E/$to/;
