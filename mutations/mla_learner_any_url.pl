# MLA_LEARNER_ANY_URL: a learner's lookup is no longer checked against the module's own videos.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            if ($expected !== null && !in_array(self::normalise($url), $expected, true)) {~;
    $to = q~            if (false) {~;
}
s/\Q$from\E/$to/;
