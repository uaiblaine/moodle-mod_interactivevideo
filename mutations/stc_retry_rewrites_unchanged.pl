# STC_retry_rewrites_unchanged: Storing the retry list rewrites every entry, changed or not.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if ($stored[$key] !== $entry) {~;
    $to = q~if (true) {~;
}
s/\Q$from\E/$to/;
