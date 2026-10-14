# RV_retry_never_dropped: A learner stays on the retry list however often it fails.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if ($list[$key]['n'] >= self::RETRY_ATTEMPTS) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
