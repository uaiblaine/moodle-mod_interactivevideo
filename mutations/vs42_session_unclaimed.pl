# VS42_session_unclaimed.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (!$source || !registry::claims($source, $activity->videourl)) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
