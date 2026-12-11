# bs08_failed_saved: Save an upload whose conversion failed.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        if (($status['outcome'] ?? '') === 'failed') {~;
    $to = q~        if (false) {~;
}
s/\Q$from\E/$to/;
