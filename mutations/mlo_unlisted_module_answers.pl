# MLO_UNLISTED_MODULE_ANSWERS: a module that lists no videos lets its learners look up any allow-listed URL again.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            if ($expected === null || !in_array(self::normalise($url), $expected, true)) {~;
    $to = q~            if ($expected !== null && !in_array(self::normalise($url), $expected, true)) {~;
}
s/\Q$from\E/$to/;
