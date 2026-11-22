# MLE_FAILURE_FORGOTTEN: a remembered failure is fetched again at once.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        if ($failed !== false && time() - (int) $failed < self::FAILURE_TTL) {~;
    $to = q~        if (false) {~;
}
s/\Q$from\E/$to/;
