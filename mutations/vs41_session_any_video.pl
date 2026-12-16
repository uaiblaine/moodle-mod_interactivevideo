# VS41_session_any_video.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if ($stored === null || $stored !== strtolower($guid)) {~;
    $to = q~if ($stored === null) {~;
}
s/\Q$from\E/$to/;
